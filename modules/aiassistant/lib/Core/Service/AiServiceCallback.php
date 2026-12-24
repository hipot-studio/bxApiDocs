<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\CallbackDataDto;
use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileClassificationDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileDeliveryReportDto;
use Bitrix\AiAssistant\Core\Enum;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Core\Enum\PendingPlaceholderOutcome;
use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\AiAssistant\Core\Enum\RouterMode;
use Bitrix\AiAssistant\Core\Helper\CopilotMentionHelper;
use Bitrix\AiAssistant\Core\Im\FileBlockAvailability;
use Bitrix\AiAssistant\Core\Im\FormBlockAvailability;
use Bitrix\AiAssistant\Core\Im\GalleryBlockAvailability;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Im\Payload\AnswerPayloadAssembler;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;
use Bitrix\AiAssistant\Core\Message\SourceData;
use Bitrix\AiAssistant\Core\Repository\ChatRouterModeRepository;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Regeneration\Service\GroupRegenerationQuota;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Regeneration\Service\GroupRegenerationCleanup;
use Bitrix\AiAssistant\Core\Regeneration\Service\GroupRegenerationAnalytics;
use Bitrix\AiAssistant\Core\Repository\MessageVoteRepository;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Service\Bot\SuggestionKeyboardBuilder;
use Bitrix\AiAssistant\Core\Service\Command\PendingPlaceholderCreator;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\LangfuseTraceId;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\AiAssistant\External\AiNode\Service\LanguageDirectiveBuilder;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersionProvider;
use Bitrix\AiAssistant\Feedback\Survey\Dto\EligibilityContextDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Service\EligibilityService;
use Bitrix\AiAssistant\Feedback\Survey\Service\MartaCompletionSignalSource;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveyDeliveryService;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveyFormBuilder;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\AiAssistant\ScheduledTask\Service\ScheduledTaskCallbackService;
use Bitrix\AiAssistant\ScheduledTask\Service\ScheduledTaskStateExtractor;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Web\Json;

class AiServiceCallback
{
	private const HTTP_CODE_OK = 200;
	private const HTTP_CODE_SERVICE_UNAVAILABLE = 503;

	/** The only value the contract defines for `outcome`; everything else is an ordinary answer. */
	private const OUTCOME_STOPPED = 'stopped';

	public function __construct(private readonly MessageVoteRepository $messageVoteRepository)
	{
	}

	/** The `processing_mode` of the agent mode: the survey asks about those runs and no others. */
	private const PROCESSING_MODE_AGENT = 'orchestrated';

	/** The language of the answer being published, resolved once per callback. */
	private ?string $answerLanguageCode = null;

	/** The delivery of the survey is asked twice per answer - before the assembly and after it. */
	private ?SurveyDeliveryService $surveyDeliveryService = null;

	/** The settings of the survey are read once per callback: by the gate below and by the decision. */
	private ?SurveyVersionProvider $surveyVersionProvider = null;

	private ?array $answerVersionCallbackParams = null;

	public function processSuccessCallback(): ?int
	{
		$callbackData = $this->prepareCallbackData();
		if ($callbackData['status'] !== self::HTTP_CODE_OK || $callbackData['data'] === null)
		{
			return $callbackData['status'];
		}

		$callbackDataDto = CallbackDataDto::fromArray($callbackData['data']);
		$this->logExternalOperationParseIssue($callbackDataDto);
		$scheduledStatus = $this->processScheduledCallback($callbackDataDto, true);
		if ($scheduledStatus !== null)
		{
			return $scheduledStatus;
		}
		$versionedStatus = $this->processVersionedCallback($callbackDataDto, 'success');
		if ($versionedStatus !== null)
		{
			return $versionedStatus;
		}
		if (!$this->confirmGroupRegenerationCallback($callbackDataDto))
		{
			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}

		$contextId = $callbackDataDto->chatContext->contextId;

		// Confirmed stop: Marta interrupted the turn and sent an empty answer. Nothing of the ordinary
		// path applies - there is no text, no suggestion, no source and no file to deliver.
		//
		// Checked before the deleted-question branch on purpose. That branch is about where an answer
		// would go, and a stop has no answer to place: deleting the question leaves the agent's own
		// placeholder in the chat, so there is still a turn to fold and a "stopped by the user" notice
		// to post. Ending it as completed instead would drop the stopped status the user asked for.
		if ($this->isConfirmedStop($callbackDataDto))
		{
			$finalized = $this->getStoppedTurnFinalizer()->finalize(
				(string)$contextId,
				$callbackDataDto->externalOperationMayContinue,
			);

			return $finalized ? self::HTTP_CODE_OK : self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}
		$terminalOutcome = $contextId === null
			? null
			: $this->getSessionRepository()->getTerminalOutcome($contextId);
		$recoveredAnswerMessageId = null;
		$recoveredOutboundFileReport = null;
		$ownsTerminalAnswer = false;
		if ($terminalOutcome === SessionRepository::TERMINAL_OUTCOME_STOPPED)
		{
			// A previous confirmed-stop delivery owns the turn but still needs a presentation retry.
			return self::HTTP_CODE_OK;
		}
		if ($terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWER)
		{
			$recoveredAnswerMessageId = $this->findPublishedAnswerMessageId(
				$callbackDataDto->chatContext->chatId,
				(string)$contextId,
				(int)($callbackDataDto->sessionData['messageId'] ?? 0),
			);
			if ($recoveredAnswerMessageId === null)
			{
				$completed = $this->endTurnAsCompleted(
					$callbackDataDto->chatContext,
					SessionRepository::TERMINAL_OUTCOME_ANSWER,
				);

				return $completed === null ? self::HTTP_CODE_SERVICE_UNAVAILABLE : self::HTTP_CODE_OK;
			}

			$recoveredOutboundFileReport = $this->recoverOutboundFileDeliveryReport(
				$callbackDataDto->chatContext->chatId,
				$recoveredAnswerMessageId,
			);
			$ownsTerminalAnswer = true;
		}

		if (
			$recoveredAnswerMessageId === null
			&& $this->isOriginalMessageDeleted((int)$callbackDataDto->sessionData['messageId'])
		)
		{
			// Nowhere to put the answer, but the turn is over all the same: leaving the session and
			// the locked state behind would keep the input closed until the session expires.
			$completed = $this->endTurnAsCompleted(
				$callbackDataDto->chatContext,
				$terminalOutcome,
			);

			return $completed === null ? self::HTTP_CODE_SERVICE_UNAVAILABLE : self::HTTP_CODE_OK;
		}

		$callbackPendingId = $callbackDataDto->sessionData['agentMessageId'] ?? null;

		$error = $callbackDataDto->responseBody['error'] ?? null;
		if (is_array($error) && $error !== [])
		{
			$outcome = $this->processMartaError($error, $callbackDataDto->chatContext);
			if ($outcome === PendingPlaceholderOutcome::Retry)
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			if ($outcome === PendingPlaceholderOutcome::Finalized)
			{
				return self::HTTP_CODE_OK;
			}
			if (!$this->finishErrorCallback($callbackDataDto->chatContext))
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			$this->emitExternalMentionReply($callbackDataDto, AiClient::mapExternalMentionErrorStatus($error['code'] ?? null));

			return self::HTTP_CODE_OK;
		}

		$chatAnalytics = $this->getCallbackChatAnalytics(
			$callbackDataDto->chatContext,
			(int)($callbackDataDto->sessionData['agentMessageId'] ?? 0),
		);

		$this->persistRouterMode($callbackDataDto);

		$aiService = $this->getAiService();

		$messageId = $recoveredAnswerMessageId ?? (int)$callbackDataDto->sessionData['messageId'];

		$hasCopilotData = isset($callbackDataDto->responseBody['copilot_data'])
			&& is_array($callbackDataDto->responseBody['copilot_data'])
			&& isset($callbackDataDto->responseBody['copilot_data']['original_question']);

		$placeholderUsed = false;

		// Stays null whenever the answer is not published: the files of an answer nobody sees have
		// nowhere to land, and null keeps the delivery of the file tail exactly as it was.
		$classification = null;

		// What the published answer really did with those files, filled by the path that published it.
		$outboundFileReport = $recoveredOutboundFileReport;

		// Whether the published answer really carries the form of the survey, filled by the same path.
		$surveyBlockPublished = null;

		if (
			isset($callbackDataDto->responseBody['text'])
			&& !empty($callbackDataDto->responseBody['text'])
			&& !$hasCopilotData
		)
		{
			$text = $callbackDataDto->responseBody['text'];

			try
			{
				$classification = $this->classifyOutboundFiles(
					$callbackDataDto,
					$recoveredAnswerMessageId !== null,
				);
			}
			catch (\Throwable)
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			if (
				$recoveredAnswerMessageId !== null
				&& $recoveredOutboundFileReport !== null
				&& $classification === null
				&& $this->hasOutboundFiles($callbackDataDto)
			)
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}

			// The right to ask about this answer is decided before the answer is assembled: both
			// publication paths carry the very same form, and only one of them will publish it. An
			// answer this callback finds already published asks nobody anything - it publishes
			// nothing of its own - so no form is handed out for it at all.
			$surveyForm = $recoveredAnswerMessageId === null
				? $this->deliverSurveyForm($callbackDataDto)
				: null;

			// The publication of the answer may throw - the chat, the session repository and the
			// background work behind the message are all outside the survey - and nobody above catches
			// it. The record of the form would then stay open with no message behind it, and an open
			// form has no lifetime: this user would never be offered the survey again, and silently.
			// Every way out of the publication settles the record: the throw, the terminal paths that
			// return of their own, and the ordinary end.
			try
			{
				$surveyBlock = $this->buildSurveyBlock($surveyForm, $callbackDataDto);

				$mergedId = $recoveredAnswerMessageId === null
					? $this->replacePlaceholderWithFreshAnswer(
						$callbackDataDto,
						$callbackPendingId,
						$text,
						$classification,
						$surveyBlock,
						$outboundFileReport,
						$surveyBlockPublished,
					)
					: $recoveredAnswerMessageId;

				if ($mergedId !== null)
				{
					$messageId = $mergedId;
					$placeholderUsed = $recoveredAnswerMessageId === null;
				}
				else
				{
					$terminalOutcome = $contextId === null
						? null
						: $this->getSessionRepository()->getTerminalOutcome($contextId);
					if ($terminalOutcome === SessionRepository::TERMINAL_OUTCOME_STOPPED)
					{
						// The stop may have claimed the turn while the answer waited for the pending lock.
						// This also prevents the fallback fresh-message path from leaking the answer.
						return self::HTTP_CODE_OK;
					}
					if ($terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWER)
					{
						$recoveredAnswerMessageId = $this->findPublishedAnswerMessageId(
							$callbackDataDto->chatContext->chatId,
							(string)$contextId,
							(int)($callbackDataDto->sessionData['messageId'] ?? 0),
						);
						if ($recoveredAnswerMessageId === null)
						{
							$completed = $this->endTurnAsCompleted(
								$callbackDataDto->chatContext,
								SessionRepository::TERMINAL_OUTCOME_ANSWER,
							);

							return $completed === null ? self::HTTP_CODE_SERVICE_UNAVAILABLE : self::HTTP_CODE_OK;
						}

						$messageId = $recoveredAnswerMessageId;
						$outboundFileReport = $this->recoverOutboundFileDeliveryReport(
							$callbackDataDto->chatContext->chatId,
							$recoveredAnswerMessageId,
						);
						if (
							$outboundFileReport !== null
							&& $classification === null
							&& $this->hasOutboundFiles($callbackDataDto)
						)
						{
							try
							{
								$classification = $this->classifyOutboundFiles($callbackDataDto, true);
							}
							catch (\Throwable)
							{
								return self::HTTP_CODE_SERVICE_UNAVAILABLE;
							}
							if ($classification === null)
							{
								return self::HTTP_CODE_SERVICE_UNAVAILABLE;
							}
						}
						$ownsTerminalAnswer = true;
					}

					// The session is gone, so another terminal path already ended this turn - a concurrent
					// callback, or the confirmed stop, which also posts a "stopped by the user" notice.
					// Whether this turn had a placeholder does not change that: a turn without one posts
					// a fresh message, and that is precisely the message that would land under the notice.
					elseif (
						$contextId !== null && $contextId !== ''
						&& !$this->getSessionRepository()->existsByContextId($contextId)
					)
					{
						return self::HTTP_CODE_OK;
					}
					elseif ($contextId === null || $contextId === '')
					{
						$messageId = $this->postFreshAgentMessage(
							$callbackDataDto,
							$text,
							$aiService,
							$classification,
							$surveyBlock,
							$outboundFileReport,
							$surveyBlockPublished,
						);
					}
					else
					{
						$messageId = $this->postFreshAgentMessageAsTerminalOwner(
							$callbackDataDto,
							$text,
							$aiService,
							$classification,
							$surveyBlock,
							$outboundFileReport,
							$surveyBlockPublished,
						);
						if ($messageId === null)
						{
							return self::HTTP_CODE_SERVICE_UNAVAILABLE;
						}
						if ($messageId === 0)
						{
							return self::HTTP_CODE_OK;
						}
						$ownsTerminalAnswer = true;
					}
				}
			}
			finally
			{
				// The record of the form is written before the assembly, so the message it travelled
				// in is known only here - and the form is bound to that message only when the block
				// really travelled with it. Anything else closes the record: nobody was asked.
				$this->settleSurveyForm(
					$callbackDataDto,
					$surveyForm,
					(int)$messageId,
					$surveyBlockPublished,
				);
			}
		}

