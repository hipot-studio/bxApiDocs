<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;

use Bitrix\Ai\Services\MarkdownToBBCodeTranslationService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\AnswerPayloadDto;
use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileClassificationDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileDeliveryReportDto;
use Bitrix\AiAssistant\Core\Enum;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Im\Payload\AnswerPayloadAssembler;
use Bitrix\AiAssistant\Core\Im\ServiceBlockAvailability;
use Bitrix\AiAssistant\Core\Regeneration\Service\RegenerationService;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Service\Bot\SourceMarkerConverter;
use Bitrix\AiAssistant\Core\Service\Bot\SuggestionKeyboardBuilder;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\Helper\ThinkingDurationFormatter;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\LangfuseTraceId;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanPosition;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\Model\MessageParamTable;
use Bitrix\Im\V2\Integration\AI\RoleManager;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\BlocksBuilder\BuilderResult;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Builder as BlocksBuilder;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Entity\Color;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\Fold;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\List\UnorderedListElements;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

final class ContextualStatusResponseService
{
	private readonly RoleManager $roleManager;
	private readonly Feature $feature;

	public function __construct(?RoleManager $roleManager = null, ?Feature $feature = null)
	{
		$this->roleManager = $roleManager ?? new RoleManager();
		$this->feature = $feature ?? Feature::getInstance();
	}

	/**
	 * Ends the coordination row of a turn together with the pending bubble that hangs on it.
	 *
	 * Two things have to go, and only together. The row, because chat load reads a running
	 * generation from it and would put the stop button back up over a finished turn. The bubble,
	 * because the expiry cleanup reaches it through that same row - drop the row alone and the
	 * "thinking" bubble stays in the chat for good, with nothing left to find it.
	 *
	 * @return bool|null true when cleanup won, false when another terminal path owns the turn,
	 *                   null when the pending lock could not be acquired and the callback must retry
	 */
	public function dropSessionAndPendingBubble(
		int $chatId,
		?int $pendingMessageId,
		?string $contextId,
		?string $expectedTerminalOutcome = null,
	): ?bool
	{
		// Without a contextId there is no session to read, so the passed id is the only pending handle;
		// on the contextId path below it is superseded by the authoritative fresh getAgentMessageId read.
		if (empty($contextId))
		{
			if ($pendingMessageId !== null)
			{
				$this->deletePendingMessage($pendingMessageId);
			}

			return true;
		}

		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		$conn = Application::getConnection();
		if (!$conn->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return null;
		}

		try
		{
			if (
				$expectedTerminalOutcome !== null
				&& !$this->getSessionRepository()->existsByContextId($contextId)
			)
			{
				return false;
			}

			$terminalOutcome = $this->getSessionRepository()->getTerminalOutcome($contextId);
			if ($terminalOutcome !== null && $terminalOutcome !== $expectedTerminalOutcome)
			{
				return false;
			}

			if (!$this->dropPendingBubbleAndSession($chatId, $contextId))
			{
				return null;
			}

			return true;
		}
		finally
		{
			$conn->unlock($lockKey);
		}
	}

	public function dropSessionAndPendingBubbleUnderLock(int $chatId, string $contextId): void
	{
		if (!$this->dropPendingBubbleAndSession($chatId, $contextId))
		{
			throw new \RuntimeException(sprintf('Unable to delete Marta session %s', $contextId));
		}
	}

