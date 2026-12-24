<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionPromptBuilder;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionPromptContext;
use Bitrix\AI\Config;
use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AI\Service\BasicAuthToken;
use Bitrix\AI\Service\RequestContext;
use Bitrix\AI\Tuning\Manager as AITuningManager;
use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Context\ContextProvider;
use Bitrix\AiAssistant\Context\ContextService;
use Bitrix\AiAssistant\Context\Dto\MessageContextDto;
use Bitrix\AiAssistant\Context\Exception\McpContextBuildException;
use Bitrix\AiAssistant\Core\Config\SimpleRuntimeConfig;
use Bitrix\AiAssistant\Core\Dto\AiRequestSubmissionResult;
use Bitrix\AiAssistant\Core\Dto\FeedbackScoreDto;
use Bitrix\AiAssistant\Core\Dto\FormFeedbackScoreDto;
use Bitrix\AiAssistant\Core\Dto\GenerationStartOutcome;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\RepeatUsageStateDto;
use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\AiAssistant\Core\Dto\UsageAttributionDto;
use Bitrix\AiAssistant\Core\Enum;
use Bitrix\AiAssistant\Core\Enum\RouterMode;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Helper\GuestUserHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Limiter\AiLimitPolicyService;
use Bitrix\AiAssistant\Core\Limiter\QueryLimiter;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Message\LimitErrorMessage;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;
use Bitrix\AiAssistant\Core\Repository\ChatRouterModeRepository;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Regeneration\Service\GroupRegenerationQuota;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Service\Capability\SkillsResolver;
use Bitrix\AiAssistant\Core\Service\Command\PendingPlaceholderCreator;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\AiAssistant\DataProviders\History\ExplicitUrlExtractor;
use Bitrix\AiAssistant\DataProviders\History\MessageTextConverter;
use Bitrix\AiAssistant\Definition\DefinitionProvider;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\AiAssistant\Integrations\AI\WebSearchSettings;
use Bitrix\AiAssistant\Logging\TraceIdProvider;
use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;
use Bitrix\AiAssistant\RemoteMcp\Service\MessageMcpSelectionValidator;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Bitrix24\Integration\AI\Enum\Provider;
use Bitrix\Bitrix24\Integration\AI\Enum\RegionCategory;
use Bitrix\Bitrix24\Integration\AI\QueueServerManager;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Integration\AI\RoleManager;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Http;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Uri;
use Bitrix\Pull\Event;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;
use CBitrix24;
use RuntimeException;

class AiClient
{
	public const EXTERNAL_MENTION_ANALYTICS_PARAM = 'externalMentionAnalyticsTurn';

	/** @internal Shared by the submission and terminal callback paths. */
	public static function getExternalMentionAnalyticsSnapshot(
		MessageParamsRepository $repository,
		int $messageId,
	): ?array
	{
		$snapshot = $repository->getMessageParams($messageId)['copilotExternalMentionAnalytics'] ?? null;

		return is_array($snapshot) && ($snapshot['originalMessageId'] ?? null) === $messageId
			? $snapshot
			: null;
	}

	/** @internal Shared by the submission and terminal callback paths. */
	public static function emitExternalMentionAnalytics(
		MessageParamsRepository $repository,
		int $messageId,
		string $eventName,
		string $status,
		?array $snapshot = null,
	): void
	{
		$reason = 'context_unavailable';
		try
		{
			$snapshot ??= static::getExternalMentionAnalyticsSnapshot($repository, $messageId);
			if ($snapshot === null)
			{
				return;
			}
			if (!is_callable([$repository, 'tryClaimAnalyticsEvent']) || !static::isExternalMentionEmitterAvailable())
			{
				self::warnExternalMentionAnalytics($messageId, $eventName, 'dependency_unavailable');

				return;
			}
			if (!$repository->tryClaimAnalyticsEvent($messageId, $eventName))
			{
				return;
			}

			$reason = 'emitter_failure';
			static::emitExternalMentionSnapshot($eventName, $snapshot, $status);
		}
		catch (\Throwable)
		{
			self::warnExternalMentionAnalytics($messageId, $eventName, $reason);
		}
	}