		if (!$placeholderUsed && $this->getReasoningPlanLifecycle()->isEnabled())
		{
			// A success that never reached the fold still ends the turn: read the position before the
			// cleanup below, it deletes the placeholder and the plan goes away with it.
			$this->getReasoningPlanLifecycle()->logDroppedWithPlaceholder(
				$callbackDataDto->chatContext->chatId,
				$this->resolvePendingPlaceholderId($contextId, $callbackPendingId),
				$contextId,
				ReasoningPlanLifecycle::TERMINAL_PATH_SUCCESS,
			);
		}

		$publishedAnswer = $messageId > 0 && $messageId !== (int)$callbackDataDto->sessionData['messageId'];
		$tailFileIds = $this->resolveTailFileIds($classification, $outboundFileReport);
		if ($publishedAnswer && is_string($contextId) && $contextId !== '')
		{
			$tailFileIds ??= (new OutboundFileIdCollector($this->getTracedLogger()))->collect(
				$callbackDataDto->responseBody['outbound_files'] ?? null,
				'ordinaryAnswerDelivery',
			);
			$delivery = $this->completeOrdinaryAnswerDelivery($callbackDataDto, $messageId, $tailFileIds);
			if ($delivery !== true)
			{
				return $delivery === false ? self::HTTP_CODE_OK : self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			$tailFileIds = [];
		}

		if (!($publishedAnswer && is_string($contextId) && $contextId !== '') && (
			!$placeholderUsed
			|| (
				$contextId !== null
				&& $contextId !== ''
				&& $this->getSessionRepository()->existsByContextId($contextId)
			)
		))
		{
			$cleanup = $this->dropSessionWithPlaceholder(
				$callbackDataDto->chatContext->chatId,
				$contextId,
				$callbackPendingId,
				$ownsTerminalAnswer ? SessionRepository::TERMINAL_OUTCOME_ANSWER : null,
			);
			if ($cleanup === null)
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			if ($cleanup === false)
			{
				return self::HTTP_CODE_OK;
			}
		}

		// The answer won: a stop request that was never confirmed goes away with the turn, and the
		// clients are released from the locked state.
		$this->getGenerationTerminationService()->completed(
			$callbackDataDto->chatContext->chatId,
			$callbackDataDto->chatContext->userId,
			$contextId,
			$callbackDataDto->chatContext->lastMessageId,
		);
		$this->emitExternalMentionReply($callbackDataDto, 'success');

		if ($chatAnalytics !== null)
		{
			if ($messageId > 0)
			{
				$this->getAnalyticsService()->saveChatAnalytics(
					$messageId,
					$callbackDataDto->chatContext->chatId,
					$chatAnalytics,
				);
			}
		}
		$this->getCallbackResultPostProcessor()->process(
			$callbackDataDto,
			$messageId,
			$tailFileIds,
		);
		if ($this->getAnswerVersionService()->isEnabled()
			&& $messageId > 0 && $messageId !== (int)$callbackDataDto->sessionData['messageId'])
		{
			$tailIds = $this->resolveTailFileIds($classification, $outboundFileReport)
				?? (new OutboundFileIdCollector($this->getTracedLogger()))->collect(
					$callbackDataDto->responseBody['outbound_files'] ?? null,
					'answerVersionReadiness',
				);
			if ($this->getCallbackResultPostProcessor()->areFilesDelivered(
				$callbackDataDto->chatContext->chatId, (string)$contextId, $tailIds,
			))
			{
				try
				{
					$this->getMessageParamsRepository()->setAnswerVersionDeliveryReady(
						$messageId, $callbackDataDto->chatContext->chatId, true,
					);
				}
				catch (\Throwable)
				{
					// Delivery succeeded; a missing readiness update only keeps adoption disabled.
				}
			}
		}
		$this->getAnalyticsService()->sendReceivedResultSuccessEvent($chatAnalytics);

		return self::HTTP_CODE_OK;
	}

	public function processErrorCallback(): ?int
	{
		$callbackData = $this->prepareCallbackData();
		if ($callbackData['status'] !== self::HTTP_CODE_OK || $callbackData['data'] === null)
		{
			return $callbackData['status'];
		}

		$callbackDataDto = CallbackDataDto::fromArray($callbackData['data']);
		$scheduledStatus = $this->processScheduledCallback($callbackDataDto, false);
		if ($scheduledStatus !== null)
		{
			return $scheduledStatus;
		}
		$versionedStatus = $this->processVersionedCallback($callbackDataDto, 'error');
		if ($versionedStatus !== null)
		{
			return $versionedStatus;
		}
		if (!$this->confirmGroupRegenerationCallback($callbackDataDto))
		{
			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}

		if ($this->isOriginalMessageDeleted((int)$callbackDataDto->sessionData['messageId']))
		{
			// Same as on the success path: the question is gone, the turn is not - it has to be
			// closed here or the chat stays locked for the hour a session lives.
			$cleanup = $this->dropSessionWithPlaceholder(
				$callbackDataDto->chatContext->chatId,
				$callbackDataDto->chatContext->contextId,
			);
			if ($cleanup === null)
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			if ($cleanup === false)
			{
				return self::HTTP_CODE_OK;
			}
			$this->endTurnAsFailure($callbackDataDto->chatContext);

			return self::HTTP_CODE_OK;
		}

		$error = $callbackDataDto->responseBody['error'] ?? null;
		if ($error !== null)
		{
			$this->getTracedLogger()->error(is_array($error) ? Json::encode($error) : (string)$error);
		}

		$outcome = $this->sendAiAssistantError(
			$callbackDataDto->chatContext,
			Loc::getMessage(Enum\ErrorMessage::AiServiceError->value),
			Enum\ErrorMessage::AiServiceError->name,
		);
		if ($outcome === PendingPlaceholderOutcome::Retry)
		{
			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}
		if ($outcome === PendingPlaceholderOutcome::Finalized)
		{
			return self::HTTP_CODE_OK;
		}
		if (!$this->finishErrorCallback($callbackDataDto->chatContext))
		{
			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}
		$this->emitExternalMentionReply(
			$callbackDataDto,
			AiClient::mapExternalMentionErrorStatus(is_array($error) ? ($error['code'] ?? null) : $error),
		);

		return self::HTTP_CODE_OK;
	}