	public function dropSessionPreservingOutputs(int $chatId, string $contextId, array $outputMessageIds): ?bool
	{
		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		$connection = Application::getConnection();
		if ($lockKey === null || !$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return null;
		}
		try
		{
			$pendingId = $this->getSessionRepository()->getAgentMessageId($contextId);
			$params = $pendingId === null ? [] : $this->getMessageParamsRepository()->getMessageParams($pendingId);
			$ref = $params[MessageParamsRepository::ANSWER_VERSION_REF] ?? null;
			if ($pendingId !== null && !in_array($pendingId, $outputMessageIds, true)
				&& (!is_array($ref) || ($ref['contextId'] ?? null) !== $contextId
					|| ($params['messageType'] ?? null) === Enum\MessageType::PendingResponse->value))
			{
				if (!$this->deletePendingMessage($pendingId))
				{
					$this->dropPlanOfSurvivingPlaceholder($chatId, $pendingId, $contextId);
				}
			}

			return $this->getSessionRepository()->deleteSession($contextId);
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	public function hasVisiblePendingResult(?int $messageId): bool
	{
		if ($messageId === null || $messageId <= 0)
		{
			return false;
		}
		$params = $this->getMessageParamsRepository()->getMessageParams($messageId);

		if (($params['messageType'] ?? null) === Enum\MessageType::Default->value)
		{
			return true;
		}
		if (empty($params[SendContextualStatus::THINKING_HISTORY_KEY])
			|| !is_array($params[SendContextualStatus::THINKING_HISTORY_KEY]))
		{
			return false;
		}

		// A prebuilt reasoning plan is not model output. report_step removes this marker first.
		return MessageParamTable::getCount([
			'=MESSAGE_ID' => $messageId, '=PARAM_NAME' => ReasoningPlanLifecycle::PLAN_PARAM,
		]) === 0;
	}

	private function dropPendingBubbleAndSession(int $chatId, string $contextId): bool
	{
		// Any pending bubble still on the session at successful cleanup is stale (the real
		// answer was already posted) — including one from an early placeholder that landed
		// after replacePlaceholderWithFreshAnswer read null. Delete it before dropping the session.
		$freshPendingId = $this->getSessionRepository()->getAgentMessageId($contextId);
		if ($freshPendingId !== null && !$this->deletePendingMessage($freshPendingId))
		{
			// The bubble outlived the deletion and the session row goes away right below, so
			// this is the last point where it can be told to stop playing the plan.
			$this->dropPlanOfSurvivingPlaceholder($chatId, $freshPendingId, $contextId);
		}

		return $this->getSessionRepository()->deleteSession($contextId);
	}

	/**
	 * @param BlockItem|null $surveyBlock the form of the feedback survey, decided on before the
	 *        assembly: this path only carries it into the payload.
	 * @param OutboundFileDeliveryReportDto|null $outboundFileReport out: what the merged answer did
	 *        with the outbound files. Filled only for an answer that really stayed in the chat.
	 * @param bool|null $surveyBlockPublished out: whether the answer that stayed in the chat carries
	 *        the form. Null means no answer was published by this path at all.
	 */
	public function replacePlaceholderWithFreshAnswer(
		?int $pendingMessageId,
		int $chatId,
		string $text,
		?string $contextId,
		array $responseBody,
		ChatContextDto $chatContext,
		bool $preserveSession = false,
		?OutboundFileClassificationDto $classification = null,
		bool $allowWithoutPlaceholder = false,
		bool $isConversationTurn = true,
		?BlockItem $surveyBlock = null,
		?OutboundFileDeliveryReportDto &$outboundFileReport = null,
		?bool &$surveyBlockPublished = null,
		bool $onlyIfExpired = false,
		bool $statusOnly = false,
		bool $versionedResult = false,
	): ?int
	{
		// Before any of the returns below: a caller reusing the variables would otherwise read the
		// report of the previous answer as the report of this one.
		$outboundFileReport = null;
		$surveyBlockPublished = null;

		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return null;
		}

		$conn = Application::getConnection();
		if (!$conn->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return null;
		}

		try
		{
			if ($onlyIfExpired && !$this->getSessionRepository()->isExpiredByContextId((string)$contextId))
			{
				return null;
			}
			if ($versionedResult)
			{
				$existingId = $this->getMessageParamsRepository()->findDefaultMessageIdByContextId(
					$chatId, (string)$contextId, $chatContext->lastMessageId,
				);
				if ($existingId !== null)
				{
					$blocks = Chat::getInstance($chatId)->getMessage($existingId)?->getBlocksBuilder();
					$outboundFileReport = new OutboundFileDeliveryReportDto(
						deliveredInBlockFileIds: $blocks?->getBlockById(AnswerPayloadAssembler::FILE_BLOCK_ID)?->getFiles() ?? [],
						deliveredInGalleryFileIds: $blocks?->getBlockById(AnswerPayloadAssembler::GALLERY_BLOCK_ID)?->getFiles() ?? [],
					);

					return $existingId;
				}
			}
			$terminalOutcome = $this->getSessionRepository()->getTerminalOutcome((string)$contextId);
			if ($terminalOutcome !== null
				&& !($onlyIfExpired && $terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWERING))
			{
				return null;
			}
			if ($onlyIfExpired && $terminalOutcome === null
				&& !$this->getSessionRepository()->markAnswering((string)$contextId))
			{
				return null;
			}

			// Re-read under lock: a substep may have swapped pendingId since the caller fetched it.
			$pendingMessageId = $this->getSessionRepository()->getAgentMessageId($contextId) ?: null;
			if (
				$pendingMessageId === null
				&& (
					!$allowWithoutPlaceholder
					|| !$this->getSessionRepository()->getPlaceholderGuardState($contextId)['exists']
					|| $chatContext->botId <= 0
				)
			)
			{
				return null;
			}

			$chat = Chat::getInstance($chatId);
			$imMessage = $pendingMessageId !== null ? $chat->getMessage($pendingMessageId) : null;
			if ($pendingMessageId !== null && $imMessage === null)
			{
				return null;
			}

			// One clock reading for both: the folded phrases and the duration they fold under must agree.
			$finishedAt = time();
			$messageParamsRepo = $this->getMessageParamsRepository();
			$existingParams = $pendingMessageId !== null ? $messageParamsRepo->getMessageParams($pendingMessageId) : [];
			$startedAt = (int)($existingParams[SendContextualStatus::THINKING_STARTED_AT_KEY] ?? 0);
			$elapsedSeconds = $startedAt > 0 ? max(1, $finishedAt - $startedAt) : 1;
			$thinkingDuration = $imMessage !== null ? ThinkingDurationFormatter::format($elapsedSeconds) : null;

			// Read while the placeholder is still alive: the answer below deletes it, and the plan
			// it carried is what the posted fold and the terminal record are both built from.
			$planPosition = $this->getReasoningPlanPosition();
			$droppedPlan = $imMessage !== null ? $planPosition->readFromMessage($imMessage) : [];
			$droppedPlanPosition = $droppedPlan === [] ? 0 : $planPosition->position($droppedPlan, $finishedAt);
			$history = $imMessage !== null
				? $this->resolveThinkingFoldTexts($droppedPlan, $droppedPlanPosition, $existingParams)
				: [];
			$authorId = $imMessage?->getAuthorId() ?? $chatContext->botId;

			$isError = !empty($responseBody['error']);
			$sourceData = $responseBody['sources'] ?? [];

			// Resolved for both branches: the native one normalizes inline math here, so module ai
			// is needed whichever way the flag is set. The gate owns the order of the markers.
			$finalText = MessageSender::applyMarkdownGate(
				ServiceLocator::getInstance()->get(MarkdownToBBCodeTranslationService::class),
				$text,
				new SourceMarkerConverter(),
				$sourceData,
			);

			$payload = new AnswerPayloadDto(
				text: $finalText,
				sources: $sourceData,
				galleryFileIds: $classification?->galleryFileIds ?? [],
				undeliveredImageCount: $classification?->undeliveredImageCount ?? 0,
				thinkingSteps: $isError && !$versionedResult ? [] : $history,
				thinkingDuration: $isError ? null : $thinkingDuration,
				// Always build an answer block; a turn without a placeholder has no thinking fold.
				forceBlock: true,
				fileBlockFileIds: $classification?->fileBlockFileIds ?? [],
				fallbackReasons: $classification?->fallbackReasons ?? [],
				surveyBlock: $surveyBlock,
			);

			try
			{
				$builderResult = $this->getAnswerPayloadAssembler()->build(
					$payload,
					$chat,
					$assembledReport,
					$assembledSurveyBlockPublished,
				);
			}
			catch (\Throwable $e)
			{
				// The same isolation the fresh message path has: an assembly that throws must cost the
				// payload alone. Let out of here it would cost the whole turn - the answer would never be
				// published, the thinking bubble would hang until the timeout, and the tail step that
				// delivers the files would not be reached at all.
				$assembledReport = null;
				$assembledSurveyBlockPublished = null;
				$builderResult = null;
				$this->getTracedLogger()->warning(
					'BlocksBuilder create threw exception for the merged answer payload',
					[
						'chatId' => $chatId,
						'sources_count' => count($payload->sources),
						'gallery_files_count' => count($payload->galleryFileIds),
						'file_block_files_count' => count($payload->fileBlockFileIds),
						'exception' => $e::class,
						'message' => $e->getMessage(),
						'trace' => $e->getTraceAsString(),
					],
				);
			}

			if ($builderResult === null || !$builderResult->isSuccess())
			{
				return null;
			}

			$blocksBuilder = $builderResult->getBlocksBuilder();
			$payloadText = $blocksBuilder->getPayloadText();

			$freshMessage = (new Message())
				->setMessage($payloadText)
				->setBlocksBuilder($blocksBuilder)
				->setAuthorId($authorId)
				->setChat($chat)
			;

			$freshMessage->addParam(
				Params::COMPONENT_ID,
				$isError ? 'ErrorMessage' : SendContextualStatus::resolveComponentId($authorId),
			);
			$freshMessage->addParam(ImBot::PARAM_TERMINAL_CONTEXT_ID, $contextId);
			if (SendContextualStatus::isCopilotSender($authorId))
			{
				$copilotRole = $this->resolveCopilotRole($imMessage, $chatId);
				if ($copilotRole !== null)
				{
					$freshMessage->addParam(Params::COPILOT_ROLE, $copilotRole);
				}
			}

			if ($chatContext->shouldReplyToParent)
			{
				$freshMessage->addParam(Params::REPLY_ID, $chatContext->lastMessageId);
			}

			$triggerMessageId = $chatContext->lastMessageId;
			if ($triggerMessageId > 0)
			{
				$freshMessage->addParam(Params::COPILOT_TRIGGER_MESSAGE_ID, $triggerMessageId);
			}

			// Read before the answer is sent, not after: the flag below is part of the first push.
			$mode = match ($responseBody['processing_mode'] ?? null)
			{
				'single_turn' => 'simple',
				'orchestrated' => 'agent',
				default => null,
			};
			// The chat of a scheduled task is a personal assistant chat of exactly two members, so the
			// scenario check alone would let its answer through. Such an answer is no turn of a
			// conversation: the question above it was published by the run itself, and repeating it
			// would restart the task as an ordinary request in the chat.
			$repeatableAnswerAuthorId = null;
			if ($isConversationTurn && RegenerationService::isRegenerateSignalWritable($chat))
			{
				$isCopilotAuthor = SendContextualStatus::isCopilotSender($authorId);
				if (ChatScenarioHelper::isGroupCopilot($chat))
				{
					$publicationInfo = RegenerationService::getPublishedGroupAnswerInfo(
						$chat,
						$isCopilotAuthor,
						$payloadText,
						$mode,
						$triggerMessageId,
						$chatContext->userId,
					);
					$canRegenerate = $publicationInfo['canRegenerate'];
					$repeatableAnswerAuthorId = $publicationInfo['triggerAuthorId'];
					if ($repeatableAnswerAuthorId !== null && RegenerationService::isTriggerAuthorWritable())
					{
						$freshMessage->addParam(Params::COPILOT_TRIGGER_AUTHOR_ID, $repeatableAnswerAuthorId);
					}
				}
				else
				{
					$canRegenerate = RegenerationService::canRegenerate(
						$isCopilotAuthor,
						$payloadText,
						$mode,
						$triggerMessageId,
					);
				}
				$freshMessage->addParam(
					Params::COPILOT_CAN_REGENERATE,
					$canRegenerate,
				);
			}

			$keyboard = $this->getSuggestionKeyboardBuilder()
				->buildKeyboard($responseBody, $chatContext, $authorId)
			;
			if ($keyboard !== null)
			{
				$freshMessage->setKeyboard($keyboard);
			}

			// Post first, drop the pending bubble last: the bubble is the only handle on the
			// answer, so a failed post must leave it in place for a later retry. A short
			// coexistence of both messages is acceptable.
			$sendResult = $chat->sendMessage($freshMessage);
			$newMessageId = $sendResult->getMessageId();
			if (!$newMessageId)
			{
				return null;
			}

			$finalParams = [
				'messageType' => $isError && (!$versionedResult || $statusOnly)
					? Enum\MessageType::ErrorMessage->value : Enum\MessageType::Default->value,
				'isSystem' => false,
				SendContextualStatus::CONTEXT_ID_KEY => $contextId,
			];
			if ($triggerMessageId > 0)
			{
				$finalParams[Params::COPILOT_TRIGGER_MESSAGE_ID] = $triggerMessageId;
			}
			if ($mode !== null)
			{
				$finalParams['aiResponseMode'] = $mode;
			}

			$traceId = $responseBody['langfuse_trace_id'] ?? null;
			if (
				Feature::getInstance()->isMessageVoteFeedbackEnabled()
				&& LangfuseTraceId::isValid($traceId)
			)
			{
				$finalParams[LangfuseTraceId::PARAM_NAME] = $traceId;
			}

			try
			{
				if (!$messageParamsRepo->setMessageParams($newMessageId, $chatId, $finalParams))
				{
					if ($preserveSession)
					{
						$this->deletePendingMessage($newMessageId);

						return null;
					}
					$this->getTracedLogger()->warning('Unable to persist final answer metadata {messageId}', [
						'messageId' => $newMessageId,
						'chatId' => $chatId,
					]);
				}
				if ($isConversationTurn && $this->feature->isAnswerVersionsEnabled())
				{
					$messageParamsRepo->setAnswerVersionDeliveryReady($newMessageId, $chatId, false);
				}
			}
			catch (\Throwable)
			{
				$this->deletePendingMessage($newMessageId);

				return null;
			}

			if ($repeatableAnswerAuthorId !== null)
			{
				RegenerationService::revokeOlderGroupAnswersOfAuthor(
					$chatId,
					$repeatableAnswerAuthorId,
					$newMessageId,
				);
			}

			if ($preserveSession)
			{
				try
				{
					$sessionPointerStored = $this->getSessionRepository()->setAgentMessageId(
						$contextId,
						$newMessageId,
					);
				}
				catch (\Throwable)
				{
					$sessionPointerStored = false;
				}

				if ($sessionPointerStored && !$versionedResult)
				{
					$sessionPointerStored = $this->getSessionRepository()->markAnswer($contextId);
				}

				if (!$sessionPointerStored)
				{
					$this->deletePendingMessage($newMessageId);

					return null;
				}
			}
			else
			{
				$this->getSessionRepository()->deleteSession($contextId);
			}

			if ($imMessage !== null)
			{
				$placeholderRemoved = $this->deletePendingMessage($pendingMessageId);
				$this->finishSuccessfulPlan(
					$imMessage,
					$droppedPlan,
					$droppedPlanPosition,
					$contextId,
					$placeholderRemoved,
				);
			}

			ImBot::generateDialogTitleIfNeeded($chat, $newMessageId, $finalText, Enum\MessageType::Default);

			// Last of all, after the branches above that take the posted answer back: a report handed
			// over earlier would call files delivered by a message that is no longer in the chat, and
			// the tail step would never send them. The form of the survey is counted the same way.
			$outboundFileReport = $assembledReport;
			$surveyBlockPublished = $assembledSurveyBlockPublished;

			return $newMessageId;
		}
		finally
		{
			$conn->unlock($lockKey);
		}
	}

	private function resolveCopilotRole(?Message $placeholder, int $chatId): ?string
	{
		try
		{
			$placeholderParams = $placeholder?->getParams();
			$role
				= $placeholderParams?->isSet(Params::COPILOT_ROLE)
					? $placeholderParams->get(Params::COPILOT_ROLE)->getValue()
					: $this->roleManager->getMainRole($chatId);

			return is_string($role) && $role !== '' ? $role : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * A placeholder carrying a plan folds the phrases it passed and any agent substeps accumulated
	 * after the route switched. Everything else folds only the agent history. An empty result means
	 * no fold block at all.
	 *
	 * @internal protected only as a test seam (unit tests invoke the fold source directly); not part of the service surface.
	 * @return string[]
	 */
	protected function resolveThinkingFoldTexts(array $plan, int $planPosition, array $messageParams): array
	{
		$history = is_array($messageParams[SendContextualStatus::THINKING_HISTORY_KEY] ?? null)
			? array_values($messageParams[SendContextualStatus::THINKING_HISTORY_KEY])
			: [];
		if ($plan !== [])
		{
			$planHistoryItems = $messageParams[SendContextualStatus::THINKING_PLAN_HISTORY_ITEMS_KEY] ?? null;
			$planHistoryItems = is_int($planHistoryItems)
				? $planHistoryItems
				: ($history === [] ? 0 : 1);

			return $this->getReasoningPlanPosition()->foldTexts(
				$plan,
				$planPosition,
				$history,
				$planHistoryItems,
			);
		}

		$startedAt = (int)($messageParams[SendContextualStatus::THINKING_STARTED_AT_KEY] ?? 0);
		if ($history !== [] || $startedAt <= 0)
		{
			return $history;
		}

		// An early placeholder that answered without any report_step leaves the history empty.
		// Seed one generic step so the duration renders as the standard dimmed, collapsible
		// thinking fold (identical to the report_step path), not a bare text line.
		$genericStep = SendContextualStatus::getGenericThinkingStep();

		return $genericStep !== '' ? [$genericStep] : [];
	}

	/**
	 * Closes the plan of a posted answer. A placeholder the deletion could not remove outlives the
	 * session row dropped right after, so there the plan has to leave its params instead — otherwise
	 * the show runs on a bubble nobody revisits.
	 *
	 * @internal protected only as a test seam (unit tests drive both outcomes); not part of the service surface.
	 */
	protected function finishSuccessfulPlan(
		Message $placeholder,
		array $plan,
		int $planPosition,
		?string $contextId,
		bool $placeholderRemoved,
	): void
	{
		if ($placeholderRemoved)
		{
			$this->logSuccessfulPlanDrop($plan, $planPosition, $contextId);

			return;
		}

		$this->getReasoningPlanLifecycle()->dropPlanParam(
			$placeholder,
			$contextId,
			ReasoningPlanLifecycle::TERMINAL_PATH_SUCCESS,
			$planPosition,
		);
	}

	private function logSuccessfulPlanDrop(array $plan, int $position, ?string $contextId): void
	{
		if ($plan === [])
		{
			return;
		}

		$this->getReasoningPlanLifecycle()->logDropped(
			$contextId,
			ReasoningPlanLifecycle::TERMINAL_PATH_SUCCESS,
			$position,
			$this->getReasoningPlanPosition()->countSteps($plan),
		);
	}

	/** A closed feature created the placeholder without a plan, so the message is not read at all. */
	private function dropPlanOfSurvivingPlaceholder(int $chatId, int $pendingMessageId, ?string $contextId): void
	{
		if (!$this->getReasoningPlanLifecycle()->isEnabled())
		{
			return;
		}

		$this->getReasoningPlanLifecycle()->dropPlanOfSurvivingPlaceholder(
			$chatId,
			$pendingMessageId,
			$contextId,
			ReasoningPlanLifecycle::TERMINAL_PATH_SUCCESS,
		);
	}

	/**
	 * Finalizes the pending "thinking" bubble of a confirmed stop: replaces it with a fresh message
	 * holding only the collapsed fold of the steps the agent got through, and no answer text, sources
	 * or suggestion keyboard - the turn was stopped, so there is no answer to show. Dropping the
	 * thinking block is also what lets the client leave the generation-active state.
	 *
	 * The session row and the stop intent are deliberately left alone: their lifecycle belongs to the
	 * caller, which owns the terminal race.
	 *
	 * NEVER locks: the only caller already holds the pending lock, so re-locking would self-deadlock.
	 *
	 * @return int|false id of the finalized message, zero when the pending bubble was removed without
	 *        replacement, or false when presentation failed and the session must be retained for retry.
	 */
	public function finalizePlaceholderAsStoppedUnderLock(
		int $chatId, ?string $contextId, bool $preserveResult = false,
	): int|false
	{
		if ($contextId === null || $contextId === '')
		{
			return false;
		}

		// Re-read under lock: a substep may have swapped pendingId since the caller fetched it.
		$pendingMessageId = $this->getSessionRepository()->getAgentMessageId($contextId) ?: null;
		if ($pendingMessageId === null)
		{
			return 0;
		}

		$chat = Chat::getInstance($chatId);
		$imMessage = $chat->getMessage($pendingMessageId);
		if ($imMessage === null)
		{
			return 0;
		}

		$finishedAt = time();
		$messageParamsRepo = $this->getMessageParamsRepository();
		$existingParams = $messageParamsRepo->getMessageParams($pendingMessageId);

		// The same fold the successful path builds, from the same two sources: a simple-mode plan
		// folds the phrases it passed, an agent turn folds the substep history it accumulated.
		$planPosition = $this->getReasoningPlanPosition();
		$droppedPlan = $planPosition->readFromMessage($imMessage);
		$droppedPlanPosition = $droppedPlan === [] ? 0 : $planPosition->position($droppedPlan, $finishedAt);
		$history = $this->resolveThinkingFoldTexts($droppedPlan, $droppedPlanPosition, $existingParams);
		$warning = $this->resolveExternalOperationWarning($existingParams);

		// Nothing was reported before the stop and there is no warning to preserve: just drop the
		// bubble the way the terminal cleanup does. That removes the thinking block too, so the client unlocks.
		if ($history === [] && $warning === null)
		{
			return $this->deletePendingMessage($pendingMessageId) ? 0 : false;
		}

		$startedAt = (int)($existingParams[SendContextualStatus::THINKING_STARTED_AT_KEY] ?? 0);
		$elapsedSeconds = $startedAt > 0 ? max(1, $finishedAt - $startedAt) : 1;

		$builderResult = $this->buildStoppedBlocks($chat, $history, $warning, $elapsedSeconds);
		if (!$builderResult->isSuccess())
		{
			if ($warning === null && !$preserveResult)
			{
				return $this->deletePendingMessage($pendingMessageId) ? 0 : false;
			}

			return false;
		}

		$blocksBuilder = $builderResult->getBlocksBuilder();

		$freshMessage = $this->buildStoppedMessage($imMessage, $chat, $blocksBuilder);
		$freshMessage->addParam(ImBot::PARAM_TERMINAL_CONTEXT_ID, $contextId);

		// Send the fold first and drop the old bubble only after it lands: if the send fails, the
		// collapsed history is not lost.
		$sendResult = $chat->sendMessage($freshMessage);
		$newMessageId = $sendResult->getMessageId();
		if (!$newMessageId)
		{
			if ($warning === null && !$preserveResult)
			{
				return $this->deletePendingMessage($pendingMessageId) ? 0 : false;
			}

			return false;
		}

		$stored = $messageParamsRepo->setMessageParams($newMessageId, $chatId, [
			'messageType' => Enum\MessageType::Default->value,
			'isSystem' => false,
			SendContextualStatus::CONTEXT_ID_KEY => $contextId,
			SendContextualStatus::THINKING_HISTORY_KEY => $history,
		]);
		if ($preserveResult && (!$stored
			|| !$this->getSessionRepository()->setAgentMessageId($contextId, $newMessageId)))
		{
			$this->deletePendingMessage($newMessageId);

			return false;
		}
		$this->deletePendingMessage($pendingMessageId);

		return $newMessageId;
	}

	/**
	 * @param string[] $history
	 * @internal protected only as a test seam; not part of the service surface.
	 */
	protected function buildStoppedBlocks(
		Chat $chat,
		array $history,
		?string $warning,
		int $elapsedSeconds,
	): BuilderResult
	{
		$builder = new BlocksBuilder($chat);
		if ($history !== [])
		{
			$elements = UnorderedListElements::create();
			foreach ($history as $item)
			{
				$elements->addElement($item);
			}

			if (ServiceBlockAvailability::isAvailable())
			{
				$builder->addBlock(
					BlockItem::createUnorderedListBlock(
						$elements,
						Color::Tertiary,
						null,
						Fold::create(ThinkingDurationFormatter::format($elapsedSeconds)),
						null,
						SendContextualStatus::THINKING_FOLD_BLOCK_ID,
					)->asService(),
				);
			}
			else
			{
				$builder->addUnorderedListBlock(
					$elements,
					Color::Tertiary,
					null,
					Fold::create(ThinkingDurationFormatter::format($elapsedSeconds)),
					null,
					SendContextualStatus::THINKING_FOLD_BLOCK_ID,
				);
			}
		}

		if ($warning !== null)
		{
			$builder->addTextBlock($warning, null, StopPresentationService::STOP_WARNING_BLOCK_ID);
		}

		return $builder->build();
	}

	protected function buildStoppedMessage(
		Message $imMessage,
		Chat $chat,
		Message\BlocksBuilder\Entity\BlocksBuilder $blocksBuilder,
	): Message
	{
		$freshMessage = (new Message())
			->setMessage($blocksBuilder->getPayloadText())
			->setBlocksBuilder($blocksBuilder)
			->setAuthorId($imMessage->getAuthorId())
			->setChat($chat)
		;

		$freshMessage->addParam(
			Params::COMPONENT_ID,
			SendContextualStatus::resolveComponentId($imMessage->getAuthorId()),
		);
		$freshMessage->addParam(Params::COMPONENT_PARAMS, ['COPILOT_STOPPED' => true]);
		if (SendContextualStatus::isCopilotSender($imMessage->getAuthorId()))
		{
			$copilotRole = $this->resolveCopilotRole($imMessage, $chat->getId());
			if ($copilotRole !== null)
			{
				$freshMessage->addParam(Params::COPILOT_ROLE, $copilotRole);
			}
		}

		return $freshMessage;
	}

	/**
	 * @internal protected only as a test seam; not part of the service surface.
	 */
	protected function resolveExternalOperationWarning(array $messageParams): ?string
	{
		if (($messageParams[StopEvidenceService::PARAM_NAME] ?? false) !== true)
		{
			return null;
		}

		$warning = StopPresentationService::getExternalOperationWarning();

		return $warning !== '' ? $warning : null;
	}

	private function deletePendingMessage(int $pendingMessageId): bool
	{
		$result = ImBot::deleteMessage($pendingMessageId);
		if (!$result)
		{
			$this->getMessageParamsRepository()->deleteMessageParams($pendingMessageId);
		}

		return $result;
	}

	private function getAnswerPayloadAssembler(): AnswerPayloadAssembler
	{
		return ServiceLocator::getInstance()->get(AnswerPayloadAssembler::class);
	}

	private function getSuggestionKeyboardBuilder(): SuggestionKeyboardBuilder
	{
		return ServiceLocator::getInstance()->get(SuggestionKeyboardBuilder::class);
	}

	private function getReasoningPlanPosition(): ReasoningPlanPosition
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanPosition::class);
	}

	private function getReasoningPlanLifecycle(): ReasoningPlanLifecycle
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanLifecycle::class);
	}

	private function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}

	private function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	private function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