	private static function warnExternalMentionAnalytics(int $messageId, string $eventName, string $reason): void
	{
		try
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				'External mention analytics emission skipped',
				['messageId' => $messageId, 'eventName' => $eventName, 'reason' => $reason],
			);
		}
		catch (\Throwable)
		{
		}
	}

	/** @internal Transport evidence takes precedence over domain errors in the body. */
	public static function emitExternalMentionSubmissionAnalytics(
		MessageParamsRepository $repository,
		int $messageId,
		array $response,
	): void
	{
		if (($response['body'] ?? false) === false || !empty($response['errors']))
		{
			return;
		}
		$status = $response['status'] ?? null;
		if ($status === self::HTTP_CODE_OK)
		{
			static::emitExternalMentionAnalytics($repository, $messageId, 'copilot_mention', 'success');
		}
		elseif (is_int($status) && $status >= 400 && $status < 500)
		{
			$body = is_string($response['body']) ? json_decode($response['body'], true) : null;
			$rawCode = is_array($body) && is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null;
			static::emitExternalMentionAnalytics(
				$repository, $messageId, 'copilot_mention',
				static::mapExternalMentionErrorStatus(is_string($rawCode) ? $rawCode : "HTTP_{$status}"),
			);
		}
	}

	/** @internal Raw V2 codes are deliberately independent of the UI error enum. */
	public static function mapExternalMentionErrorStatus(
		mixed $rawCode,
		bool $monthlyPoolLimitExceeded = false,
		bool $dailyLimitExceeded = false,
	): string
	{
		if ($monthlyPoolLimitExceeded)
		{
			return 'error_limit_monthly';
		}
		if ($dailyLimitExceeded)
		{
			return 'error_limit_daily';
		}

		return match ($rawCode)
		{
			'AI_ENGINE_ERROR_PROVIDER' => 'error_provider',
			'AIASSISTANT_LIMIT_BAAS', 'AIASSISTANT_LIMIT_BAAS_MARKET', 'AIASSISTANT_LIMIT_BAAS_MARKET_RU' => 'error_limit_baas',
			default => 'error_b24',
		};
	}

	/** @internal protected only as an emitter test seam. */
	protected static function isExternalMentionEmitterAvailable(): bool
	{
		return is_callable([\Bitrix\Im\V2\Analytics\CopilotAnalytics::class, 'emitExternalMentionEvent']);
	}

	/** @internal protected only as an emitter test seam. */
	protected static function emitExternalMentionSnapshot(string $eventName, array $snapshot, string $status): void
	{
		\Bitrix\Im\V2\Analytics\CopilotAnalytics::emitExternalMentionEvent(
			$eventName, $snapshot, (int)$snapshot['initiatorId'], $status,
		);
	}

	private const FEEDBACK_PORTAL_URL_HEADER = 'X-BX-Portal-Url';
	private const SUCCESS_CALLBACK_URL_TEMPLATE = '/bitrix/services/main/ajax.php?action=aiassistant.api.MartaWebhook.success';
	private const COMMAND_CALLBACK_URL_TEMPLATE = '/bitrix/services/main/ajax.php?action=aiassistant.api.MartaWebhook.command';
	private const ERROR_CALLBACK_URL_TEMPLATE = '/bitrix/services/main/ajax.php?action=aiassistant.api.MartaWebhook.error';
	private const GENERATION_CONTROL_CALLBACK_URL_TEMPLATE = '/bitrix/services/main/ajax.php?action=aiassistant.api.MartaWebhook.generationControl';
	private const QUEUE_ENDPOINT = '/api/v1/proxy/send';
	// Upstream timeout here is far longer than on /proxy/send, which cuts tool-heavy agent runs short.
	private const AGENTS_QUEUE_ENDPOINT = '/api/v1/agents/send';
	private const FEEDBACK_ENDPOINT = '/api/v1/feedback';
	private const FEEDBACK_REMOVE_ENDPOINT = '/api/v1/feedback/remove';
	private const FEEDBACK_STATE_ENDPOINT = '/api/v1/feedback/state';
	private const FEATURE_COPILOT = 'aiassistant.copilot';
	private const FEATURE_COPILOT_AGENT = 'aiassistant.copilot.agent';
	private const FEATURE_MENTION = 'aiassistant.mention';
	private const FORM_FEEDBACK_ENDPOINT = '/api/v1/form-feedback';
	// Trailing part of the service URL; the sibling endpoints above replace it.
	private const CHAT_ENDPOINT = '/chat';
	private const FEEDBACK_HTTP_TIMEOUT = 15;
	private const FORM_FEEDBACK_HTTP_TIMEOUT = 3;
	private const HTTP_CODE_OK = 200;
	private const HTTP_CODE_ACCEPTED = 202;
	public const DEFAULT_PROVIDER = 'b24ai';

	private const PORTAL_ENV_B24_PROD = 'b24prod';
	private const PORTAL_ENV_B24_STAGE = 'b24stage';
	private const PORTAL_ENV_B24_ETALON = 'b24etalon';

	// Transient correlation tag; stripped before sending the payload to Marta (Inv-8).
	private const TRIGGER_TAG = '__messageId';

	private const ROUTE_MODE_HEADER = 'x-route-mode';
	private const ROUTE_MODE_AGENT = 'agent';
	private const MCP_SELECTION_INVALID = 'MCP_SELECTION_INVALID';
	private const MCP_SELECTION_UNAVAILABLE = 'MCP_SELECTION_UNAVAILABLE';
	private const MCP_CONTEXT_BUILD_FAILED = 'MCP_CONTEXT_BUILD_FAILED';
	private const MCP_SELECTION_INVALID_REASON = 'invalid_payload';

	private QueryLimiter $queryLimiter;
	private AiLimitPolicyService $aiLimitPolicyService;
	private MessageSender $messageSender;
	private SessionManager $sessionManager;
	private PageContextParser $pageContextParser;
	private ChatRouterModeRepository $routerModeRepository;
	private ?array $chatAnalytics = null;

	private ?string $analyticsContextId = null;
	private bool $monthlyPoolLimitExceeded = false;
	// Where the turn being submitted came from. Undeclared until an entry point says so, because
	// a turn of unknown origin may not be described by whatever request happens to carry it.
	private ?SessionOriginDto $turnOrigin = null;
	private ?GenerationStartOutcome $startOutcome = null;
	protected ?AiRequestSubmissionResult $lastQuerySubmissionResult = null;
	/** Called only after the group repeat HTTP request has been fully prepared. */
	private ?\Closure $beforeQueuePost = null;
	private array $answerVersionContinuationApplicability = [];

	public function __construct(
		MessageSender $messageSender,
		QueryLimiter $queryLimiter,
		SessionManager $sessionManager,
		PageContextParser $pageContextParser,
		ChatRouterModeRepository $routerModeRepository,
		private readonly BackgroundJobScheduler $backgroundJobScheduler,
		private readonly MessageParamsRepository $messageParamsRepository,
		?AiLimitPolicyService $aiLimitPolicyService = null,
	)
	{
		$this->sessionManager = $sessionManager;
		$this->queryLimiter = $queryLimiter;
		$this->messageSender = $messageSender;
		$this->pageContextParser = $pageContextParser;
		$this->routerModeRepository = $routerModeRepository;
		$this->aiLimitPolicyService = $aiLimitPolicyService ?? new AiLimitPolicyService();
	}

	/**
	 * @throws ArgumentException
	 */
	public function sendRequest(MessageDto $messageDto): bool
	{
		$snapshot = $this->prepareAnswerVersionContinuation($messageDto);
		if ($snapshot !== null && ($snapshot['state'] !== 'reserved' || $snapshot['member']['contextId'] !== null))
		{
			return false;
		}
		try
		{
			return $this->sendRequestInternal($messageDto);
		}
		finally
		{
			$this->releaseUnsubmittedAnswerVersionContinuation($messageDto);
		}
	}

	public function prepareAnswerVersionContinuation(MessageDto $messageDto): ?array
	{
		if (!$this->isAnswerVersionContinuationApplicable($messageDto))
		{
			return null;
		}
		$service = $this->getAnswerVersionService();
		$existing = $service->getContinuation($messageDto->id);
		if ($existing !== null)
		{
			return $existing;
		}

		return $service->prepareContinuation($messageDto->chatId, $messageDto->authorId, $messageDto->id,
			$service->needsContinuationPromptReferences($messageDto->chatId)
				? $this->collectAnswerVersionMessageIds($messageDto) : []);
	}

	public function releaseUnsubmittedAnswerVersionContinuation(MessageDto $messageDto): void
	{
		if ($this->readAnswerVersionContinuation($messageDto) !== null)
		{
			$this->getAnswerVersionService()->rejectUnsubmittedContinuation($messageDto->chatId, $messageDto->id);
		}
	}

	private function readAnswerVersionContinuation(MessageDto $messageDto): ?array
	{
		return $this->isAnswerVersionContinuationApplicable($messageDto)
			? $this->getAnswerVersionService()->getContinuation($messageDto->id)
			: null;
	}

	private function isAnswerVersionContinuationApplicable(MessageDto $messageDto): bool
	{
		if ($messageDto->chatId <= 0
			|| ($messageDto->params['generationSource'] ?? null) === 'regenerate'
			|| isset($messageDto->params[GroupRegenerationQuota::RESERVATION_DTO_PARAM]))
		{
			return false;
		}
		$key = $messageDto->chatId . ':' . $messageDto->id;

		return $this->answerVersionContinuationApplicability[$key]
			??= $this->getAnswerVersionService()->needsContinuation($messageDto->chatId);
	}

	protected function collectAnswerVersionMessageIds(MessageDto $messageDto): array
	{
		return (new \Bitrix\AiAssistant\DataProviders\ChatHistoryProvider())->getAnswerVersionMessageIds(
			$messageDto->chatId, $messageDto->id,
			isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null,
			$messageDto->authorId,
		);
	}

	protected function getAnswerVersionService(): AnswerVersionService
	{
		return ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	protected function getAnswerVersionPromptContext(): AnswerVersionPromptContext
	{
		return ServiceLocator::getInstance()->get(AnswerVersionPromptContext::class);
	}

	protected function getAnswerVersionPromptBuilder(): AnswerVersionPromptBuilder
	{
		return ServiceLocator::getInstance()->get(AnswerVersionPromptBuilder::class);
	}

	/**
	 * Continues a turn whose session and pending message were created before an asynchronous preflight.
	 */
	public function sendExistingSessionRequest(MessageDto $messageDto, string $contextId): bool
	{
		if (!$this->isMatchingSession($messageDto, $contextId))
		{
			return false;
		}

		$snapshot = $this->readAnswerVersionContinuation($messageDto);
		if ($snapshot !== null && ($snapshot['state'] !== 'reserved' || $snapshot['member']['submissionStarted']))
		{
			return false;
		}

		return $this->sendRequestInternal($messageDto, $contextId);
	}

	private function sendRequestInternal(MessageDto $messageDto, ?string $existingContextId = null): bool
	{
		$this->chatAnalytics = null;
		$this->analyticsContextId = $existingContextId;
		$this->monthlyPoolLimitExceeded = false;
		$this->turnOrigin = SessionOriginDto::chat();
		$this->startOutcome = null;
		$senderBotId = isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null;
		$isInline = Enum\ChatMode::fromParams($messageDto->params) === Enum\ChatMode::Inline;

		try
		{
			$exceededPeriod = $this->queryLimiter->evaluateQueryPermission($messageDto->authorId);
			if ($exceededPeriod !== null)
			{
				$this->emitExternalMentionStartAnalytics(
					$messageDto,
					$exceededPeriod === 'baas'
						? 'error_limit_baas' : self::mapExternalMentionErrorStatus(null, false, true),
				);
				$result = $this->sendLimitExceededError($messageDto, $isInline, $senderBotId);
				$this->finishRejectedExistingSession($messageDto, $existingContextId);

				return $result;
			}

			$mcpAuthIds = $this->extractMcpAuthIds($messageDto);
			if (($messageDto->params['mcpAuthIdsInvalid'] ?? false) === true || $mcpAuthIds === null)
			{
				$errorMsg = new ErrorMessage(
					Loc::getMessage(Enum\ErrorMessage::RequestError->value),
					self::MCP_SELECTION_INVALID,
					$messageDto->id,
					true,
					User::getUserLanguage(),
				);
				$errorMsg->addParam(new DefaultParameter('reason', self::MCP_SELECTION_INVALID_REASON));

				if ($isInline)
				{
					$errorMsg->setReplyId($messageDto->id);
				}

				$this->refuseStart($messageDto, $errorMsg, $senderBotId);
				$chatAnalytics = $this->getChatAnalytics($messageDto);
				$this->getAnalyticsService()->sendQueryErrorEvent(self::MCP_SELECTION_INVALID, $chatAnalytics);
				$this->emitExternalMentionStartAnalytics(
					$messageDto,
					self::mapExternalMentionErrorStatus(self::MCP_SELECTION_INVALID),
				);
				$this->finishRejectedExistingSession($messageDto, $existingContextId);

				return false;
			}

			$unavailableSelection = $mcpAuthIds === []
				? null
				: $this->getMcpSelectionUnavailable($messageDto->authorId, $mcpAuthIds);
			if ($unavailableSelection !== null)
			{
				$errorMsg = new ErrorMessage(
					Loc::getMessage(Enum\ErrorMessage::RequestError->value),
					self::MCP_SELECTION_UNAVAILABLE,
					$messageDto->id,
					true,
					User::getUserLanguage(),
				);
				$errorMsg->addParam(new DefaultParameter('reason', $unavailableSelection['reason']));
				$errorMsg->addParam(new DefaultParameter('mcpAuthId', $unavailableSelection['mcpAuthId']));

				if ($isInline)
				{
					$errorMsg->setReplyId($messageDto->id);
				}

				$this->refuseStart($messageDto, $errorMsg, $senderBotId);
				$chatAnalytics = $this->getChatAnalytics($messageDto);
				$this->getAnalyticsService()->sendQueryErrorEvent(self::MCP_SELECTION_UNAVAILABLE, $chatAnalytics);
				$this->emitExternalMentionStartAnalytics(
					$messageDto,
					self::mapExternalMentionErrorStatus(self::MCP_SELECTION_UNAVAILABLE),
				);
				$this->finishRejectedExistingSession($messageDto, $existingContextId);

				return false;
			}

			// The final route may be chosen after the request leaves the portal, so generation control is
			// attached up front. Both Agent and Simple can then use the same turn-scoped stop transport.
			$forceAgentMode = $this->shouldForceAgentMode($messageDto);
			$stopTransport = $this->resolveStopTransport($messageDto, $forceAgentMode);
		}
		catch (\Throwable $exception)
		{
			$this->finishRejectedExistingSession($messageDto, $existingContextId);

			throw $exception;
		}

		$sessionStart = $existingContextId === null
			? $this->createInteractiveSession($messageDto, $senderBotId)
			: ['contextId' => $existingContextId, 'blocked' => false]
		;
		$contextId = $sessionStart['contextId'];
		if ($sessionStart['blocked'])
		{
			return false;
		}

		if ($contextId === null)
		{
			$errorMsg = new ErrorMessage(
				Loc::getMessage(Enum\ErrorMessage::RequestError->value),
				Enum\ErrorMessage::RequestError->name,
				$messageDto->id,
				true,
				User::getUserLanguage(),
			);

			if ($isInline)
			{
				$errorMsg->setReplyId($messageDto->id);
			}

			$this->refuseStart($messageDto, $errorMsg, $senderBotId);
			$chatAnalytics = $this->getChatAnalytics($messageDto);
			$this->getAnalyticsService()->sendQueryErrorEvent(Enum\ErrorMessage::RequestError->name, $chatAnalytics);
			$this->emitExternalMentionStartAnalytics($messageDto, 'error_b24');

			return false;
		}

		$continuation = $this->readAnswerVersionContinuation($messageDto);
		if ($continuation !== null && !$this->getAnswerVersionService()->bindContinuationSession(
			$messageDto->chatId, $messageDto->id, $continuation['id'], $contextId,
		))
		{
			$this->sessionManager->deleteSession($contextId);

			return false;
		}
		$reservationId = $messageDto->params[GroupRegenerationQuota::RESERVATION_DTO_PARAM] ?? null;
		$chat = $this->resolveChat($messageDto->chatId);
		$isMultiMemberCopilot = $chat->getType() === Chat::IM_TYPE_COPILOT && $chat->getUserCount() > 2;
		if (is_string($reservationId) && !$this->getGroupRegenerationQuota()->bindContextId($reservationId, $contextId))
		{
			$this->sessionManager->deleteSession($contextId);

			return $this->refuseUnboundGroupRegeneration($messageDto, $senderBotId);
		}

		// Puts the clients into the generating state - which is what shows the stop button and blocks
		// the input. It is published here, off the session row, and not once the queue has accepted
		// the turn: everything below (building the MCP context, the hop itself, the analytics event)
		// takes hundreds of milliseconds on an idle stand and is unbounded on a loaded portal, and
		// the button has to be reachable for the whole of it. The session row is the same thing the
		// poll endpoint and chat load already read a running turn from.
		if ($existingContextId === null)
		{
			$this->publishGenerating($messageDto->chatId, $messageDto->authorId);
		}
		$turnIsLive = false;
		$submissionOutcomeUnknown = false;
		$localRefusalConfirmed = false;

		try
		{
			$this->saveRequestCopilotRole($messageDto, $senderBotId);
			try
			{
				if ($existingContextId === null && !is_string($reservationId) && !$isMultiMemberCopilot && $continuation === null)
				{
					$this->lastQuerySubmissionResult = null;
					$isQueued = $this->query(
						$messageDto,
						$contextId,
						$forceAgentMode,
						$stopTransport['generationControlEnabled'],
					);
					$submissionOutcomeUnknown = $this->lastQuerySubmissionResult?->status
						=== AiRequestSubmissionResult::STATUS_UNKNOWN;
				}
				elseif ($existingContextId === null)
				{
					$submissionResult = $this->queryForSubmission(
						$messageDto,
						$contextId,
						$forceAgentMode,
						$stopTransport['generationControlEnabled'],
					);
					$isQueued = $submissionResult->isAccepted();
					$submissionOutcomeUnknown = $submissionResult->status === AiRequestSubmissionResult::STATUS_UNKNOWN;
				}
				else
				{
					$submissionResult = $this->queryExistingSession(
						$messageDto,
						$contextId,
						$forceAgentMode,
						$stopTransport['generationControlEnabled'],
					);
					$isQueued = $submissionResult->isAccepted();
					$submissionOutcomeUnknown = $submissionResult->status
						=== AiRequestSubmissionResult::STATUS_UNKNOWN;
				}
				if (isset($submissionResult) && in_array($submissionResult->errorCode, [
					'ANSWER_VERSION_CONTEXT_TOO_LARGE', 'ANSWER_VERSION_SIMPLE_CONTEXT_INVALID',
				], true))
				{
					$requestFailureReason = $submissionResult->errorCode;
				}
			}
			catch (McpContextBuildException)
			{
				$this->getTracedLogger()->warning(sprintf(
					'AiClient could not build the complete MCP context. Author ID: %s, Message ID: %s',
					$messageDto->authorId,
					$messageDto->id,
				));
				$chatAnalytics = $this->getChatAnalytics($messageDto);
				$this->getAnalyticsService()->sendQueryErrorEvent(self::MCP_CONTEXT_BUILD_FAILED, $chatAnalytics);
				$this->emitExternalMentionStartAnalytics(
					$messageDto,
					self::mapExternalMentionErrorStatus(self::MCP_CONTEXT_BUILD_FAILED),
				);
				$isQueued = false;
			}
			catch (\LengthException $exception)
			{
				if ($exception->getCode() !== 413 || $exception->getMessage() !== 'ANSWER_VERSION_CONTEXT_TOO_LARGE')
				{
					throw $exception;
				}
				$isQueued = false;
				$requestFailureReason = $exception->getMessage();
			}

			if ($isQueued)
			{
				// Marked live before anything else: the queue has the turn, so it will be answered
				// whatever happens below. Declaring it dead would release the clients, let a second
				// generation start in the same chat and drop the stop intent of a running turn.
				// The outcome is recorded right here for the same reason: a failure of the bookkeeping
				// below must not turn a turn the queue already took into a refusal.
				$turnIsLive = true;
				$this->startOutcome = GenerationStartOutcome::accepted(is_string($reservationId) ? $contextId : null);
				if ($continuation !== null)
				{
					$this->getAnswerVersionService()->confirmContinuation(
						$messageDto->chatId, $messageDto->id, $continuation['id'], $contextId,
					);
				}
				$this->queryLimiter->recordQuery($messageDto->authorId);

				if (
					$existingContextId === null
					&& ($stopTransport['groupStopEnabled'] || $this->isContextualStatusSupported())
				)
				{
					if ($forceAgentMode)
					{
						$this->scheduleEarlyPlaceholder($messageDto, $contextId);
					}
					// A simple-mode turn gets the same bubble to carry its reasoning plan; the
					// delete-then-repost flicker on a fast reply is the accepted price of that plan.
					elseif ($this->isSimpleReasoningTurn($messageDto))
					{
						$this->ensureEarlyPlaceholder($messageDto, $contextId, true);
					}
					// Every other accepted route (inline, group, router-decided) gets the same
					// thinking bubble, deferred like the agent one: the queue already has the turn,
					// so the request stack must not pay the message write.
					else
					{
						$this->scheduleEarlyPlaceholder($messageDto, $contextId);
					}
				}

				return true;
			}
			if ($submissionOutcomeUnknown)
			{
				if ($continuation !== null)
				{
					$this->getAnswerVersionService()->markContinuationUnknown(
						$messageDto->chatId, $messageDto->id, $continuation['id'], $contextId,
					);
				}
				if (is_string($reservationId) || $continuation !== null)
				{
					$this->startOutcome = GenerationStartOutcome::unknown($contextId);
				}

				// Marta may already own the turn. Keep the dispatching session for its callback or
				// the ordinary expiry cleanup instead of publishing a competing local failure.
				return false;
			}

			if ($this->monthlyPoolLimitExceeded)
			{
				return $this->sendLimitExceededError($messageDto, $isInline, $senderBotId);
			}

			$errorMsg = new ErrorMessage(
				Loc::getMessage(Enum\ErrorMessage::RequestError->value),
				Enum\ErrorMessage::RequestError->name,
				$messageDto->id,
				true,
				User::getUserLanguage(),
			);

			if ($isInline)
			{
				$errorMsg->setReplyId($messageDto->id);
			}

			if (isset($requestFailureReason))
			{
				$errorMsg->addParam(new DefaultParameter('reason', $requestFailureReason));
			}
			$this->refuseStart($messageDto, $errorMsg, $senderBotId);
			$localRefusalConfirmed = true;

			return false;
		}
		finally
		{
			if (!$turnIsLive && !$submissionOutcomeUnknown)
			{
				if ($continuation !== null)
				{
					$this->getAnswerVersionService()->rejectContinuation(
						$messageDto->chatId, $messageDto->id, $continuation['id'], $contextId,
					);
				}
				// Nothing accepted this turn. The session row goes first: findActiveByChatId reads
				// those rows back as a running generation, so one left behind would restore the
				// locked state on the next chat load and hold it for the hour a session lives.
				// Then the clients are released - the generating signal above already reached them.
				// Covers every exit of the block above, including a throw leaving for the caller.
				if ($existingContextId === null)
				{
					$sessionCleanupConfirmed = $this->sessionManager->deleteSession($contextId);
					if ($localRefusalConfirmed && $sessionCleanupConfirmed)
					{
						$this->emitExternalMentionStartAnalytics($messageDto, 'error_b24');
					}
				}
				else
				{
					$this->getContextualStatusResponseService()->dropSessionAndPendingBubble(
						$messageDto->chatId,
						null,
						$contextId,
					);
				}
				$this->getGenerationTerminationService()->failed(
					$messageDto->chatId,
					$messageDto->authorId,
					$contextId,
					$messageDto->id,
				);
			}
		}
	}
	private function getGroupRegenerationQuota(): GroupRegenerationQuota
	{
		return new GroupRegenerationQuota($this->messageParamsRepository);
	}

	private function refuseUnboundGroupRegeneration(MessageDto $messageDto, ?int $senderBotId): bool
	{
		$errorMsg = new ErrorMessage(
			Loc::getMessage(Enum\ErrorMessage::RequestError->value),
			Enum\ErrorMessage::RequestError->name,
			$messageDto->id,
		);
		$this->refuseStart($messageDto, $errorMsg, $senderBotId);

		return false;
	}

	/** @internal protected only as a test seam; not a stable override point. */
	protected function queryExistingSession(
		MessageDto $messageDto,
		string $contextId,
		bool $forceAgentMode,
		bool $generationControlEnabled = false,
	): AiRequestSubmissionResult
	{
		$result = $this->queryForSubmission(
			$messageDto,
			$contextId,
			$forceAgentMode,
			$generationControlEnabled,
		);

		return $result;
	}

	/**
	 * @return array{contextId: ?string, blocked: bool}
	 */
	protected function createInteractiveSession(MessageDto $messageDto, ?int $senderBotId): array
	{
		$createSession = fn(): ?string => $this->sessionManager->createSession(
			$messageDto->chatId,
			$messageDto->authorId,
			$messageDto->id,
			$senderBotId,
			origin: $this->isExternalMentionAnalyticsTurn($messageDto)
				? SessionOriginDto::externalMentionAnalytics($messageDto->id) : null,
		);
		if (!ChatScenarioHelper::isOneToOneCopilot($this->resolveChat($messageDto->chatId)))
		{
			return ['contextId' => $createSession(), 'blocked' => false];
		}

		$create = function () use ($messageDto, $createSession): array {
			if ($this->sessionManager->findActiveByChatId($messageDto->chatId) !== null)
			{
				return ['contextId' => null, 'blocked' => true];
			}

			return [
				'contextId' => $createSession(),
				'blocked' => false,
			];
		};

		$result = $this->getInteractiveTurnStartLock()->execute($messageDto->chatId, $create);

		return is_array($result) ? $result : ['contextId' => null, 'blocked' => false];
	}

	private function isMatchingSession(MessageDto $messageDto, string $contextId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		$session = $this->sessionManager->getSessionData($contextId);

		return $session !== null
			&& (int)$session['chatId'] === $messageDto->chatId
			&& (int)$session['userId'] === $messageDto->authorId
			&& (int)$session['messageId'] === $messageDto->id
		;
	}

	private function finishRejectedExistingSession(MessageDto $messageDto, ?string $contextId): void
	{
		$this->getAnswerVersionService()->rejectUnsubmittedContinuation(
			$messageDto->chatId, $messageDto->id, $contextId,
		);

		if ($contextId === null || $contextId === '')
		{
			return;
		}

		$this->getContextualStatusResponseService()->dropSessionAndPendingBubble(
			$messageDto->chatId,
			null,
			$contextId,
		);
		$this->getGenerationTerminationService()->failed(
			$messageDto->chatId,
			$messageDto->authorId,
			$contextId,
			$messageDto->id,
		);
	}

	protected function getInteractiveTurnStartLock(): InteractiveTurnStartLock
	{
		return ServiceLocator::getInstance()->get(InteractiveTurnStartLock::class);
	}

	protected function getContextualStatusResponseService(): ContextualStatusResponseService
	{
		return ServiceLocator::getInstance()->get(ContextualStatusResponseService::class);
	}

	/**
	 * Outcome of the latest start attempt, for the caller that decides what the user is told. The
	 * read consumes it, so a repeated read cannot pass an old outcome off as a new one.
	 */
	public function takeStartOutcome(): ?GenerationStartOutcome
	{
		$outcome = $this->startOutcome;
		$this->startOutcome = null;

		return $outcome;
	}

	/**
	 * Publishes the refusal and records the outcome of the attempt. The message id the transport
	 * returns is the only proof the user was told, so the fact is taken from it.
	 */
	private function refuseStart(MessageDto $messageDto, ErrorMessage $errorMessage, ?int $senderBotId): int
	{
		$messageId = $this->messageSender->sendError($messageDto->chatId, $errorMessage, $senderBotId);
		$this->startOutcome = GenerationStartOutcome::refused($messageId > 0);

		return $messageId;
	}

	/**
	 * @internal protected only as a test seam (the ordering test records the signal); not a stable
	 * override point.
	 */
	protected function publishGenerating(int $chatId, int $userId): void
	{
		$this->getGenerationStatePublisher()->publishGenerating($chatId, $userId);
	}

	protected function getGenerationTerminationService(): GenerationTerminationService
	{
		return ServiceLocator::getInstance()->get(GenerationTerminationService::class);
	}

	private function saveRequestCopilotRole(MessageDto $messageDto, ?int $senderBotId): void
	{
		if (
			!$this->isContextualStatusSupported()
			|| !SendContextualStatus::isCopilotSender($senderBotId)
		)
		{
			return;
		}

		try
		{
			$role = (new RoleManager())->getMainRole($messageDto->chatId);
			if (!is_string($role) || $role === '')
			{
				return;
			}

			$saved = ServiceLocator::getInstance()
				->get(MessageParamsRepository::class)
				->setParam(
					$messageDto->id,
					$messageDto->chatId,
					PendingPlaceholderCreator::REQUEST_COPILOT_ROLE_KEY,
					$role,
				)
			;
			if (!$saved)
			{
				$this->getTracedLogger()->warning(sprintf(
					'AiClient could not persist the Copilot role. Message ID: %s, Chat ID: %s',
					$messageDto->id,
					$messageDto->chatId,
				));
			}
		}
		catch (\Throwable $exception)
		{
			$this->getTracedLogger()->warning(sprintf(
				'AiClient could not persist the Copilot role. Message ID: %s, Chat ID: %s. Error: %s',
				$messageDto->id,
				$messageDto->chatId,
				$exception->getMessage(),
			));
		}
	}

	public function sendScheduledRequest(
		MessageDto $messageDto,
		SessionOriginDto $origin,
	): AiRequestSubmissionResult
	{
		$this->chatAnalytics = null;
		$this->analyticsContextId = null;
		$this->turnOrigin = $origin;
		$senderBotId = isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null;
		// No agent message yet: a scheduled run publishes only the request of the owner, and the
		// placeholder the statuses update is created by the standard contextual-status path.
		$contextId = $this->sessionManager->createSession(
			$messageDto->chatId,
			$messageDto->authorId,
			$messageDto->id,
			$senderBotId,
			$origin,
		);
		if ($contextId === null)
		{
			throw new RuntimeException('Scheduled Marta session cannot be created');
		}

		try
		{
			$result = $this->queryForSubmission(
				$messageDto,
				$contextId,
				$this->shouldForceAgentMode($messageDto),
			);
		}
		catch (\Throwable $exception)
		{
			try
			{
				$this->sessionManager->deleteSession($contextId);
			}
			catch (\Throwable)
			{
			}

			throw $exception;
		}

		if ($result->isAccepted())
		{
			try
			{
				if (!$this->queryLimiter->recordQuery($messageDto->authorId))
				{
					throw new RuntimeException('Accounting operation returned an unsuccessful result');
				}
			}
			catch (\Throwable $exception)
			{
				// The external request is already accepted and must never be submitted twice.
				try
				{
					$this->getTracedLogger()->error(
						'Scheduled request accounting failed after acceptance',
						[
							'contextId' => $contextId,
							'userId' => $messageDto->authorId,
							'originType' => $origin->type,
							'originId' => $origin->id,
							'exception' => $exception->getMessage(),
						],
					);
				}
				catch (\Throwable)
				{
				}
			}
		}
		// On rejection the session is intentionally kept: ScheduledTaskReceiver uses it to
		// publish the failure text over the placeholder and deletes the bubble afterwards.

		return $result;
	}

	protected function isContextualStatusSupported(): bool
	{
		return Feature::getInstance()->isContextualStatusSupported();
	}

	/**
	 * Simple reasoning is decided here, next to the route decision, so the placeholder gate and
	 * the request header can never disagree about the route of the turn.
	 */
	protected function isSimpleReasoningTurn(MessageDto $messageDto): bool
	{
		if (!$this->isSimpleReasoningAvailable())
		{
			return false;
		}

		$chat = $this->resolveChat($messageDto->chatId);

		return $chat->getType() === Chat::IM_TYPE_COPILOT
			|| $chat instanceof Chat\PrivateChat
			|| ChatScenarioHelper::isRealGroupChat($chat);
	}

	/** @internal protected only as a test seam (the gate test declares the flags); not a stable override point. */
	protected function isSimpleReasoningAvailable(): bool
	{
		return Feature::getInstance()->isBitrixGptV2Available()
			&& ServiceLocator::getInstance()->get(ReasoningPlanLifecycle::class)->isEnabled();
	}

	/** @internal protected only as a test seam (the gate test hands over a chat); not a stable override point. */
	protected function resolveChat(int $chatId): Chat
	{
		return Chat::getInstance($chatId);
	}

	/**
	 * @return array{generationControlEnabled: bool, groupStopEnabled: bool}
	 */
	protected function resolveStopTransport(MessageDto $messageDto, bool $forceAgentMode): array
	{
		$chat = $this->resolveChat($messageDto->chatId);
		if (ChatScenarioHelper::isOneToOneCopilot($chat))
		{
			return [
				'generationControlEnabled' => $this->isStopGenerationAvailableForUser($messageDto->authorId),
				'groupStopEnabled' => false,
			];
		}

		$isGroupControlEnabled = ChatScenarioHelper::isRealGroupChat($chat);

		return [
			'generationControlEnabled' => $isGroupControlEnabled,
			'groupStopEnabled' => $forceAgentMode && $isGroupControlEnabled,
		];
	}

	protected function scheduleEarlyPlaceholder(MessageDto $messageDto, string $contextId): void
	{
		$this->backgroundJobScheduler->schedule(
			fn() => $this->ensureEarlyPlaceholder($messageDto, $contextId),
		);
	}

	protected function ensureEarlyPlaceholder(
		MessageDto $messageDto,
		string $contextId,
		bool $withReasoningPlan = false,
	): void
	{
		try
		{
			$senderBotId = isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null;
			// Parity with the report_step path (AiServiceCallback botId fallback) so the early
			// placeholder and later substeps resolve an identical COMPONENT_ID.
			$botId = $senderBotId ?? ServiceLocator::getInstance()->get(AiBot::class)->getBotId();

			(new PendingPlaceholderCreator())->ensurePlaceholder(
				$messageDto->chatId,
				$contextId,
				$botId,
				Loader::includeModule('im')
					&& $messageDto->authorId !== 0
					&& $messageDto->authorId !== ImBot::getBotId()
					&& Enum\ChatMode::fromParams($messageDto->params) === Enum\ChatMode::Inline,
				$messageDto->id,
				null,
				$withReasoningPlan,
			);
		}
		catch (\Throwable)
		{
			// Best-effort placeholder: the request is already queued, so a failure must not break the turn.
		}
	}

	/** @internal protected only as a test seam (tests stub the queue dispatch); not a stable override point. */
	protected function query(
		MessageDto $messageDto,
		string $contextId,
		bool $forceAgentMode,
		bool $generationControlEnabled = false,
	): bool
	{
		$this->lastQuerySubmissionResult = $this->queryForSubmission(
			$messageDto,
			$contextId,
			$forceAgentMode,
			$generationControlEnabled,
		);

		return $this->lastQuerySubmissionResult->isAccepted();
	}

	/**
	 * Interactive callers only need "accepted or not", but a scheduled run has to tell a refused
	 * request from an unconfirmed one: the first may be retried, the second may already be queued.
	 */
	protected function queryForSubmission(
		MessageDto $messageDto,
		string $contextId,
		bool $forceAgentMode,
		bool $generationControlEnabled = false,
	): AiRequestSubmissionResult
	{
		$this->analyticsContextId = $contextId;
		$usage = $this->resolveUsageAttribution($messageDto, $forceAgentMode);

		try
		{
			$params = $this->makeRequestParams(
				$messageDto,
				$contextId,
				$forceAgentMode,
				$generationControlEnabled,
			);
		}
		catch (\LengthException|\UnexpectedValueException $exception)
		{
			if (($exception instanceof \LengthException && $exception->getCode() === 413
					&& $exception->getMessage() === 'ANSWER_VERSION_CONTEXT_TOO_LARGE')
				|| ($exception instanceof \UnexpectedValueException && $exception->getCode() === 422
					&& $exception->getMessage() === 'ANSWER_VERSION_SIMPLE_CONTEXT_INVALID'))
			{
				return AiRequestSubmissionResult::rejected($contextId, $exception->getMessage());
			}
			throw $exception;
		}

		$requestUrl = $this->getQueueUrl($forceAgentMode);

		$reserved = false;
		$httpAccepted = false;

		try
		{
			$reservationResult = $this->aiLimitPolicyService->tryConsumeSharedMonthly($messageDto->authorId, 1);
			if ($reservationResult === false)
			{
				$this->monthlyPoolLimitExceeded = true;
				$this->emitExternalMentionStartAnalytics(
					$messageDto,
					self::mapExternalMentionErrorStatus(null, true),
				);

				return AiRequestSubmissionResult::rejected($contextId, 'MONTHLY_POOL_LIMIT');
			}
			$reserved = $reservationResult === true;

			$reservationId = $messageDto->params[GroupRegenerationQuota::RESERVATION_DTO_PARAM] ?? null;
			$continuation = $this->readAnswerVersionContinuation($messageDto);
			$submissionStarted = false;
			$previousBeforeQueuePost = $this->beforeQueuePost;
			$this->beforeQueuePost = is_string($reservationId) || $continuation !== null
				? function () use ($reservationId, $continuation, $messageDto, $contextId, &$submissionStarted): void {
					if (is_string($reservationId)
						&& !$this->getGroupRegenerationQuota()->markSubmissionStarted($reservationId, $contextId))
					{
						throw new RuntimeException('Group regeneration reservation was lost before submission');
					}
					if ($continuation !== null && !$this->getAnswerVersionService()->markContinuationSubmissionStarted(
						$messageDto->chatId, $messageDto->id, $continuation['id'], $contextId,
					))
					{
						throw new RuntimeException('Answer version continuation was lost before submission');
					}
					$submissionStarted = true;
				}
				: null;

			try
			{
				$response = $this->postQuery($requestUrl, $params, $forceAgentMode, $usage->userId, $usage->feature);
			}
			catch (\Throwable $exception)
			{
				$isPreSubmissionFailure = (is_string($reservationId) || $continuation !== null) && !$submissionStarted;
				$errorCode = $isPreSubmissionFailure ? 'PRE_SUBMISSION' : 'NETWORK';
				$this->reportSubmissionError(
					$errorCode,
					sprintf(
						"AiClient can't %s request outcome. Author ID: %s, Message ID: %s, URL: %s. Error: %s",
						$isPreSubmissionFailure ? 'start' : 'confirm',
						$messageDto->authorId,
						$messageDto->id,
						$requestUrl,
						$exception->getMessage(),
					),
					$messageDto,
				);

				return $isPreSubmissionFailure
					? AiRequestSubmissionResult::rejected($contextId, $errorCode)
					: AiRequestSubmissionResult::unknown($contextId, $errorCode);
			}
			finally
			{
				$this->beforeQueuePost = $previousBeforeQueuePost;
			}

			if ($this->isExternalMentionAnalyticsTurn($messageDto))
			{
				self::emitExternalMentionSubmissionAnalytics($this->messageParamsRepository, $messageDto->id, $response);
			}

			if ($response['body'] === false || !empty($response['errors']))
			{
				$errorMessage = current($response['errors']) ?? 'Unable to send message';
				$this->reportSubmissionError(
					'NETWORK',
					sprintf(
						"AiClient can't send user's message. Author ID: %s, Message ID: %s, URL: %s. Error: %s",
						$messageDto->authorId,
						$messageDto->id,
						$requestUrl,
						$errorMessage,
					),
					$messageDto,
				);

				return AiRequestSubmissionResult::unknown($contextId, 'NETWORK');
			}
			$statusCode = $response['status'];

			if ($statusCode !== self::HTTP_CODE_OK)
			{
				$this->reportSubmissionError(
					"NETWORK_{$statusCode}",
					sprintf(
						"AiClient can't send user's message. Author ID: %s, Message ID: %s, URL: %s. Status: %s",
						$messageDto->authorId,
						$messageDto->id,
						$requestUrl,
						$statusCode,
					),
					$messageDto,
				);

				// 4xx is the receiver refusing the payload itself, so a retry would be refused too.
				return $statusCode >= 400 && $statusCode < 500
					? AiRequestSubmissionResult::rejected($contextId, "HTTP_{$statusCode}")
					: AiRequestSubmissionResult::unknown($contextId, "HTTP_{$statusCode}");
			}
			$httpAccepted = true;

			try
			{
				$this->getAnalyticsService()->sendSuccessQueryEvent($this->getChatAnalytics($messageDto), $messageDto);
			}
			catch (\Throwable)
			{
				// The HTTP 200 response already proves acceptance; telemetry cannot change the outcome.
			}

			return AiRequestSubmissionResult::accepted($contextId);
		}
		finally
		{
			if ($reserved && !$httpAccepted)
			{
				$this->aiLimitPolicyService->releaseSharedMonthly($messageDto->authorId, 1);
			}
		}
	}

	private function reportSubmissionError(
		string $errorCode,
		string $logMessage,
		MessageDto $messageDto,
	): void
	{
		try
		{
			$this->getTracedLogger()->error($logMessage);
		}
		catch (\Throwable)
		{
		}

		try
		{
			$this->getAnalyticsService()->sendQueryErrorEvent($errorCode, $this->getChatAnalytics($messageDto));
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * The single point where a submission learns what it is charged as and to whom. A repeat carries
	 * the attribution of the turn it was made from, so the source is read back from the message
	 * instead of being recomputed from the current chat mode.
	 *
	 * Never throws. Attribution is information about the request, not a condition of it - the same
	 * rule {@see \Bitrix\AI\Service\RequestContext\ContextHeaders} holds one layer down - so a
	 * snapshot that cannot be trusted is treated as a snapshot that is not there: the turn is
	 * charged by the message itself, the way every turn was charged before snapshots existed.
	 */
	private function resolveUsageAttribution(MessageDto $messageDto, bool $forceAgentMode): UsageAttributionDto
	{
		$launchSource = Enum\LaunchSource::fromParams($messageDto->params);
		$userId = $messageDto->authorId;

		try
		{
			$state = $this->readRepeatUsageState($messageDto->id);
			if ($state->hasTrustedRepeatMarker !== ($state->context !== null))
			{
				throw new \UnexpectedValueException('Repeat usage marker and context do not match');
			}

			if ($state->hasTrustedRepeatMarker)
			{
				$launchSource = $state->context->launchSource;
				$userId = $state->context->userId;
			}
		}
		catch (\Throwable $exception)
		{
			$this->getTracedLogger()->warning(
				'Repeat usage snapshot is unreadable, charging the turn as if it had none',
				[
					'messageId' => $messageDto->id,
					'chatId' => $messageDto->chatId,
					'error' => $exception::class . ': ' . $exception->getMessage(),
				],
			);
		}

		if ($launchSource !== Enum\LaunchSource::Mention)
		{
			return new UsageAttributionDto(
				$forceAgentMode ? self::FEATURE_COPILOT_AGENT : self::FEATURE_COPILOT,
				$userId,
			);
		}

		if ($userId <= 0)
		{
			// The feature stays, only the signed subject is lost: mislabelling the turn as chat
			// would hide the mention from the usage report entirely.
			$this->getTracedLogger()->warning(
				'Mention usage without user',
				[
					'messageId' => $messageDto->id,
					'chatId' => $messageDto->chatId,
				],
			);
		}

		return new UsageAttributionDto(self::FEATURE_MENTION, $userId);
	}

	/** @internal protected only as a test seam (tests supply the stored repeat state); not a stable override point. */
	protected function readRepeatUsageState(int $messageId): RepeatUsageStateDto
	{
		return ImBot::readRepeatUsageState($messageId);
	}

	protected function postQuery(
		string $requestUrl,
		array $params,
		bool $isAgentMode = false,
		?int $userId = null,
		?string $feature = null,
	): array
	{
		$http = $this->createHttpClient();
		$http->setHeader('Content-Type', 'application/json');
		BasicAuthToken::addHeaderIfAvailable($http);
		$serviceClass = RequestContext\ContextHeaders::applyTo(
			$http,
			$isAgentMode ? RequestContext\CallType::Agent : RequestContext\CallType::Interactive,
			$feature ?? ($isAgentMode ? self::FEATURE_COPILOT_AGENT : self::FEATURE_COPILOT),
			$userId,
		);
		if ($serviceClass->priority !== null)
		{
			// The class is not recomputed: the signed string and the applied number come from
			// one computation. No number configured — no field, because an empty field reads
			// as zero, and zero is the top class on the receiver.
			$params['priority'] = $serviceClass->priority;
		}

		$body = $this->beforeQueuePost !== null
			? json_encode($params, JSON_THROW_ON_ERROR)
			: json_encode($params);
		if ($this->beforeQueuePost !== null)
		{
			($this->beforeQueuePost)();
		}
		$body = $http->post($requestUrl, $body);

		$status = $body === false ? null : $http->getStatus();
		$receiverStatus = RequestContext\ReceiverStatus::fromHttpStatus($status);
		if ($status !== null && !$receiverStatus->isAccepted())
		{
			RequestContext\ContextHeaders::log(
				$receiverStatus->getLogLevel(),
				'copilot request not accepted: ' . $receiverStatus->getReason(),
				['status' => $status],
			);
		}

		return [
			'body' => $body,
			'status' => $status,
			'errors' => $http->getError(),
		];
	}

	/** @internal protected only as a test seam (tests capture the request); not a stable override point. */
	protected function createHttpClient(): HttpClient
	{
		return new HttpClient();
	}

	private function sendLimitExceededError(MessageDto $messageDto, bool $isInline, ?int $senderBotId): bool
	{
		$isSupportAvailable = $this->isSupportAvailable($messageDto->authorId);
		$showSupportButton = false;
		$messageReplacements = [];
		$messageReplacements['#COPILOT_NAME#'] = (new CopilotNameService())->getCopilotName();
		$isBitrixGptV2Available = Feature::getInstance()->isBitrixGptV2Available();
		$isNewPolicyMode = in_array(
			$this->aiLimitPolicyService->getMode(),
			[
				AiLimitPolicyService::MODE_UNLIMITED,
				AiLimitPolicyService::MODE_MONTHLY_POOL,
				AiLimitPolicyService::MODE_DAILY_ONLY,
			],
			true,
		);
		$isBaasLimit = !$isNewPolicyMode
			&& $isBitrixGptV2Available
			&& $this->queryLimiter->isBaasAvailable();
		if ($isBaasLimit && !$this->queryLimiter->isBaasHasActivePackage())
		{
			if ($this->queryLimiter->isMarketAvailable())
			{
				$errorMessage = (!PortalDetails::isBox() && PortalDetails::getPortalZone() === 'ru')
					? Enum\ErrorMessage::QueryLimitExceededBaasMarketRu
					: Enum\ErrorMessage::QueryLimitExceededBaasMarket;
				$messageReplacements['#LINK#'] = '/online/?FEATURE_PROMOTER=limit_subscription_market_access_buy_marketplus';
			}
			else
			{
				$errorMessage = Enum\ErrorMessage::QueryLimitExceededBaas;
				$messageReplacements['#LINK#'] = '/online/?FEATURE_PROMOTER=limit_boost_copilot';
			}
		}
		else
		{
			$errorMessage
				= $isSupportAvailable
					? Enum\ErrorMessage::QueryLimitExceeded
					: Enum\ErrorMessage::QueryLimitExceededCallAdmin;
			$showSupportButton = $isSupportAvailable;
		}
		$limitMessageKey = $errorMessage->value;
		if (!$isBitrixGptV2Available)
		{
			// Non-v2 installations use the "Marta AI" brand, so hardcoded phrases
			// are used instead of variants containing #COPILOT_NAME#.
			$limitMessageKey = match ($errorMessage)
			{
				Enum\ErrorMessage::QueryLimitExceeded => 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_MSGVER_1',
				Enum\ErrorMessage::QueryLimitExceededCallAdmin => 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_CALL_ADMIN',
				default => $errorMessage->value,
			};
		}
		$westLimitMessage = $this->getWestLimitUpsell()->resolveLimitMessage(
			$errorMessage,
			$messageReplacements,
			$isBaasLimit,
		);
		$errorText = $westLimitMessage?->text ?? Loc::getMessage($limitMessageKey, $messageReplacements);
		if ($westLimitMessage?->suppressSupportButton)
		{
			// Vibe+ purchase states lead to the tariff promoter, so the support button is dropped
			// to keep a single action per notification.
			$showSupportButton = false;
		}

		$limitMessage = new LimitErrorMessage(
			$errorText,
			$errorMessage->name,
			$messageDto->id,
			false,
			User::getUserLanguage(),
			$showSupportButton,
		);

		if ($isInline)
		{
			$limitMessage->setReplyId($messageDto->id);
		}

		$limitMessageId = $this->refuseStart($messageDto, $limitMessage, $senderBotId);
		if ($limitMessageId > 0 && $westLimitMessage?->sliderCode !== null)
		{
			try
			{
				$this->sendFeaturePromoterEvent(
					$messageDto->authorId,
					$westLimitMessage->sliderCode,
					$messageDto->id,
				);
			}
			catch (\Throwable)
			{
				// The message and its fallback link are already delivered; Pull is best-effort.
			}
		}
		$chatAnalytics = $this->getChatAnalytics($messageDto);
		$this->getAnalyticsService()->sendQueryErrorEvent($errorMessage->name, $chatAnalytics);

		return false;
	}

	protected function makeRequestParams(
		MessageDto $messageDto,
		string $contextId,
		bool $forceAgentMode = false,
		bool $generationControlEnabled = false,
	): array
	{
		$traceIdProvider = $this->getTraceIdProvider($contextId);
		$tokenManager = $this->getTokenManager();
		$callbackUrls = $this->withRequestId(
			$this->getCallbackUrls($generationControlEnabled),
			$contextId,
		);

		$martaBody = $this->getQueryParameters(
			$messageDto,
			$contextId,
			$this->turnOrigin,
			$generationControlEnabled,
		);
		$martaBody['featureFlags'] = $this->getFeatureFlags();
		$this->analyticsContextId = $contextId;
		$this->chatAnalytics = $this->createChatAnalytics(['params' => $martaBody], $messageDto);
		if ($this->chatAnalytics !== null)
		{
			$this->getAnalyticsService()->saveChatAnalytics($messageDto->id, $messageDto->chatId, $this->chatAnalytics);
		}

		$requestSignerService = $this->getRequestSigner();
		$additionalHeaders = [
			$requestSignerService->getHeaderName() => $this->signRequestSubject(
				$requestSignerService,
				$messageDto->authorId,
				$this->chatAnalytics,
			),
			$traceIdProvider->getHeaderName() => $traceIdProvider->getTraceId(),
		];

		if ($forceAgentMode)
		{
			$additionalHeaders[self::ROUTE_MODE_HEADER] = self::ROUTE_MODE_AGENT;
		}

		$params = [
			'callbackUrl' => $callbackUrls['successCallback'],
			'errorCallbackUrl' => $callbackUrls['errorCallback'],
			'url' => $this->getRouterUrl(),
			'params' => $martaBody,
			'additionalHeaders' => $additionalHeaders,
			'authorization' => $tokenManager->getAuthorizationToken(),
		];

		return $params;
	}

	private function getChatAnalytics(MessageDto $messageDto): ?array
	{
		return $this->chatAnalytics ??= $this->createChatAnalytics([], $messageDto);
	}

	private function isExternalMentionAnalyticsTurn(MessageDto $messageDto): bool
	{
		return ($messageDto->params[self::EXTERNAL_MENTION_ANALYTICS_PARAM] ?? false) === true;
	}

	private function emitExternalMentionStartAnalytics(MessageDto $messageDto, string $status): void
	{
		if (!$this->isExternalMentionAnalyticsTurn($messageDto))
		{
			return;
		}

		self::emitExternalMentionAnalytics(
			$this->messageParamsRepository,
			$messageDto->id,
			'copilot_mention',
			$status,
		);
	}

	private function createChatAnalytics(array $params, MessageDto $messageDto): ?array
	{
		try
		{
			$analytics = $this->getAnalyticsService();
			$chatAnalytics = $analytics->createChatAnalytics($params, $messageDto);
			$contextId = ($messageDto->params['generationSource'] ?? null) === 'regenerate'
				? null : $this->analyticsContextId;

			return $analytics->resolveRequestChatAnalytics(
				$chatAnalytics, $messageDto->id, $messageDto->chatId, $messageDto->authorId,
				$contextId,
				resolveAgentMessageId: fn(): int => (int)(
					$this->sessionManager->getSessionData((string)$contextId)['agentMessageId'] ?? 0
				),
			);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function signRequestSubject(
		RequestSignerService $signer,
		int $userId,
		?array $chatAnalytics,
	): string
	{
		if ($chatAnalytics !== null)
		{
			try
			{
				return $signer->signSubject(
					$userId,
					[AnalyticsService::CHAT_ANALYTICS_PARAM => $chatAnalytics],
				);
			}
			catch (\Throwable)
			{
			}
		}

		return $signer->sign($userId);
	}

	private function shouldForceAgentMode(MessageDto $messageDto): bool
	{
		$params = $messageDto->params;
		$mcpAuthIds = $this->extractMcpAuthIds($messageDto);
		$forceSearchRequiresAgent = (($params['forceSearch'] ?? false) === true)
			&& !$this->isSimpleWebSearchEffective();

		return (($params['agentMode'] ?? false) === true)
			|| $forceSearchRequiresAgent
			|| !empty($params['startScenarioId'])
			|| !empty($params['triggerInfo'])
			|| !empty($params['requestTemplate'])
			|| (is_array($mcpAuthIds) && $mcpAuthIds !== [])
			|| $this->isStickyAgentChat($messageDto);
	}

	private function isStickyAgentChat(MessageDto $messageDto): bool
	{
		$isInline = Enum\ChatMode::fromParams($messageDto->params) === Enum\ChatMode::Inline;
		if ($isInline && !$this->isInlineRouterStickyEnabled())
		{
			return false;
		}

		return $this->getPersistedRouterMode($messageDto->chatId) === RouterMode::Orchestrated;
	}

	protected function isInlineRouterStickyEnabled(): bool
	{
		return Feature::getInstance()->isInlineRouterStickyEnabled();
	}

	protected function getPersistedRouterMode(int $chatId): RouterMode
	{
		return $this->routerModeRepository->get($chatId);
	}

	/**
	 * An undeclared origin is the safe default on purpose: a caller that does not say where the turn
	 * came from gets no surface in the body rather than the surface of whatever request carries it.
	 */
	private function getQueryParameters(
		MessageDto $messageDto,
		string $contextId,
		?SessionOriginDto $origin = null,
		bool $generationControlEnabled = false,
	): array
	{
		$messageContextDto = $this->getMessageContextDto($messageDto, $contextId);
		$signedContextId = $this->getRequestSigner()->signSessionId($contextId);

		$additionalEntities = Feature::getInstance()->isBitrixGptV2Available() ? [] : [ContextService::CRM];

		$context = $this->getContext($messageContextDto, $additionalEntities);

		$chatHistory = $context['chat_history'] ?? [];
		$userMessage = $this->extractUserMessage($chatHistory, $messageDto);
		$context['allowed_read_urls'] = $this->collectAllowedReadUrls($chatHistory, $messageDto);
		$simpleContext = $this->isSimpleContextAvailable()
			? $this->getContextProvider()->getSimpleContextForRequest($messageContextDto, $chatHistory)
			: null;
		$regenerate = ($messageDto->params['generationSource'] ?? null) === 'regenerate';
		$needsVersionPrompt = $regenerate
			? $this->getAnswerVersionService()->isVersionedMessage($messageDto->id)
			: ($this->readAnswerVersionContinuation($messageDto)['promptChoices'] ?? []) !== [];
		$snapshot = $needsVersionPrompt
			? $this->getAnswerVersionPromptContext()->getPromptSnapshot(
				$messageDto->chatId, $messageDto->authorId, $messageDto->id, $regenerate,
			)
			: null;
		if (($snapshot['choices'] ?? []) !== [] || ($snapshot['priorChoices'] ?? []) !== [])
		{
			$builder = $this->getAnswerVersionPromptBuilder();
			$lastKey = array_key_last($chatHistory);
			$lastItem = $lastKey === null ? null : $chatHistory[$lastKey];
			if (is_array($lastItem) && ($lastItem['role'] ?? null) === 'user'
				&& (int)($lastItem[self::TRIGGER_TAG] ?? 0) === $messageDto->id
				&& ($lastItem['content'] ?? null) === $userMessage)
			{
				$chatHistory[$lastKey]['content'] = $builder->decorate($lastItem['content'], $snapshot);
			}
			$userMessage = $builder->decorate($userMessage, $snapshot);
			if ($simpleContext !== null)
			{
				$simpleContext = $this->decorateSimpleAnswerVersionContext($simpleContext, $messageDto->id, $snapshot);
			}
		}
		$context['chat_history'] = $this->stripTransientHistoryMetadata($chatHistory);

		$result = [
			'url' => $this->getServiceUrl(),
			'persistentUserContextId' => (string)$messageDto->chatId,
			'contextId' => $signedContextId,
			'context' => $context,
			'definitions' => $this->getAvailableDefinitions($messageDto->authorId),
			'userMessage' => $userMessage,
			'pageContext' => $this->pageContextParser->parse($messageDto->params['pageContext'] ?? null),
			'startScenarioId' => $messageDto->params['startScenarioId'] ?? null,
			'triggerInfo' => $messageDto->params['triggerInfo'] ?? null,
			'generationSource' => $messageDto->params['generationSource'] ?? null,
			'requestTemplate' => $messageDto->params['requestTemplate'] ?? null,
			'basePortalUrl' => UrlManager::getInstance()->getHostUrl(),
			'portalEnv' => $this->getPortalEnv(),
			'dbName' => PortalDetails::getDbName(),
			...$this->withRequestId($this->getCallbackUrls($generationControlEnabled), $contextId),
		];
		if ($simpleContext !== null)
		{
			$result['simpleContext'] = $simpleContext;
		}

		$result['context']['user']['PLATFORM'] = $messageDto->params['userPlatform'] ?? Enum\UserPlatform::Web->value;
		$result['context']['user']['LANGUAGE_ID'] = User::getUserLanguage();
		$result['context']['chat_mode'] = Enum\ChatMode::fromParams($messageDto->params)->value;
		$result['context']['searchMode'] = $this->resolveSearchMode($messageDto)->value;

		$callContextResolver = $this->getCallContextResolver();
		// No key at all for a dimension nobody measured: the body must not claim an unknown fact.
		$chatType = $callContextResolver->resolveChatType($messageDto);
		if ($chatType !== null)
		{
			$result['context']['chatType'] = $chatType->value;
		}
		$chatSurface = $callContextResolver->resolveChatSurface($messageDto, $origin);
		if ($chatSurface !== null)
		{
			$result['context']['chatSurface'] = $chatSurface->value;
		}

		$result['chat_id'] = $messageDto->chatId;
		$result['disk_folder_id'] = $this->resolveDiskFolderId($messageDto->chatId);
		$result['attachments'] = $messageDto->attachments;

		return $result;
	}

	private function decorateSimpleAnswerVersionContext(array $context, int $triggerId, array $snapshot): array
	{
		$messages = $context['messages'] ?? null;
		$currentKeys = is_array($messages) ? array_keys(array_filter($messages,
			static fn(mixed $item): bool => is_array($item) && ($item['relation'] ?? null) === 'current')) : [];
		$currentKey = count($currentKeys) === 1 ? $currentKeys[0] : null;
		$current = $currentKey === null ? null : $messages[$currentKey];
		if (!is_array($messages) || !array_is_list($messages) || $currentKey === null
			|| $currentKey !== array_key_last($messages) || ($current['role'] ?? null) !== 'user'
			|| ($current['messageId'] ?? null) !== $triggerId || ($context['triggerMessageId'] ?? null) !== $triggerId
			|| !is_string($current['content'] ?? null))
		{
			throw new \UnexpectedValueException('ANSWER_VERSION_SIMPLE_CONTEXT_INVALID', 422);
		}
		$context['messages'][$currentKey]['content'] = $this->getAnswerVersionPromptBuilder()->decorate(
			$current['content'], $snapshot,
		);

		return $context;
	}

	/**
	 * Send a user feedback score (like/dislike of a traced BitrixGPT answer) to Marta.
	 * Called from a background job (see MessageVoteScoreService); timeouts are short
	 * so the worker never hangs when Marta is unresponsive.
	 *
	 * @return bool True on success (HTTP 200/202), false on any failure
	 */
	public function sendFeedback(FeedbackScoreDto $dto): bool
	{
		return $this->sendFeedbackWithDeliveryStatus($dto) === true;
	}

	/** True means accepted, false means rejected by Marta, null means that delivery is uncertain. */
	public function sendFeedbackWithDeliveryStatus(FeedbackScoreDto $dto, ?string $portalBaseUrl = null): ?bool
	{
		return $this->postFeedbackPayload(
			$this->getFeedbackUrl(),
			$dto->toArray(),
			$dto->userId,
			'feedback score',
			0,
			self::FEEDBACK_HTTP_TIMEOUT,
			true,
			$portalBaseUrl,
		);
	}

	/** True means accepted, false means rejected by Marta, null means that delivery is uncertain. */
	public function removeFeedback(
		string $traceId,
		int $messageId,
		int $userId,
		?string $expectedScoreTimestamp = null,
		?string $portalBaseUrl = null,
	): ?bool
	{
		$payload = $this->buildFeedbackIdentityPayload($traceId, $messageId, $userId);
		$payload['expected_score_timestamp'] = $expectedScoreTimestamp;

		return $this->postFeedbackPayload(
			url: $this->buildServiceEndpointUrl(self::FEEDBACK_REMOVE_ENDPOINT),
			payload: $payload,
			userId: $userId,
			logSubject: 'feedback removal',
			timeout: self::FEEDBACK_HTTP_TIMEOUT,
			distinguishTransportFailure: true,
			portalBaseUrl: $portalBaseUrl,
		);
	}

	public function getFeedbackState(
		string $traceId,
		int $messageId,
		int $userId,
		?string $portalBaseUrl = null,
	): ?array
	{
		$http = $this->createFeedbackHttpClient();
		$this->configureFeedbackHttpClient($http, $userId, $portalBaseUrl);
		$response = $http->post(
			$this->buildServiceEndpointUrl(self::FEEDBACK_STATE_ENDPOINT),
			json_encode($this->buildFeedbackIdentityPayload($traceId, $messageId, $userId)),
		);
		if ($response === false || $http->getStatus() !== self::HTTP_CODE_OK)
		{
			return null;
		}
		$decoded = json_decode($response, true);
		return is_array($decoded) && ($decoded['status'] ?? null) === 'ok' && is_array($decoded['scores'] ?? null)
			? $decoded['scores']
			: null
		;
	}

	/**
	 * @param list<array{traceId: string, messageId: int, userId: int, portalBaseUrl: string}> $requests
	 * @return list<?array>
	 */
	public function getFeedbackStates(array $requests): array
	{
		$http = $this->createFeedbackHttpClient();
		$promises = [];
		$results = [];
		foreach ($requests as $index => $request)
		{
			try
			{
				$headers = $this->configureFeedbackHttpClient($http, $request['userId'], $request['portalBaseUrl']);
				$promises[$index] = $http->sendAsyncRequest($this->buildFeedbackRequest(
					$this->buildServiceEndpointUrl(self::FEEDBACK_STATE_ENDPOINT),
					$this->buildFeedbackIdentityPayload(
						$request['traceId'],
						$request['messageId'],
						$request['userId'],
					),
					$headers,
				));
			}
			catch (\Throwable)
			{
				$results[$index] = null;
			}
		}

		foreach ($promises as $index => $promise)
		{
			try
			{
				$response = $promise->wait();
				$decoded = json_decode((string)$response->getBody(), true);
				$results[$index] = $response->getStatusCode() === self::HTTP_CODE_OK
					&& is_array($decoded)
					&& ($decoded['status'] ?? null) === 'ok'
					&& is_array($decoded['scores'] ?? null)
						? $decoded['scores']
						: null;
			}
			catch (\Throwable)
			{
				$results[$index] = null;
			}
		}
		ksort($results);

		return array_values($results);
	}

	/**
	 * @param list<array{
	 *     kind: 'write'|'delete',
	 *     userId: int,
	 *     portalBaseUrl: string,
	 *     dto?: FeedbackScoreDto,
	 *     traceId?: string,
	 *     messageId?: int,
	 *     expectedScoreTimestamp?: ?string
	 * }> $operations
	 * @return list<?bool>
	 */
	public function sendFeedbackOperations(array $operations): array
	{
		$http = $this->createFeedbackHttpClient();
		$promises = [];
		$results = [];
		foreach ($operations as $index => $operation)
		{
			try
			{
				$headers = $this->configureFeedbackHttpClient(
					$http,
					$operation['userId'],
					$operation['portalBaseUrl'],
				);
				if ($operation['kind'] === 'write' && isset($operation['dto']))
				{
					$url = $this->getFeedbackUrl();
					$payload = $operation['dto']->toArray();
				}
				elseif ($operation['kind'] === 'delete')
				{
					$url = $this->buildServiceEndpointUrl(self::FEEDBACK_REMOVE_ENDPOINT);
					$payload = $this->buildFeedbackIdentityPayload(
						$operation['traceId'],
						$operation['messageId'],
						$operation['userId'],
					);
					$payload['expected_score_timestamp'] = $operation['expectedScoreTimestamp'] ?? null;
				}
				else
				{
					$results[$index] = false;
					continue;
				}
				$promises[$index] = $http->sendAsyncRequest($this->buildFeedbackRequest($url, $payload, $headers));
			}
			catch (\Throwable)
			{
				$results[$index] = null;
			}
		}

		foreach ($promises as $index => $promise)
		{
			try
			{
				$statusCode = $promise->wait()->getStatusCode();
				$results[$index] = match (true)
				{
					in_array($statusCode, [self::HTTP_CODE_OK, self::HTTP_CODE_ACCEPTED], true) => true,
					$this->isDeliveryUncertain($statusCode) => null,
					default => false,
				};
			}
			catch (\Throwable)
			{
				$results[$index] = null;
			}
		}
		ksort($results);

		return array_values($results);
	}

	private function buildFeedbackIdentityPayload(string $traceId, int $messageId, int $userId): array
	{
		return [
			'trace_id' => $traceId,
			'score_id' => FeedbackScoreDto::scoreIdForVote($traceId, $messageId, $userId),
			'legacy_score_id' => FeedbackScoreDto::legacyScoreIdForVote($traceId, $messageId, $userId),
		];
	}

	private function configureFeedbackHttpClient(HttpClient $http, int $userId, ?string $portalBaseUrl): array
	{
		$requestSigner = $this->getRequestSigner();
		$traceIdProvider = $this->getTraceIdProvider(null);
		$headers = [
			'Content-Type' => 'application/json',
			$requestSigner->getHeaderName() => $requestSigner->sign($userId),
			$traceIdProvider->getHeaderName() => $traceIdProvider->getTraceId(),
			self::FEEDBACK_PORTAL_URL_HEADER => $portalBaseUrl ?: UrlManager::getInstance()->getHostUrl(),
		];
		$authorization = BasicAuthToken::getAuthorizationHeader();
		if ($authorization !== null)
		{
			$headers['Authorization'] = $authorization;
		}
		$http->setTimeout(self::FEEDBACK_HTTP_TIMEOUT);
		$http->setStreamTimeout(self::FEEDBACK_HTTP_TIMEOUT);
		$http->setRedirect(false);
		$http->setHeaders($headers);

		return $headers;
	}

	private function buildFeedbackRequest(string $url, array $payload, array $headers): Http\Request
	{
		$stream = fopen('php://temp', 'r+');
		fwrite($stream, (string)json_encode($payload));
		rewind($stream);

		return new Http\Request(
			Http\Method::POST,
			new Uri($url),
			$headers,
			body: new Http\Stream($stream),
		);
	}

	/**
	 * The feedback endpoint lives on the same Marta service that serves the chat
	 * endpoint, so its URL is built from the chat service URL base.
	 */
	protected function getFeedbackUrl(): string
	{
		return $this->buildServiceEndpointUrl(self::FEEDBACK_ENDPOINT);
	}

	/**
	 * Send a form feedback submission (structured form answers about a traced BitrixGPT answer) to Marta.
	 * Called from a background job (see FormFeedbackScoreService); timeouts are short
	 * so the worker never hangs when Marta is unresponsive.
	 *
	 * @return bool True on success (HTTP 200/202), false on any failure
	 */
	public function sendFormFeedback(FormFeedbackScoreDto $dto): bool
	{
		// Form values are user input: substitute invalid UTF-8 instead of letting json_encode() return false.
		return $this->postFeedbackPayload(
			$this->getFormFeedbackUrl(),
			$dto->toArray(),
			$dto->userId,
			'form feedback',
			JSON_INVALID_UTF8_SUBSTITUTE,
			self::FORM_FEEDBACK_HTTP_TIMEOUT,
		) === true;
	}

	/**
	 * The form feedback endpoint lives on the same Marta service that serves the chat
	 * endpoint, so its URL is built from the chat service URL base.
	 */
	protected function getFormFeedbackUrl(): string
	{
		return $this->buildServiceEndpointUrl(self::FORM_FEEDBACK_ENDPOINT);
	}

	/**
	 * Builds a sibling endpoint of the chat service URL: the trailing /chat is replaced
	 * with the endpoint, so a service proxied under a path prefix keeps that prefix.
	 * A service URL that does not end with /chat carries no known base, so the endpoint
	 * falls back to the authority root.
	 */
	private function buildServiceEndpointUrl(string $endpoint): string
	{
		$serviceUrl = $this->getServiceUrl();
		if ($serviceUrl === '')
		{
			// The HTTP call then fails and the caller reports the feedback as not delivered.
			return '';
		}

		$uri = new Uri($serviceUrl);
		$path = rtrim($uri->getPath(), '/');

		$base = str_ends_with($path, self::CHAT_ENDPOINT)
			? substr($path, 0, -strlen(self::CHAT_ENDPOINT))
			: '';

		return $uri->getScheme() . '://' . $uri->getAuthority() . $base . $endpoint;
	}

	/**
	 * Shared transport for both feedback endpoints: a short-timeout signed POST
	 * with the common success criteria (HTTP 200/202) and error logging.
	 */
	private function postFeedbackPayload(
		string $url,
		array $payload,
		int $userId,
		string $logSubject,
		int $jsonFlags = 0,
		int $timeout = self::FEEDBACK_HTTP_TIMEOUT,
		bool $distinguishTransportFailure = false,
		?string $portalBaseUrl = null,
	): ?bool
	{
		$requestSigner = $this->getRequestSigner();
		$traceIdProvider = $this->getTraceIdProvider(null);

		$http = $this->createFeedbackHttpClient();
		$http->setTimeout($timeout);
		$http->setStreamTimeout($timeout);
		$http->setRedirect(false);
		$http->setHeader('Content-Type', 'application/json');
		$http->setHeader($requestSigner->getHeaderName(), $requestSigner->sign($userId));
		$http->setHeader($traceIdProvider->getHeaderName(), $traceIdProvider->getTraceId());
		$http->setHeader(
			self::FEEDBACK_PORTAL_URL_HEADER,
			$portalBaseUrl ?: UrlManager::getInstance()->getHostUrl(),
		);
		BasicAuthToken::addHeaderIfAvailable($http);

		if ($http->post($url, json_encode($payload, $jsonFlags)) === false)
		{
			$statusCode = $http->getStatus();
			$errorMessage = current($http->getError()) ?: 'Unable to send ' . $logSubject;
			$this->getTracedLogger()->error(sprintf(
				"AiClient can't send %s. User ID: %s, URL: %s. Error: %s",
				$logSubject,
				$userId,
				$url,
				$errorMessage,
			));

			return $distinguishTransportFailure && $this->isDeliveryUncertain($statusCode) ? null : false;
		}

		$statusCode = $http->getStatus();
		if ($statusCode !== self::HTTP_CODE_OK && $statusCode !== self::HTTP_CODE_ACCEPTED)
		{
			$this->getTracedLogger()->error(sprintf(
				'AiClient received non-success response on %s. User ID: %s, URL: %s. Status: %s',
				$logSubject,
				$userId,
				$url,
				$statusCode,
			));

			return $distinguishTransportFailure && $this->isDeliveryUncertain($statusCode) ? null : false;
		}

		return true;
	}

	/** @internal protected only as a test seam for the feedback transport. */
	protected function createFeedbackHttpClient(): HttpClient
	{
		return new HttpClient();
	}

	private function isDeliveryUncertain(int $statusCode): bool
	{
		return $statusCode === 0
			|| in_array($statusCode, [408, 425, 429], true)
			|| $statusCode >= 500
		;
	}

	private function extractUserMessage(array $chatHistory, MessageDto $messageDto): string
	{
		$lastItem = end($chatHistory);
		if (
			is_array($lastItem)
			&& ($lastItem['role'] ?? null) === 'user'
			&& (int)($lastItem[self::TRIGGER_TAG] ?? 0) === $messageDto->id
			&& ($lastItem['content'] ?? '') !== ''
		)
		{
			return (string)$lastItem['content'];
		}

		// Fallback only: the raw body never passed the mention decoder, so a [USER=…] literal here
		// would name a person none of the decoder's checks confirmed.
		return (new MessageTextConverter())->normalizeMessageText(
			(string)($messageDto->content ?? ''),
			decodeMentions: false,
		);
	}

	private function collectAllowedReadUrls(array $chatHistory, MessageDto $messageDto): array
	{
		$urls = [];
		foreach ($chatHistory as $item)
		{
			$urls = array_merge($urls, $item['__explicitUrls'] ?? [], $item['__sourceUrls'] ?? []);
		}
		$lastItem = end($chatHistory);
		if (
			!is_array($lastItem)
			|| ($lastItem['role'] ?? null) !== 'user'
			|| (int)($lastItem[self::TRIGGER_TAG] ?? 0) !== $messageDto->id
			|| ($lastItem['content'] ?? '') === ''
		)
		{
			// Only the fallback actually sent as userMessage; never scan augmented history content.
			$urls = array_merge($urls, ExplicitUrlExtractor::extract($this->extractUserMessage([], $messageDto)));
		}

		return array_values(array_unique($urls));
	}

	/** Drops internal history metadata before the payload leaves for Marta (Inv-8). */
	private function stripTransientHistoryMetadata(array $chatHistory): array
	{
		return array_map(
			static function (array $item): array {
				unset(
					$item[self::TRIGGER_TAG],
					$item[SimpleRuntimeConfig::LEGACY_SYSTEM_TYPE_TAG],
					$item['__explicitUrls'],
					$item['__sourceUrls'],
				);

				return $item;
			},
			$chatHistory,
		);
	}

	private function resolveDiskFolderId(int $chatId): ?int
	{
		if (!Loader::includeModule('im'))
		{
			return null;
		}

		try
		{
			// Lookup only, no creation: the folder is materialised lazily by Python
			// (im.disk.folder.get) when outbound files exist, so DISK_FOLDER_ID is not
			// populated on every message.
			$folderId = \Bitrix\Im\V2\Chat::getInstance($chatId)->getDiskFolderId();

			return $folderId ? (int)$folderId : null;
		}
		catch (\Throwable $e)
		{
			$this->getTracedLogger()->error(sprintf(
				'resolveDiskFolderId failed for chat %d: %s',
				$chatId,
				$e->getMessage(),
			));

			return null;
		}
	}

	protected function getServiceUrl(): string
	{
		//TODO: return to service_url after marta is updated
		if (Option::get('aiassistant', 'use_option_service_url', 'N') === 'Y')
		{
			$serviceUrl = (string)Option::get('aiassistant', 'service_url', '');
			if ($serviceUrl !== '')
			{
				return $serviceUrl;
			}
		}

		// No built-in address: a portal without the option configured has no Marta service.
		return '';
	}

	/**
	 * Adds the request id to every callback address.
	 *
	 * The receiver reads `rid` only from the callback URL and only as a query parameter, so
	 * a retry of the same request is recognised as a retry rather than as a second request.
	 * Every template already carries a query string, hence `&`.
	 *
	 * @param array $callbackUrls Addresses as built by getCallbackUrls().
	 * @param string $requestId Identity of the request; empty value is accepted by the receiver.
	 * @return array
	 */
	protected function withRequestId(array $callbackUrls, string $requestId): array
	{
		$suffix = '&rid=' . urlencode($requestId);

		return array_map(static fn(string $url): string => $url . $suffix, $callbackUrls);
	}

	protected function getCallbackUrls(bool $generationControlEnabled = false): array
	{
		$url = UrlManager::getInstance()->getHostUrl();

		$callbacks = [
			'successCallback' => $url . self::SUCCESS_CALLBACK_URL_TEMPLATE,
			'commandCallback' => $url . self::COMMAND_CALLBACK_URL_TEMPLATE,
			'errorCallback' => $url . self::ERROR_CALLBACK_URL_TEMPLATE,
		];

		// Optional in the wire contract: Marta polls for a stop only when the address is there, so a
		// portal without the flag keeps the request body it has today.
		if ($generationControlEnabled)
		{
			$callbacks['generationControlCallback'] = $url . self::GENERATION_CONTROL_CALLBACK_URL_TEMPLATE;
		}

		return $callbacks;
	}

	/** @internal protected only as a test seam (the callback test declares the flag); not a stable override point. */
	protected function isStopGenerationAvailableForUser(int $userId): bool
	{
		return Feature::getInstance()->isBitrixGptStopGenerationAvailableForUser($userId);
	}

	/** @internal compatibility seam for older tests/subclasses that do not name a turn initiator. */
	protected function isStopGenerationAvailable(): bool
	{
		return Feature::getInstance()->isBitrixGptStopGenerationAvailable();
	}

	protected function getGenerationStatePublisher(): CopilotGenerationStatePublisher
	{
		return ServiceLocator::getInstance()->get(CopilotGenerationStatePublisher::class);
	}

	private function getContext(MessageContextDto $messageContextDto, array $additionalEntities = []): array
	{
		$contextProvider = $this->getContextProvider();
		$contextProvider = $this->setContextDefaultKeys($contextProvider);
		if (!empty($additionalEntities))
		{
			$contextProvider = $this->getContextService()->addEntities($contextProvider, $additionalEntities);
		}

		return $contextProvider->getContextForRequest($messageContextDto);
	}

	protected function setContextDefaultKeys(ContextProvider $contextProvider): ContextProvider
	{
		return $contextProvider
			->setUserKeys(
				[
					'ID',
					'NAME',
					'LAST_NAME',
					'IS_ADMIN',
					'UF_DEPARTMENT',
				],
			)
			->setPortalKeys(
				[
					'PORTAL_TARIFF',
					'PORTAL_REGION',
					'PORTAL_PRODUCT_EDITION',
					'PORTAL_QUALIFICATION',
					'SEARCH_PROVIDER',
					'COPILOT_NAME',
				],
			)
			->setUserProfileKeys(
				[
					'USER_CAN_USE_SUPPORT',
				],
			)
		;
	}

	protected function getAvailableDefinitions(int $authorId): array
	{
		// agents and scenarios work with portal data a chat guest has no access to, so it gets none of
		// them; fail-closed, an undetermined user type is treated as a guest here
		if ($this->isChatGuest($authorId) !== false)
		{
			return [
				'agents' => new \stdClass(),
				'scenarios' => new \stdClass(),
			];
		}

		$definitionsProvider = $this->getDefinitionsProvider();

		return [
			'agents' => self::asJsonObject($definitionsProvider->getAgents($authorId)),
			'scenarios' => self::asJsonObject($definitionsProvider->getScenarios($authorId)),
		];
	}

	/**
	 * The service expects definition maps as JSON objects, and an empty PHP array encodes as [].
	 *
	 * @param array $definitions Definitions grouped by module.
	 * @return array|\stdClass
	 */
	private static function asJsonObject(array $definitions): array|\stdClass
	{
		return empty($definitions) ? new \stdClass() : $definitions;
	}

	protected function isChatGuest(int $userId): ?bool
	{
		return GuestUserHelper::isChatGuest($userId);
	}

	protected function getRouterUrl(): string
	{
		$routerUrl = (string)Option::get('aiassistant', 'semantic_router_url', '');

		return $routerUrl !== '' ? $routerUrl : $this->getServiceUrl();
	}

	protected function getQueueUrl(bool $isAgentMode = false): string
	{
		$endpoint = $isAgentMode ? self::AGENTS_QUEUE_ENDPOINT : self::QUEUE_ENDPOINT;

		if (PortalDetails::isBox())
		{
			return Config::getValue('queue_servers')['default'][0] . $endpoint;
		}

		$queueUrl = (string)Option::get('ai', 'queue_url', '');
		if ($queueUrl !== '')
		{
			return rtrim($queueUrl, '/') . $endpoint;
		}

		//TODO Перевести на внутренний АПИ модуля
		$clientRegion = PortalDetails::getPortalZone();
		$shardZone = Bitrix24::getShardZone();

		$provider = Provider::tryFrom(self::DEFAULT_PROVIDER);
		if ($provider === null)
		{
			throw new RuntimeException('Unknown provider ' . self::DEFAULT_PROVIDER);
		}

		$queueServer = (new QueueServerManager(
			RegionCategory::tryFromRegion($clientRegion, $shardZone),
			Config::getValue('queue_servers') ?? [],
		))->getQueueServer($provider);

		if ($queueServer === null)
		{
			throw new RuntimeException('Queue server is not configured');
		}

		return $queueServer . $endpoint;
	}

	protected function getContextProvider(): ContextProvider
	{
		return ServiceLocator::getInstance()->get(ContextProvider::class);
	}

	private function getRequestSigner(): RequestSignerService
	{
		return ServiceLocator::getInstance()->get(RequestSignerService::class);
	}

	protected function getCallContextResolver(): CallContextResolver
	{
		return ServiceLocator::getInstance()->get(CallContextResolver::class);
	}

	protected function getTraceIdProvider(?string $traceId): TraceIdProvider
	{
		return new TraceIdProvider($traceId);
	}

	protected function getDefinitionsProvider(): DefinitionProvider
	{
		return ServiceLocator::getInstance()->get(DefinitionProvider::class);
	}

	protected function getContextService(): ContextService
	{
		return ServiceLocator::getInstance()->get(ContextService::class);
	}

	protected function getTokenManager(): TokenManager
	{
		return ServiceLocator::getInstance()->get(TokenManager::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	private function getMessageContextDto(MessageDto $messageDto, string $contextId): MessageContextDto
	{
		return new MessageContextDto(
			userId: $messageDto->authorId,
			chatId: $messageDto->chatId,
			mcpAuthIds: $this->extractMcpAuthIds($messageDto) ?? [],
			beforeMessageId: $messageDto->id,
			senderBotId: isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null,
		);
	}

	/**
	 * @return list<int>|null Null means that the internal plural contract is malformed.
	 */
	private function extractMcpAuthIds(MessageDto $messageDto): ?array
	{
		if (array_key_exists('mcpAuthIds', $messageDto->params))
		{
			$authIds = $messageDto->params['mcpAuthIds'];
			if (
				!is_array($authIds)
				|| !array_is_list($authIds)
				|| count($authIds) > McpSelectionContract::MAX_AUTH_IDS
			)
			{
				return null;
			}

			foreach ($authIds as $authId)
			{
				if (!is_int($authId) || $authId <= 0)
				{
					return null;
				}
			}

			return $authIds;
		}

		$authId = $messageDto->params['mcpAuthId'] ?? null;

		return is_numeric($authId) && (int)$authId > 0 ? [(int)$authId] : [];
	}

	/**
	 * @param list<int> $mcpAuthIds
	 * @return array{mcpAuthId: int, reason: string}|null
	 */
	protected function getMcpSelectionUnavailable(int $userId, array $mcpAuthIds): ?array
	{
		return ServiceLocator::getInstance()
			->get(MessageMcpSelectionValidator::class)
			->getFirstUnavailable($userId, $mcpAuthIds)
		;
	}

	protected function getAnalyticsService(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}

	protected function getWestLimitUpsell(): WestLimitUpsell
	{
		return new WestLimitUpsell();
	}

	protected function sendFeaturePromoterEvent(int $userId, string $sliderCode, int $requestMessageId): void
	{
		Event::add($userId, [
			'module_id' => 'aiassistant',
			'command' => 'showFeaturePromoter',
			'params' => [
				'sliderCode' => $sliderCode,
				'requestMessageId' => $requestMessageId,
			],
		]);
	}

	protected function isSupportAvailable(int $userId): bool
	{
		return User::supportIsAvailable($userId);
	}

	private function getFeatureFlags(): array
	{
		$skills = $this->getSkillsResolver()->resolve();

		$flags = [
			'contextual_suggestions' => Feature::getInstance()->isContextualSuggestsEnabled(),
			'aiassistantMode' => Feature::getInstance()->isBitrixGptV2Available() ? 'bitrixgpt' : 'marta',
			'webSearch' => SkillsResolver::hasSkill($skills, 'web-search'),
			'skills' => SkillsResolver::toWireFormat($skills),
			'inlineCitations' => true,
			'imageGeneration' => Feature::getInstance()->isImageGenerationEnabled(),
		];

		if ($this->isSimpleAgenticRuntimeEnabled())
		{
			$flags['simpleAgenticRuntime'] = true;
			$flags['simpleWebSearch'] = $this->isSimpleWebSearchEffective();
			$flags['simpleNativeImages'] = $this->isSimpleNativeImagesEffective();
		}

		return $flags;
	}

	protected function getSkillsResolver(): SkillsResolver
	{
		return ServiceLocator::getInstance()->get(SkillsResolver::class);
	}

	private function resolveSearchMode(MessageDto $messageDto): Enum\WebSearchMode
	{
		if (!$this->isWebSearchAvailable())
		{
			return Enum\WebSearchMode::Off;
		}

		$forcedByClient = isset($messageDto->params['forceSearch']) && ($messageDto->params['forceSearch'] === true);

		return $forcedByClient ? Enum\WebSearchMode::Force : Enum\WebSearchMode::Auto;
	}

	protected function isWebSearchAvailable(): bool
	{
		if (!Feature::getInstance()->isWebSearchEnabled())
		{
			return false;
		}

		if (!Loader::includeModule('ai'))
		{
			return false;
		}

		$settings = AITuningManager::getTuningStorage();

		return (bool)($settings[WebSearchSettings::ITEM_CHAT] ?? WebSearchSettings::DEFAULT_ENABLED);
	}

	protected function isSimpleAgenticRuntimeEnabled(): bool
	{
		return Feature::getInstance()->isSimpleAgenticRuntimeEnabled();
	}

	protected function isSimpleContextAvailable(): bool
	{
		return Feature::getInstance()->isSimpleContextAvailable();
	}

	protected function isSimpleWebSearchEffective(): bool
	{
		return $this->isSimpleAgenticRuntimeEnabled()
			&& Feature::getInstance()->isSimpleChatWebSearchEnabled()
			&& (new \Bitrix\AiAssistant\External\AiNode\Service\WebSearchAvailabilityFactory())->isAvailable();
	}

	protected function isSimpleNativeImagesEffective(): bool
	{
		return $this->isSimpleAgenticRuntimeEnabled()
			&& Feature::getInstance()->isSimpleChatNativeImagesEnabled();
	}

	protected function getPortalEnv(): string
	{
		$customEnv = Option::get('aiassistant', 'portal_env');
		if ($customEnv !== '')
		{
			return $customEnv;
		}

		if (!Loader::includeModule('bitrix24'))
		{
			return self::PORTAL_ENV_B24_PROD;
		}

		if (CBitrix24::isEtalon())
		{
			return self::PORTAL_ENV_B24_ETALON;
		}

		if (CBitrix24::isStage())
		{
			return self::PORTAL_ENV_B24_STAGE;
		}

		return self::PORTAL_ENV_B24_PROD;
	}
}