	private function emitExternalMentionReply(CallbackDataDto $callback, string $status): void
	{
		$messageId = (int)($callback->sessionData['messageId'] ?? 0);
		try
		{
			if (
				$messageId <= 0
				|| $callback->chatContext->contextId === null
				|| $callback->chatContext->contextId === ''
				|| ($callback->sessionData['originType'] ?? null)
					!== SessionOriginDto::TYPE_EXTERNAL_MENTION_ANALYTICS
			)
			{
				return;
			}

			$repository = $this->getMessageParamsRepository();
			$snapshot = AiClient::getExternalMentionAnalyticsSnapshot($repository, $messageId);
			if (
				$snapshot === null
				|| $this->isOriginalMessageDeleted($messageId)
				|| $this->isStoppedOutcome($callback->chatContext->contextId)
			)
			{
				return;
			}

			AiClient::emitExternalMentionAnalytics($repository, $messageId, 'copilot_reply', $status, $snapshot);
		}
		catch (\Throwable)
		{
			try
			{
				$this->getTracedLogger()->warning('External mention reply analytics skipped', [
					'messageId' => $messageId, 'reason' => 'callback_dependency_failure',
				]);
			}
			catch (\Throwable)
			{
			}
		}
	}

	public function processCommandCallBack(): ?int
	{
		$callbackData = $this->prepareCallbackData();
		if ($callbackData['status'] !== self::HTTP_CODE_OK || $callbackData['data'] === null)
		{
			return $callbackData['status'];
		}

		$callbackDataDto = CallbackDataDto::fromArray($callbackData['data']);
		$this->logExternalOperationParseIssue($callbackDataDto);
		if (
			($callbackDataDto->sessionData['originType'] ?? null)
			=== SessionOriginDto::TYPE_SCHEDULED_TASK
			&& !$this->getScheduledTaskCallbackService()->canProcessIntermediateCallback($callbackDataDto)
		)
		{
			return self::HTTP_CODE_OK;
		}
		$versionedStatus = $this->processVersionedCallback($callbackDataDto, 'command');
		if ($versionedStatus !== null)
		{
			return $versionedStatus;
		}
		if (!$this->confirmGroupRegenerationCallback($callbackDataDto))
		{
			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}

		if ($this->isOriginalMessageDeleted((int)$callbackDataDto->sessionData['messageId']))
		{
			return self::HTTP_CODE_OK;
		}

		$messageId = (int)$callbackDataDto->sessionData['messageId'];
		if ($callbackDataDto->externalOperationMayContinue)
		{
			$this->getStopEvidenceService()->acceptIntermediate((string)$callbackDataDto->chatContext->contextId);
		}

		$this->processCommands($callbackDataDto, $messageId, isTerminalCallback: false);

		return self::HTTP_CODE_OK;
	}

	/**
	 * With a contextId the session read wins — a substep may have swapped the bubble since the
	 * callback was issued; without it the callback id is the only handle.
	 */
	private function resolvePendingPlaceholderId(?string $contextId, ?int $callbackPendingId): ?int
	{
		if ($contextId === null || $contextId === '')
		{
			return $callbackPendingId;
		}

		return $this->getSessionRepository()->getAgentMessageId($contextId);
	}

	/**
	 * An outcome the portal does not recognise is an ordinary answer: swallowing the text that came
	 * with it would be a worse failure than ignoring an outcome we cannot act on.
	 */
	protected function isConfirmedStop(CallbackDataDto $callbackDataDto): bool
	{
		return ($callbackDataDto->responseBody['outcome'] ?? null) === self::OUTCOME_STOPPED;
	}

	protected function getStopEvidenceService(): StopEvidenceService
	{
		return ServiceLocator::getInstance()->get(StopEvidenceService::class);
	}

	protected function getStoppedTurnFinalizer(): StoppedTurnFinalizer
	{
		return ServiceLocator::getInstance()->get(StoppedTurnFinalizer::class);
	}

	private function logExternalOperationParseIssue(CallbackDataDto $callbackDataDto): void
	{
		if ($callbackDataDto->externalOperationParseReason === null)
		{
			return;
		}

		$this->getTracedLogger()->warning(
			'External operation warning contained ignored data: {reason}; chat {chatId}; message {agentMessageId}',
			[
				'reason' => $callbackDataDto->externalOperationParseReason,
				'chatId' => $callbackDataDto->chatContext->chatId,
				'agentMessageId' => (int)($callbackDataDto->sessionData['agentMessageId'] ?? 0),
			],
		);
	}

	/** An interrupt that failed is an error, never a stop: the user must not be told the turn stopped. */
	private function endTurnAsFailure(ChatContextDto $chatContext): void
	{
		if ($this->isStoppedOutcome($chatContext->contextId))
		{
			return;
		}

		$this->getGenerationTerminationService()->failed(
			$chatContext->chatId,
			$chatContext->userId,
			$chatContext->contextId,
			$chatContext->lastMessageId,
		);
	}

	private function finishErrorCallback(ChatContextDto $chatContext): bool
	{
		$contextId = $chatContext->contextId;
		if (
			$contextId !== null
			&& $contextId !== ''
			&& $this->getSessionRepository()->existsByContextId($contextId)
		)
		{
			$cleanup = $this->dropSessionWithPlaceholder($chatContext->chatId, $contextId);
			if ($cleanup !== true)
			{
				return $cleanup === false;
			}
		}

		$this->endTurnAsFailure($chatContext);

		return true;
	}

	/**
	 * Ends a turn that produced no answer to show but did not fail either - the question it belonged
	 * to is gone. Drops the session first: chat load reads a running generation from that row, so it
	 * has to be gone before the clients are told the turn is over.
	 */
	private function endTurnAsCompleted(
		ChatContextDto $chatContext,
		?string $expectedTerminalOutcome = null,
	): ?bool
	{
		$cleanup = $this->dropSessionWithPlaceholder(
			$chatContext->chatId,
			$chatContext->contextId,
			expectedTerminalOutcome: $expectedTerminalOutcome,
		);
		if ($cleanup !== true)
		{
			return $cleanup;
		}

		$this->getGenerationTerminationService()->completed(
			$chatContext->chatId,
			$chatContext->userId,
			$chatContext->contextId,
			$chatContext->lastMessageId,
		);

		return true;
	}

	/**
	 * The only way a turn's coordination row may be dropped: never bare, always with the pending
	 * bubble that hangs on it. See ContextualStatusResponseService::dropSessionAndPendingBubble.
	 *
	 * @internal protected only as a test seam (the terminal tests record the teardown); not a stable override point.
	 */
	protected function dropSessionWithPlaceholder(
		int $chatId,
		?string $contextId,
		?int $pendingMessageId = null,
		?string $expectedTerminalOutcome = null,
	): ?bool
	{
		return $this->getContextualStatusResponseService()->dropSessionAndPendingBubble(
			$chatId,
			$pendingMessageId,
			$contextId,
			$expectedTerminalOutcome,
		);
	}

	private function completeOrdinaryAnswerDelivery(CallbackDataDto $data, int $messageId, array $tailFileIds): ?bool
	{
		$chat = $data->chatContext;
		$contextId = (string)$chat->contextId;
		$lockKey = SendContextualStatus::buildPendingLockKey($chat->chatId, $contextId);
		$connection = Application::getConnection();
		if ($lockKey === null || !$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return null;
		}
		try
		{
			$session = (new SessionManager())->getSessionData($contextId);
			if ($session === null)
			{
				return false;
			}
			if ((int)$session['chatId'] !== $chat->chatId || (int)$session['userId'] !== $chat->userId
				|| (int)$session['messageId'] !== (int)$data->sessionData['messageId']
				|| $this->getSessionRepository()->getTerminalOutcome($contextId) !== SessionRepository::TERMINAL_OUTCOME_ANSWER
				|| $this->findPublishedAnswerMessageId($chat->chatId, $contextId, (int)$session['messageId']) !== $messageId)
			{
				return false;
			}
			if ($tailFileIds !== [] && !$this->getCallbackResultPostProcessor()->deliverOrdinaryFiles(
				$data, $tailFileIds,
			))
			{
				return null;
			}

			return $this->dropSessionPreservingPublishedAnswer($chat, $messageId) === true ? true : null;
		}
		catch (\Throwable)
		{
			return null;
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	/** @internal Published ordinary answers outlive their native coordination row. */
	protected function dropSessionPreservingPublishedAnswer(ChatContextDto $chatContext, int $messageId): ?bool
	{
		return $this->getContextualStatusResponseService()->dropSessionPreservingOutputs(
			$chatContext->chatId, (string)$chatContext->contextId, [$messageId],
		);
	}

	protected function getGenerationTerminationService(): GenerationTerminationService
	{
		return ServiceLocator::getInstance()->get(GenerationTerminationService::class);
	}

	private function isStoppedOutcome(?string $contextId): bool
	{
		return $contextId !== null
			&& $this->getSessionRepository()->getTerminalOutcome($contextId)
				=== SessionRepository::TERMINAL_OUTCOME_STOPPED;
	}

	private function processMartaError(array $error, ChatContextDto $chatContext): PendingPlaceholderOutcome
	{
		$rawCode = $error['code'] ?? null;
		$code = $this->resolveMartaErrorCode($error);
		$enumCase = Enum\ErrorMessage::tryFrom($code);
		$messageErrorCode = is_string($rawCode) && $rawCode !== ''
			? ($enumCase?->name ?? $code)
			: Enum\ErrorMessage::AiServiceError->name;
		$fallbackText = is_string($error['fallback_text'] ?? null) && $error['fallback_text'] !== ''
			? $error['fallback_text']
			: Loc::getMessage(Enum\ErrorMessage::AiServiceError->value);
		$text = Loc::getMessage($code) ?: $fallbackText;

		$this->getTracedLogger()->error(sprintf(
			'Marta error callback: %s',
			$this->formatMartaErrorCodeForLog($rawCode, $code),
		));

		return $this->sendAiAssistantError($chatContext, $text, $messageErrorCode);
	}

	private function persistRouterMode(CallbackDataDto $callbackDataDto): void
	{
		$raw = $callbackDataDto->responseBody['processing_mode'] ?? null;
		if ($raw === null)
		{
			return;
		}

		if (RouterMode::tryFrom((string)$raw) !== RouterMode::Orchestrated)
		{
			return;
		}

		$chatId = $callbackDataDto->chatContext->chatId;
		if ($chatId <= 0)
		{
			return;
		}

		$this->getChatRouterModeRepository()->setOrchestratedMode($chatId);
	}

	private function resolveMartaErrorCode(array $error): string
	{
		$code = $error['code'] ?? null;

		return is_string($code) && $code !== ''
			? $code
			: Enum\ErrorMessage::AiServiceError->value;
	}

	private function formatMartaErrorCodeForLog(mixed $rawCode, string $resolvedCode): string
	{
		if (is_string($rawCode) && $rawCode !== '')
		{
			return $rawCode;
		}

		return sprintf('invalid code type: %s, fallback to %s', get_debug_type($rawCode), $resolvedCode);
	}

	private function processCommands(
		CallbackDataDto $callbackDataDto,
		int $messageId,
		bool $isTerminalCallback,
	): void
	{
		$this->getCallbackResultPostProcessor()->processCommands(
			$callbackDataDto,
			$messageId,
			$isTerminalCallback,
		);
	}

	/** @internal protected only as a test seam (the call-site test records the merge); not a stable override point. */
	protected function replacePlaceholderWithFreshAnswer(
		CallbackDataDto $callbackDataDto,
		?int $callbackPendingId,
		string $text,
		?OutboundFileClassificationDto $classification,
		?BlockItem $surveyBlock = null,
		?OutboundFileDeliveryReportDto &$outboundFileReport = null,
		?bool &$surveyBlockPublished = null,
	): ?int
	{
		return $this->getContextualStatusResponseService()->replacePlaceholderWithFreshAnswer(
			$callbackPendingId,
			$callbackDataDto->chatContext->chatId,
			$text,
			$callbackDataDto->chatContext->contextId,
			$callbackDataDto->responseBody,
			$callbackDataDto->chatContext,
			preserveSession: true,
			classification: $classification,
			surveyBlock: $surveyBlock,
			outboundFileReport: $outboundFileReport,
			surveyBlockPublished: $surveyBlockPublished,
		);
	}

	/** @internal protected only as a test seam (the duplicate-answer test records the post); not a stable override point. */
	protected function postFreshAgentMessage(
		CallbackDataDto $callbackDataDto,
		string $text,
		AiBot $aiService,
		?OutboundFileClassificationDto $classification = null,
		?BlockItem $surveyBlock = null,
		?OutboundFileDeliveryReportDto &$outboundFileReport = null,
		?bool &$surveyBlockPublished = null,
	): int
	{
		$outboundFileReport = null;
		$surveyBlockPublished = null;

		$responseMessage = new DefaultMessage($text);
		$responseMessage->addParam(
			new DefaultParameter('contextId', $callbackDataDto->sessionData['contextId'] ?? ''),
		);
		$this->addFinalAnswerMetadata($responseMessage, $callbackDataDto);
		$responseMessage->setSources($callbackDataDto->responseBody['sources'] ?? []);
		$responseMessage->setOutboundFileClassification($classification);
		$responseMessage->setSurveyBlock($surveyBlock);
		$this->getSuggestionKeyboardBuilder()->attachButtons(
			$responseMessage,
			$callbackDataDto->responseBody,
			$callbackDataDto->chatContext,
		);

		$traceId = $callbackDataDto->responseBody['langfuse_trace_id'] ?? null;
		if (Feature::getInstance()->isMessageVoteFeedbackEnabled() && LangfuseTraceId::isValid($traceId))
		{
			$responseMessage->addParam(new DefaultParameter(LangfuseTraceId::PARAM_NAME, $traceId));
		}

		$messageId = $aiService->onAgentMessage($callbackDataDto->chatContext, $responseMessage);
		if ($messageId > 0 && $this->getAnswerVersionService()->isEnabled())
		{
			$this->getMessageParamsRepository()->setAnswerVersionDeliveryReady(
				$messageId, $callbackDataDto->chatContext->chatId, false,
			);
		}
		// The publication writes the report onto the message it posted, and only when it really posted it.
		$outboundFileReport = $responseMessage->getOutboundFileDeliveryReport();
		$surveyBlockPublished = $responseMessage->isSurveyBlockPublished();

		return $messageId;
	}

	/**
	 * Publishes the fallback answer only after it has claimed the terminal path under the lock
	 * shared with the confirmed-stop finalizer.
	 *
	 * @return int|null positive message id on publication, zero when another terminal path won,
	 *                  null when the callback must be retried
	 */
	protected function postFreshAgentMessageAsTerminalOwner(
		CallbackDataDto $callbackDataDto,
		string $text,
		AiBot $aiService,
		?OutboundFileClassificationDto $classification = null,
		?BlockItem $surveyBlock = null,
		?OutboundFileDeliveryReportDto &$outboundFileReport = null,
		?bool &$surveyBlockPublished = null,
	): ?int
	{
		$contextId = (string)$callbackDataDto->chatContext->contextId;
		$lockKey = SendContextualStatus::buildPendingLockKey(
			$callbackDataDto->chatContext->chatId,
			$contextId,
		);
		if ($lockKey === null)
		{
			return null;
		}

		$connection = Application::getConnection();
		if (!$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return null;
		}

		try
		{
			$sessionRepository = $this->getSessionRepository();
			if (!$sessionRepository->existsByContextId($contextId))
			{
				return 0;
			}
			$terminalOutcome = $sessionRepository->getTerminalOutcome($contextId);
			if (
				$terminalOutcome === SessionRepository::TERMINAL_OUTCOME_STOPPED
				|| $terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWER
			)
			{
				return 0;
			}
			if ($terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWERING)
			{
				$publishedMessageId = $this->findPublishedAnswerMessageId(
					$callbackDataDto->chatContext->chatId,
					$contextId,
					(int)($callbackDataDto->sessionData['messageId'] ?? 0),
				);
				if ($publishedMessageId !== null)
				{
					$outboundFileReport = $this->recoverOutboundFileDeliveryReport(
						$callbackDataDto->chatContext->chatId,
						$publishedMessageId,
					);
					if (!$sessionRepository->markAnswer($contextId))
					{
						return null;
					}

					return $publishedMessageId;
				}
			}
			if (
				$terminalOutcome !== SessionRepository::TERMINAL_OUTCOME_ANSWERING
				&& !$sessionRepository->markAnswering($contextId)
			)
			{
				return null;
			}

			$messageId = $this->postFreshAgentMessage(
				$callbackDataDto,
				$text,
				$aiService,
				$classification,
				$surveyBlock,
				$outboundFileReport,
				$surveyBlockPublished,
			);

			if ($messageId <= 0)
			{
				$sessionRepository->clearTerminalOutcome($contextId);

				return null;
			}

			if (!$sessionRepository->markAnswer($contextId))
			{
				return null;
			}

			return $messageId;
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	/** @internal protected only as a test seam for fallback publication recovery. */
	protected function findPublishedAnswerMessageId(
		int $chatId,
		string $contextId,
		int $triggerMessageId,
	): ?int
	{
		$messageId = $this->getMessageParamsRepository()->findDefaultMessageIdByContextId(
			$chatId,
			$contextId,
			$triggerMessageId,
		);
		if ($messageId === null || Chat::getInstance($chatId)->getMessage($messageId) === null)
		{
			return null;
		}

		return $messageId;
	}

	/** @internal protected only as a test seam for fallback publication recovery. */
	protected function recoverOutboundFileDeliveryReport(
		int $chatId,
		int $messageId,
	): ?OutboundFileDeliveryReportDto
	{
		$message = Chat::getInstance($chatId)->getMessage($messageId);
		if ($message === null)
		{
			throw new \RuntimeException(sprintf('Published answer message %d is unavailable', $messageId));
		}

		$blocksBuilder = $message->getBlocksBuilder();
		if ($blocksBuilder === null)
		{
			return null;
		}

		return new OutboundFileDeliveryReportDto(
			deliveredInBlockFileIds: $blocksBuilder
				->getBlockById(AnswerPayloadAssembler::FILE_BLOCK_ID)?->getFiles() ?? [],
			deliveredInGalleryFileIds: $blocksBuilder
				->getBlockById(AnswerPayloadAssembler::GALLERY_BLOCK_ID)?->getFiles() ?? [],
		);
	}

	private function addFinalAnswerMetadata(DefaultMessage $message, CallbackDataDto $callbackDataDto): void
	{
		$triggerMessageId = (int)($callbackDataDto->sessionData['messageId'] ?? 0);
		if ($triggerMessageId <= 0)
		{
			return;
		}

		$message->addParam(new DefaultParameter(Params::COPILOT_TRIGGER_MESSAGE_ID, $triggerMessageId));
		if (SendContextualStatus::isCopilotSender($callbackDataDto->chatContext->botId))
		{
			$copilotRole = $this->resolveRequestCopilotRole($triggerMessageId);
			if ($copilotRole !== null)
			{
				$message->addParam(new DefaultParameter(Params::COPILOT_ROLE, $copilotRole));
			}
		}

		$mode = match ($callbackDataDto->responseBody['processing_mode'] ?? null)
		{
			'single_turn' => 'simple',
			self::PROCESSING_MODE_AGENT => 'agent',
			default => null,
		};
		if ($mode !== null)
		{
			$message->addParam(new DefaultParameter('aiResponseMode', $mode));
		}

		$sessionUserId = $callbackDataDto->chatContext->userId;
		if ($sessionUserId > 0)
		{
			$message->addParam(new DefaultParameter(ImBot::PARAM_SESSION_USER_ID, $sessionUserId));
		}
	}

	private function resolveRequestCopilotRole(int $messageId): ?string
	{
		try
		{
			$params = $this->getMessageParamsRepository()->getMessageParams($messageId);
			$role = $params[PendingPlaceholderCreator::REQUEST_COPILOT_ROLE_KEY] ?? null;

			return is_string($role) && $role !== '' ? $role : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function processCopilotData(CallbackDataDto $callbackDataDto, int $messageId): void
	{
		if (!isset($callbackDataDto->responseBody['copilot_data']))
		{
			return;
		}

		if (!is_array($callbackDataDto->responseBody['copilot_data']))
		{
			return;
		}

		$copilotData = $callbackDataDto->responseBody['copilot_data'];

		if (!isset($copilotData['original_question']))
		{
			return;
		}

		$commandData = [
			'messageId' => $messageId,
			'message' => $callbackDataDto->responseBody['text'] ?? '',
			'originalQuestion' => $copilotData['original_question'],
			'contextSummary' => $copilotData['context_summary'] ?? null,
		];

		$this->processCommand(
			$callbackDataDto->chatContext,
			'showCopilotMessage',
			$commandData,
		);
	}

	private function attachSuggestionButtons(
		DefaultMessage $message,
		array $responseBody,
		ChatContextDto $chatContext,
	): void
	{
		if (!Feature::getInstance()->isContextualSuggestsEnabled())
		{
			return;
		}

		$contextualSuggestions = $responseBody['contextual_suggestions'] ?? null;
		if (!is_array($contextualSuggestions))
		{
			return;
		}

		$mentionPrefix = CopilotMentionHelper::buildPrefix($chatContext);

		foreach (array_slice($contextualSuggestions, 0, 3) as $suggestion)
		{
			if (!is_array($suggestion) || empty($suggestion['text']) || !is_string($suggestion['text']))
			{
				continue;
			}

			$triggerCode = is_string($suggestion['triggerCode'] ?? null) ? $suggestion['triggerCode'] : '';
			if ($triggerCode !== '')
			{
				$entityId = isset($suggestion['entityId']) ? (string)$suggestion['entityId'] : '';
				if ($entityId === '')
				{
					$this->getTracedLogger()->error(sprintf(
						'runTrigger suggestion ignored: triggerCode=%s without entityId',
						$triggerCode,
					));

					continue;
				}

				$message->addButton(
					title: $suggestion['text'],
					text: $suggestion['text'],
					link: null,
					command: 'runTrigger',
					commandData: [
						'triggerCode' => $triggerCode,
						'entityId' => $entityId,
						'context' => is_array($suggestion['context'] ?? null) ? $suggestion['context'] : [],
					],
					buttonStyle: ButtonStyle::Base,
				);

				continue;
			}

			$message->addButton(
				title: $suggestion['text'],
				text: $mentionPrefix . $suggestion['text'],
				link: null,
				buttonStyle: ButtonStyle::Base,
			);
		}
	}

	/** @internal Authenticated callback classification seam. */
	protected function inspectAnswerVersionCallback(CallbackDataDto $data): array
	{
		$params = $this->answerVersionCallbackParams;
		$this->answerVersionCallbackParams = null;

		return $this->getAnswerVersionService()->inspectCallback(
			$data->chatContext->chatId,
			(int)($data->sessionData['messageId'] ?? $data->chatContext->lastMessageId),
			(string)$data->chatContext->contextId,
			(int)($data->sessionData['agentMessageId'] ?? 0),
			$params,
		);
	}

	protected function getAnswerVersionService(): AnswerVersionService
	{
		return ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	private function processVersionedCallback(CallbackDataDto $data, string $mode): ?int
	{
		try
		{
			$inspection = $this->inspectAnswerVersionCallback($data);
			if ($inspection['kind'] === 'unversioned')
			{
				return null;
			}
			if ($inspection['kind'] === 'stale')
			{
				return self::HTTP_CODE_OK;
			}
			$chat = $data->chatContext;
			$contextId = (string)$chat->contextId;
			$triggerId = (int)($data->sessionData['messageId'] ?? $chat->lastMessageId);
			$attempt = $inspection['attempt'] ?? $inspection['chain']['currentAttempt'] ?? [];
			if (in_array($inspection['kind'], ['deleted', 'terminal'], true))
			{
				return $this->completeVersionedCallback($data, $mode);
			}
			$service = $this->getAnswerVersionService();
			$attemptId = $attempt['id'];
			if ($this->getSessionRepository()->getTerminalOutcome($contextId)
				=== SessionRepository::TERMINAL_OUTCOME_ANSWERING)
			{
				// Expiry owns publication until its failed result has been committed.
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			$service->confirmAttempt($triggerId, $attemptId, $contextId);
			$service->emitAttemptAnalytics($triggerId, $attemptId, 'accepted');
			if ($mode === 'command')
			{
				if ($data->externalOperationMayContinue)
				{
					$this->getStopEvidenceService()->acceptIntermediate($contextId);
				}
				$this->processCommands($data, $triggerId, false);

				return self::HTTP_CODE_OK;
			}
			if ($this->isConfirmedStop($data)
				|| $this->getSessionRepository()->getTerminalOutcome($contextId) === SessionRepository::TERMINAL_OUTCOME_STOPPED)
			{
				return $this->getStoppedTurnFinalizer()->finalize($contextId, $data->externalOperationMayContinue)
					? self::HTTP_CODE_OK : self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			$failed = $mode === 'error' || !empty($data->responseBody['error']);
			if (!$failed)
			{
				$this->persistRouterMode($data);
			}
			$fileIds = (new OutboundFileIdCollector($this->getTracedLogger()))->collect(
				$data->responseBody['outbound_files'] ?? null,
				'answerVersionDelivery',
			);
			$attempt = $service->beginDelivery($triggerId, $attemptId, $contextId, $fileIds);
			if ($attempt === null)
			{
				return self::HTTP_CODE_OK;
			}
			$messageId = $this->findPublishedAnswerMessageId($chat->chatId, $contextId, $triggerId);
			$report = $messageId === null ? null : $this->recoverOutboundFileDeliveryReport($chat->chatId, $messageId);
			$text = (string)($data->responseBody['text'] ?? '');
			$visible = $text !== '' || !empty($data->responseBody['sources'])
				|| $this->getContextualStatusResponseService()->hasVisiblePendingResult(
					$this->getSessionRepository()->getAgentMessageId($contextId),
				);
			if ($messageId === null && ($visible || $failed))
			{
				$body = $data->responseBody;
				if ($failed && $text === '')
				{
					$text = (string)Loc::getMessage(Enum\ErrorMessage::AiServiceError->value);
				}
				$messageId = $this->publishVersionedAnswer($data, $text, $body, $report);
				if ($messageId === null)
				{
					return self::HTTP_CODE_SERVICE_UNAVAILABLE;
				}
			}
			if ($messageId !== null)
			{
				$delivered = $report === null ? [] : [
					...$report->deliveredInBlockFileIds, ...$report->deliveredInGalleryFileIds,
				];
				if (!$service->recordOutput($triggerId, $attemptId, $contextId, $messageId,
					$visible ? 'main' : 'status', $delivered))
				{
					return self::HTTP_CODE_SERVICE_UNAVAILABLE;
				}
			}
			$lockKey = SendContextualStatus::buildPendingLockKey($chat->chatId, $contextId);
			$connection = Application::getConnection();
			if (!$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			try
			{
				$fresh = $this->inspectAnswerVersionCallback($data);
				if ($fresh['kind'] !== 'current')
				{
					return self::HTTP_CODE_OK;
				}
				$current = $fresh['attempt'];
				if (!$this->getCallbackResultPostProcessor()->deliverVersionedFiles($data,
					$current['pendingFileIds'],
					static fn(int $id, array $ids): bool => $service->recordOutput(
						$triggerId, $attemptId, $contextId, $id, 'file', $ids,
					)))
				{
					return self::HTTP_CODE_SERVICE_UNAVAILABLE;
				}
				$delivered = $service->getChain($triggerId)['currentAttempt'];
				$withoutVisibleResult = !$failed && $delivered['outputMessageIds'] === []
					&& $delivered['pendingFileIds'] === [];
				if (!$service->finishAttempt($triggerId, $attemptId, $contextId,
					$failed || $withoutVisibleResult ? 'failed' : 'success', $visible ? $messageId : null,
					completeWithoutVisibleResult: $withoutVisibleResult))
				{
					return self::HTTP_CODE_SERVICE_UNAVAILABLE;
				}
			}
			finally
			{
				$connection->unlock($lockKey);
			}
			if ($messageId !== null)
			{
				$this->getMessageParamsRepository()->setAnswerVersionDeliveryReady($messageId, $chat->chatId, true);
			}

			return $this->completeVersionedCallback($data, $mode);
		}
		catch (\Throwable $error)
		{
			$this->getTracedLogger()->error('Answer version callback could not complete: {type}', ['type' => $error::class]);

			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}
	}

	private function completeVersionedCallback(CallbackDataDto $data, string $mode): int
	{
		$chat = $data->chatContext;
		$contextId = (string)$chat->contextId;
		$triggerId = (int)($data->sessionData['messageId'] ?? $chat->lastMessageId);
		$lockKey = SendContextualStatus::buildPendingLockKey($chat->chatId, $contextId);
		$connection = Application::getConnection();
		if (!$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}
		try
		{
			$fresh = $this->inspectAnswerVersionCallback($data);
			if ($fresh['kind'] === 'stale')
			{
				return self::HTTP_CODE_OK;
			}
			if (!in_array($fresh['kind'], ['deleted', 'terminal'], true))
			{
				return self::HTTP_CODE_SERVICE_UNAVAILABLE;
			}
			$attempt = $fresh['attempt'] ?? [];
			$outputIds = $attempt['outputMessageIds'] ?? [];
			if ((($attempt['postProcessingCompleted'] ?? false) !== true
					|| array_key_exists('postProcessingProgress', $attempt))
				&& (($attempt['state'] ?? null) === 'success'
					|| (($attempt['state'] ?? null) === 'failed' && $outputIds === []
						&& array_key_exists('postProcessingCompleted', $attempt))))
			{
				if ($mode !== 'success' || !empty($data->responseBody['error']))
				{
					return self::HTTP_CODE_SERVICE_UNAVAILABLE;
				}
				$messageId = $fresh['chain']['v2']['mainMessageId'] ?? $triggerId;
				$service = $this->getAnswerVersionService();
				$this->getCallbackResultPostProcessor()->processVersionedCommandsWithProgress(
					$data, $messageId, $attempt['id'],
					static fn(string $fingerprint, int $total): ?array => $service->bindAttemptPostProcessing(
						$triggerId, $attempt['id'], $contextId, $fingerprint, $total,
					),
					static fn(string $fingerprint, int $step): bool => $service->recordAttemptPostProcessingStep(
						$triggerId, $attempt['id'], $contextId, $fingerprint, $step,
					),
				);
				if (!$this->getAnswerVersionService()->completeAttemptPostProcessing($triggerId, $attempt['id'], $contextId))
				{
					return self::HTTP_CODE_SERVICE_UNAVAILABLE;
				}
			}
		}
		finally
		{
			$connection->unlock($lockKey);
		}

		return $this->cleanupVersionedCallback($data, $outputIds);
	}

	protected function publishVersionedAnswer(CallbackDataDto $data, string $text, array $body,
		?OutboundFileDeliveryReportDto &$report): ?int
	{
		$statusOnly = empty($data->responseBody['text']) && empty($data->responseBody['sources'])
			&& !$this->getContextualStatusResponseService()->hasVisiblePendingResult(
				$this->getSessionRepository()->getAgentMessageId((string)$data->chatContext->contextId),
			);

		return $this->getContextualStatusResponseService()->replacePlaceholderWithFreshAnswer(
			$data->sessionData['agentMessageId'] ?? null, $data->chatContext->chatId, $text,
			$data->chatContext->contextId, $body, $data->chatContext,
			preserveSession: true, classification: $statusOnly ? null : $this->classifyOutboundFiles($data, false),
			allowWithoutPlaceholder: true, outboundFileReport: $report, versionedResult: true,
			statusOnly: $statusOnly,
		);
	}

	protected function cleanupVersionedCallback(CallbackDataDto $data, array $outputMessageIds): int
	{
		$chat = $data->chatContext;
		$chain = $this->getAnswerVersionService()->getChain((int)($data->sessionData['messageId'] ?? $chat->lastMessageId));
		$failed = ($chain['currentAttempt']['state'] ?? null) === 'failed';
		if (!$this->getContextualStatusResponseService()->dropSessionPreservingOutputs(
			$chat->chatId, (string)$chat->contextId, $outputMessageIds,
		))
		{
			return self::HTTP_CODE_SERVICE_UNAVAILABLE;
		}
		$method = $failed ? 'failed' : 'completed';
		$this->getGenerationTerminationService()->$method(
			$chat->chatId, $chat->userId, $chat->contextId, $chat->lastMessageId,
		);

		return self::HTTP_CODE_OK;
	}

	/** @internal protected only as a test seam (the termination test hands the parsed callback over); not a stable override point. */
	protected function prepareCallbackData(): array
	{
		$this->answerVersionCallbackParams = null;
		['status' => $status, 'data' => $data] = $this->processCallbackRequest();
		if ($status !== self::HTTP_CODE_OK)
		{
			return ['status' => $status, 'data' => null];
		}

		$sessionData = $data['sessionData'] ?? null;
		if (!is_array($sessionData))
		{
			return ['status' => self::HTTP_CODE_OK, 'data' => null];
		}

		Loader::requireModule('im');

		if ($this->getAnswerVersionService()->isEnabled())
		{
			$params = $this->getMessageParamsRepository()->getMessagesParams(array_values(array_filter(
				[(int)$sessionData['messageId'], (int)($sessionData['agentMessageId'] ?? 0)],
				static fn(int $id): bool => $id > 0,
			)));
			$hasState = false;
			foreach ($params as $messageParams)
			{
				$hasState = $hasState || array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $messageParams)
					|| array_key_exists(MessageParamsRepository::ANSWER_VERSION_REF, $messageParams)
					|| array_key_exists(MessageParamsRepository::ANSWER_VERSION_CONTINUATION, $messageParams);
			}
			if (!$hasState)
			{
				// Only absence is reused for the first read-only classification; locked checks are fresh.
				$this->answerVersionCallbackParams = $params;
			}

			if ((int)$sessionData['messageId'] > 0 && !$this->getAnswerVersionService()->confirmContinuationForContext(
				(int)$sessionData['chatId'], (int)$sessionData['messageId'], (string)$sessionData['contextId'],
				$params[(int)$sessionData['messageId']] ?? [],
			))
			{
				return ['status' => self::HTTP_CODE_OK, 'data' => null];
			}
		}
		$aiService = $this->getAiService();
		$lastMessageId = (int)$sessionData['messageId'];
		$chatContext = new ChatContextDto(
			(int)$sessionData['chatId'],
			(int)$sessionData['userId'],
			(int)($sessionData['botId'] ?? $aiService->getBotId()),
			$lastMessageId,
			isset($sessionData['contextId']) ? (string)$sessionData['contextId'] : null,
			ImBot::shouldReplyToParent($lastMessageId),
		);

		return [
			'status' => self::HTTP_CODE_OK,
			'data' => [
				'chatContext' => $chatContext,
				'responseBody' => $data['response'],
				'sessionData' => $sessionData,
			],
		];
	}

	protected function processCallbackRequest(): ?array
	{
		$requestJson = $this->getRequest()->getJsonList();
		$response = $requestJson->toArrayRaw() ?? $requestJson->toArray();

		if (!isset($response['contextId']))
		{
			return ['status' => null, 'data' => null];
		}

		$signedContextId = $response['contextId'];
		$unsignedContextId = $this->unsignContextId($signedContextId);
		if ($unsignedContextId === null)
		{
			return ['status' => null, 'data' => null];
		}

		return [
			'status' => self::HTTP_CODE_OK,
			'data' => [
				'response' => $this->unpackResponse($response, $unsignedContextId),
				'sessionData' => $this->getSessionData($unsignedContextId),
			],
		];
	}

	private function getRequest(): HttpRequest
	{
		return Application::getInstance()->getContext()->getRequest();
	}

	private function getSessionData(string $contextId): ?array
	{
		return $this->getSessionManager()->getSessionData($contextId);
	}

	private function unpackResponse(array $response, ?string $contextId = null): array
	{
		// support old format
		if (isset($response['command'], $response['commandData']))
		{
			$response['commands'] = [['command' => $response['command'], 'commandData' => $response['commandData']]];
		}

		$result = [
			'text' => $response['text'] ?? '',
			'keyboard' => $response['keyboard'] ?? null,
			'commands' => $response['commands'] ?? [],
			'system_event' => $response['system_event'] ?? false,
			'error' => $response['error'] ?? null,
			'copilot_data' => $response['copilot_data'] ?? null,
			'contextual_suggestions' => $response['suggestions'] ?? null,
			'langfuse_trace_id' => $response['langfuse_trace_id'] ?? null,
			'sources' => $this->unpackSources($response['sources'] ?? null),
			'outbound_files' => $response['outbound_files'] ?? [],
			'processing_mode' => $response['responseMode'] ?? null,
			// Absent on an ordinary answer: Marta leaves the field out unless the turn was stopped.
			'outcome' => $response['outcome'] ?? null,
			// The verdict of the semantic check, read by the feedback survey; absent until Marta
			// sends it, which the survey reads as "unjudged" rather than as a broken answer.
			'feedback_signal' => $response['feedback_signal'] ?? null,
		];
		if (array_key_exists('external_operation_may_continue', $response))
		{
			$result['external_operation_may_continue'] = $response['external_operation_may_continue'];
		}
		if (array_key_exists('scheduledTaskState', $response))
		{
			$state = $this->decodeScheduledTaskState();
			if ($state !== null)
			{
				$result[ScheduledTaskStateExtractor::SHAPE_PRESERVED_KEY] = true;
			}
			elseif ($response['scheduledTaskState'] !== null)
			{
				$this->getTracedLogger()->warning(
					'Scheduled task state taken from the associative callback body, object shape may be lost',
					['contextId' => $contextId],
				);
				$state = $response['scheduledTaskState'];
			}
			$result['scheduledTaskState'] = $state;
		}

		return $result;
	}

	/**
	 * The shared associative decoding turns {} and {"0": ...} into lists, while marta-ai expects
	 * its state back unchanged, so only this key is decoded from the raw body once more.
	 */
	private function decodeScheduledTaskState(): mixed
	{
		$input = $this->getRequest()::getInput();
		if (!is_string($input) || $input === '')
		{
			return null;
		}

		try
		{
			$body = json_decode($input, false, 512, JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return null;
		}

		return $body instanceof \stdClass && property_exists($body, 'scheduledTaskState')
			? $body->scheduledTaskState
			: null;
	}

	/**
	 * @return SourceData[]
	 */
	private function unpackSources(mixed $rawSources): array
	{
		if (!is_array($rawSources))
		{
			return [];
		}

		$sources = [];
		foreach ($rawSources as $rawSource)
		{
			if (is_array($rawSource))
			{
				$sources[] = SourceData::fromArray($rawSource);
			}
		}

		return $sources;
	}

	private function unsignContextId(string $signedContextId): ?string
	{
		try
		{
			return $this->getRequestSigner()->unsignSessionId($signedContextId);
		}
		catch (BadSignatureException $e)
		{
			$this->getTracedLogger()->error(sprintf(
				"Failed to unsign contextId: %s. Error: %s",
				$signedContextId,
				$e->getMessage(),
			));

			return null;
		}
	}

	protected function getAiService(): AiBot
	{
		return ServiceLocator::getInstance()->get(AiBot::class);
	}

	protected function getMessageSender(): MessageSender
	{
		return ServiceLocator::getInstance()->get(MessageSender::class);
	}

	protected function getSessionManager(): SessionManager
	{
		return ServiceLocator::getInstance()->get(SessionManager::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function getCallbackChatAnalytics(ChatContextDto $chatContext, int $agentMessageId = 0): ?array
	{
		try
		{
			return $this->getAnalyticsService()->resolveStoredRequestChatAnalytics(
				$chatContext->lastMessageId, $chatContext->chatId, $chatContext->userId,
				$chatContext->contextId, $agentMessageId,
				fn(): int => (int)$this->getSessionRepository()->getAgentMessageId((string)$chatContext->contextId),
			);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	protected function getAnalyticsService(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}

	protected function getChatRouterModeRepository(): ChatRouterModeRepository
	{
		return ServiceLocator::getInstance()->get(ChatRouterModeRepository::class);
	}

	private function getRequestSigner(): RequestSignerService
	{
		return ServiceLocator::getInstance()->get(RequestSignerService::class);
	}

	/** @internal protected only as a test seam (scheduled tests have no real IM message); not a stable override point. */
	protected function isOriginalMessageDeleted(int $messageId): bool
	{
		if ($messageId <= 0)
		{
			return false;
		}

		try
		{
			$message = new \Bitrix\Im\V2\Message($messageId);

			if (!$message->getId())
			{
				return true;
			}

			return $message->isCompletelyEmpty();
		}
		catch (\Exception $e)
		{
			return true;
		}
	}

	protected function getContextualStatusResponseService(): ContextualStatusResponseService
	{
		return ServiceLocator::getInstance()->get(ContextualStatusResponseService::class);
	}

	protected function getCallbackResultPostProcessor(): CallbackResultPostProcessor
	{
		return new CallbackResultPostProcessor($this->getMessageParamsRepository());
	}

	/**
	 * Splits the files of the answer once per callback and before it is published: what the answer
	 * carries inside itself has to be known while the payload is still being assembled. Scheduled AI
	 * tasks never reach this method, so they keep delivering the whole set by the tail message.
	 *
	 * A portal that shows neither block is not asked at all: there would be nothing to put the files
	 * in, and the split costs two queries to the disk.
	 */
	private function classifyOutboundFiles(
		CallbackDataDto $callbackData,
		bool $mustRecoverPublishedDelivery = false,
	): ?OutboundFileClassificationDto
	{
		$galleryAvailable = $this->isGalleryAvailable();
		$fileBlockAvailable = $this->isFileBlockAvailable();
		if (!$galleryAvailable && !$fileBlockAvailable)
		{
			return null;
		}

		try
		{
			return $this->getOutboundFileClassifier()->classify(
				$callbackData,
				$galleryAvailable,
				$fileBlockAvailable,
			);
		}
		catch (\Throwable $e)
		{
			if ($mustRecoverPublishedDelivery)
			{
				throw $e;
			}

			// The split stands on the critical path of publishing the answer, so its failure must cost
			// the files only: without it the whole set leaves with the tail message, as it did before
			// the blocks, and the answer itself reaches the chat all the same.
			$this->getTracedLogger()->error(sprintf(
				'classifyOutboundFiles: the split failed for chat %d, the whole set goes to the tail: %s: %s',
				$callbackData->chatContext->chatId,
				$e::class,
				$e->getMessage(),
			));

			return null;
		}
	}

	private function hasOutboundFiles(CallbackDataDto $callbackData): bool
	{
		$outboundFiles = $callbackData->responseBody['outbound_files'] ?? null;

		return is_array($outboundFiles) && $outboundFiles !== [];
	}

	/**
	 * What the file tail is left to deliver: everything the split sent to it, plus the files the
	 * answer meant to show in its file block and did not. The report is what the published answer
	 * really shows, so a file shown by the block is never sent a second time and a file the assembly
	 * refused is still delivered.
	 *
	 * @return int[]|null null - and never an empty array - whenever there is no answer to read the
	 *     report of: an empty array tells the tail step that the set is empty, while null tells it to
	 *     read the body of the answer, which is the only way the files of an answer that showed no
	 *     block of its own reach the chat at all.
	 */
	private function resolveTailFileIds(
		?OutboundFileClassificationDto $classification,
		?OutboundFileDeliveryReportDto $report,
	): ?array
	{
		if ($classification === null || $report === null)
		{
			return null;
		}

		return [
			...$classification->tailFileIds,
			...array_values(array_diff($classification->fileBlockFileIds, $report->deliveredInBlockFileIds)),
		];
	}

	protected function getOutboundFileClassifier(): OutboundFileClassifier
	{
		return new OutboundFileClassifier();
	}

	/** @internal protected only as a test seam (the static availability cache cannot be reset); not a stable override point. */
	protected function isGalleryAvailable(): bool
	{
		return GalleryBlockAvailability::isAvailable();
	}

	/** @internal protected only as a test seam (the static availability cache cannot be reset); not a stable override point. */
	protected function isFileBlockAvailable(): bool
	{
		return FileBlockAvailability::isAvailable();
	}

	/** @internal protected only as a test seam (the static availability cache cannot be reset); not a stable override point. */
	protected function isFormBlockAvailable(): bool
	{
		return FormBlockAvailability::isAvailable();
	}

	/**
	 * Decides whether this answer may ask the user about the work of the agent and writes down the
	 * form it will carry. The decision is taken before the answer is assembled, because both
	 * publication paths get the very same block and only one of them ends up publishing it.
	 *
	 * The survey stands aside from the answer: anything that goes wrong here costs the question and
	 * nothing else, so the user still gets what they asked for.
	 *
	 * @internal protected only as a test seam (the eligibility of a real user cannot be arranged in a
	 *     unit test); not a stable override point.
	 */
	protected function deliverSurveyForm(CallbackDataDto $callbackData): ?SurveyForm
	{
		try
		{
			$context = $this->buildEligibilityContext($callbackData);
			if ($context === null)
			{
				return null;
			}

			return $this->getSurveyDeliveryService()->deliver(
				$this->getSurveyEligibilityService()->decide($context),
				$callbackData->chatContext->chatId,
				$context->runId,
				$this->resolveSurveyTraceId($callbackData->responseBody),
			);
		}
		catch (\Throwable $e)
		{
			$this->getTracedLogger()->error(sprintf(
				'deliverSurveyForm: the survey is skipped for chat %d: %s: %s',
				$callbackData->chatContext->chatId,
				$e::class,
				$e->getMessage(),
			));

			return null;
		}
	}

	/**
	 * Settles the record of the form against what was really published.
	 *
	 * The form is bound to the message only when that message carries it: a question the assembly
	 * gave up on, an answer that left as plain text and an answer that was never published at all
	 * are all the same thing for the user - nobody was asked anything. Such a record is closed, or
	 * it would stay the open form of this user and keep every later run from offering a new one.
	 *
	 * Like everything else about the survey, this costs the question and never the answer: the turn
	 * is already published by the time we get here.
	 */
	private function settleSurveyForm(
		CallbackDataDto $callbackData,
		?SurveyForm $form,
		int $messageId,
		?bool $surveyBlockPublished,
	): void
	{
		if ($form === null)
		{
			return;
		}

		try
		{
			if ($messageId > 0 && $surveyBlockPublished === true)
			{
				$this->getSurveyDeliveryService()->attachMessage($form, $messageId);

				return;
			}

			$this->getSurveyDeliveryService()->close($form);
		}
		catch (\Throwable $e)
		{
			$this->getTracedLogger()->error(sprintf(
				'settleSurveyForm: the form %s of chat %d is left as it is: %s: %s',
				$form->formId,
				$callbackData->chatContext->chatId,
				$e::class,
				$e->getMessage(),
			));
		}
	}

	/**
	 * The trace of the generation the form is handed out with, read from the same field and checked
	 * by the same rule as the trace the answer message carries. Anything else is no trace at all:
	 * the form is still delivered, it simply has nothing to be matched by.
	 *
	 * @param array<string, mixed> $responseBody
	 */
	private function resolveSurveyTraceId(array $responseBody): ?string
	{
		$traceId = $responseBody['langfuse_trace_id'] ?? null;

		return LangfuseTraceId::isValid($traceId) ? (string)$traceId : null;
	}

	/**
	 * Everything the decision needs about the finished run. The run is named by the `contextId` of
	 * the session: the verdict of Marta carries the same identifier, and a verdict about another run
	 * tells nothing about this one.
	 */
	private function buildEligibilityContext(CallbackDataDto $callbackData): ?EligibilityContextDto
	{
		$userId = $callbackData->chatContext->userId;
		$runId = trim((string)$callbackData->chatContext->contextId);
		if ($userId <= 0 || $runId === '')
		{
			return null;
		}

		// Every finished run of every portal comes through here, and a survey nobody is running must
		// cost nothing: the zone of the portal, the language of the answer and the modules behind the
		// type of the user are asked only once there is a version to ask about. Nothing is lost by
		// leaving early - a suppression without a version is reported to nobody anyway.
		if ($this->getSurveyVersionProvider()->getActive() === null)
		{
			return null;
		}

		$signal = MartaCompletionSignalSource::forResponse($callbackData->responseBody, $runId)
			->resolve($callbackData->responseBody)
		;

		return new EligibilityContextDto(
			userId: $userId,
			runId: $runId,
			signal: $signal,
			region: PortalDetails::getPortalZone(),
			languageCode: $this->resolveAnswerLanguage($userId),
			userType: $this->resolveSurveyUserType($userId),
			isAgentMode: ($callbackData->responseBody['processing_mode'] ?? null) === self::PROCESSING_MODE_AGENT,
			isRegularUserMessage: $this->isRegularUserMessage($callbackData),
			// Whether the user kept the conversation going is known only after the answer is posted,
			// so at this moment nothing has continued yet.
			userContinued: false,
			isFormBlockSupported: $this->isFormBlockAvailable(),
		);
	}

	/**
	 * The survey asks employees only. A portal without the intranet module divides nobody, so there
	 * everybody is an employee.
	 */
	private function resolveSurveyUserType(int $userId): string
	{
		if (
			Loader::includeModule('extranet')
			&& \Bitrix\Extranet\Service\ServiceContainer::getInstance()->getCollaberService()->isCollaberById($userId)
		)
		{
			return EligibilityContextDto::USER_TYPE_COLLABER;
		}

		if (!Loader::includeModule('intranet'))
		{
			return EligibilityContextDto::USER_TYPE_EMPLOYEE;
		}

		return \Bitrix\Intranet\Util::isIntranetUser($userId)
			? EligibilityContextDto::USER_TYPE_EMPLOYEE
			: EligibilityContextDto::USER_TYPE_EXTRANET;
	}

	/**
	 * An answer to a question the user asked themselves. Scheduled tasks and the questions CoPilot
	 * rewrites for the agent leave the survey silent: nobody asked them, so there is nothing to ask
	 * the user about.
	 */
	private function isRegularUserMessage(CallbackDataDto $callbackData): bool
	{
		$originType = $callbackData->sessionData['originType'] ?? null;

		return $originType !== SessionOriginDto::TYPE_SCHEDULED_TASK
			&& !isset($callbackData->responseBody['copilot_data']);
	}

	/**
	 * The first revision of the form, in the language of the answer. A block the builder cannot make
	 * costs the question only: the record of the form stays, and the answer goes out without it.
	 */
	private function buildSurveyBlock(?SurveyForm $form, CallbackDataDto $callbackData): ?BlockItem
	{
		if ($form === null)
		{
			return null;
		}

		try
		{
			return $this->getSurveyFormBuilder()->buildRateStep(
				$form,
				$this->resolveAnswerLanguage($callbackData->chatContext->userId),
			);
		}
		catch (\Throwable $e)
		{
			$this->getTracedLogger()->error(sprintf(
				'buildSurveyBlock: the form of the survey is not built for chat %d: %s: %s',
				$callbackData->chatContext->chatId,
				$e::class,
				$e->getMessage(),
			));

			return null;
		}
	}

	/**
	 * The language of this answer. One callback is one answer of one user, so the language is asked
	 * once: both the decision and the block of the form need it.
	 */
	private function resolveAnswerLanguage(int $userId): string
	{
		return $this->answerLanguageCode ??= (string)(new LanguageDirectiveBuilder())->resolveLanguageCode($userId);
	}

	protected function getSurveyEligibilityService(): EligibilityService
	{
		return new EligibilityService();
	}

	protected function getSurveyDeliveryService(): SurveyDeliveryService
	{
		return $this->surveyDeliveryService ??= new SurveyDeliveryService();
	}

	protected function getSurveyVersionProvider(): SurveyVersionProvider
	{
		return $this->surveyVersionProvider ??= new SurveyVersionProvider();
	}

	protected function getSurveyFormBuilder(): SurveyFormBuilder
	{
		return new SurveyFormBuilder();
	}

	protected function processScheduledCallback(
		CallbackDataDto $callbackData,
		bool $isSuccessful,
	): ?int
	{
		if (
			($callbackData->sessionData['originType'] ?? null)
			!== SessionOriginDto::TYPE_SCHEDULED_TASK
		)
		{
			return null;
		}

		$processed = $isSuccessful
			? $this->getScheduledTaskCallbackService()->processSuccess($callbackData)
			: $this->getScheduledTaskCallbackService()->processError($callbackData);

		return $processed ? self::HTTP_CODE_OK : self::HTTP_CODE_SERVICE_UNAVAILABLE;
	}

	protected function getScheduledTaskCallbackService(): ScheduledTaskCallbackService
	{
		return ServiceLocator::getInstance()->get(ScheduledTaskCallbackService::class);
	}

	protected function getSuggestionKeyboardBuilder(): SuggestionKeyboardBuilder
	{
		return ServiceLocator::getInstance()->get(SuggestionKeyboardBuilder::class);
	}

	private function getErrorBubbleDispatcher(): ErrorBubbleDispatcher
	{
		return ServiceLocator::getInstance()->get(ErrorBubbleDispatcher::class);
	}

	private function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}

	private function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	/** A successful callback proves an uncertain queue submission was accepted. */
	protected function confirmGroupRegenerationCallback(CallbackDataDto $callback): bool
	{
		$contextId = $callback->chatContext->contextId;
		$triggerId = (int)($callback->sessionData['messageId'] ?? 0);
		if ($contextId === null || $contextId === '' || $triggerId <= 0)
		{
			return true;
		}
		$quota = new GroupRegenerationQuota($this->getMessageParamsRepository());
		if (!$quota->hasContext($triggerId, $contextId, $this->getAnswerVersionService()->isEnabled()))
		{
			return true;
		}
		if ($quota->confirmForContext($triggerId, $contextId) === 1)
		{
			try
			{
				(new GroupRegenerationAnalytics($quota, $this->getAnalyticsService()))
					->sendForConfirmedContext($triggerId, $contextId, ImBot::getMessageById($triggerId))
				;
			}
			catch (\Throwable)
			{
				// A telemetry failure must not make the callback retry an accepted turn.
			}

			$cleanup = new GroupRegenerationCleanup(
				$quota,
				$this->getMessageParamsRepository(),
				$this->messageVoteRepository,
				$this->getTracedLogger(),
			);

			return $cleanup->cleanupForContext($callback->chatContext->chatId, $triggerId, $contextId);
		}
		$this->getTracedLogger()->error('Unable to confirm group regeneration callback', [
			'triggerMessageId' => $triggerId,
			'contextId' => $contextId,
		]);

		return false;
	}

	private function getReasoningPlanLifecycle(): ReasoningPlanLifecycle
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanLifecycle::class);
	}

	private function resolvePendingPlaceholder(ChatContextDto $chatContext): ?Message
	{
		$pendingMessageId = $this->getSessionRepository()->getAgentMessageId((string)$chatContext->contextId);
		if ($pendingMessageId === null)
		{
			return null;
		}

		return Chat::getInstance($chatContext->chatId)->getMessage($pendingMessageId);
	}

	private function sendAiAssistantError(
		ChatContextDto $chatContext,
		string $text,
		string $errorCode,
		bool $showRepeatButton = true,
	): PendingPlaceholderOutcome
	{
		$chatAnalytics = $this->getCallbackChatAnalytics($chatContext);
		$errorMessage = new ErrorMessage(
			$text,
			$errorCode,
			$chatContext->lastMessageId,
			$showRepeatButton,
			User::getUserLanguage(),
		);

		if ($chatContext->shouldReplyToParent)
		{
			$errorMessage->setReplyId($chatContext->lastMessageId);
		}

		// Read before the dispatch: when it deletes the placeholder, the plan goes away with it.
		// Guarded, so a closed feature costs no chat and no message load.
		$placeholder = $this->getReasoningPlanLifecycle()->isEnabled()
			? $this->resolvePendingPlaceholder($chatContext)
			: null;
		$plan = $this->getReasoningPlanLifecycle()->readPlan($placeholder);

		$outcome = $this->getErrorBubbleDispatcher()->dispatch(
			$chatContext->chatId,
			$chatContext->contextId,
			$errorMessage,
			$chatContext->botId ?: null,
			strictTerminalOwnership: true,
		);
		if (
			$outcome === PendingPlaceholderOutcome::Retry
			|| $outcome === PendingPlaceholderOutcome::Finalized
		)
		{
			return $outcome;
		}
		if ($this->isStoppedOutcome($chatContext->contextId))
		{
			return $outcome;
		}

		$this->getReasoningPlanLifecycle()->finishOnTerminalPath(
			$placeholder,
			$plan,
			$chatContext->contextId,
			ReasoningPlanLifecycle::TERMINAL_PATH_ERROR,
			placeholderSurvived: $outcome === PendingPlaceholderOutcome::Untouched,
		);

		$this->getAnalyticsService()->sendReceivedResultErrorEvent($errorCode, $chatAnalytics);

		return $outcome;
	}
}
