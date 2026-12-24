<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Analytics;

use Bitrix\AI\Facade\Portal;
use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsContext;
use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsLifecycle;
use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsService;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\VoiceTranscriptionStateDto;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\AiClient;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\Service\AuthorizationService;
use Bitrix\AiAssistant\Trigger\Service\Dto\WelcomeAnalyticsContextDto;
use Bitrix\Im\V2\Analytics\VoiceWidgetLabels;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\NullChat;
use Bitrix\Im\V2\Chat\Param\Params as ImChatParams;
use Bitrix\Im\V2\Integration\AI\RoleManager;
use Bitrix\Im\V2\Message\Params as ImMessageParams;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;

class AnalyticsService
{
	public const CHAT_ANALYTICS_PARAM = 'chatAnalytics';

	private const DEFAULT_TOOL = 'ai';
	private const DEFAULT_CATEGORY = 'chat_operations';
	private const MARTA_TOOL_CATEGORY = 'marta_tool';
	private const DEFAULT_SECTION = 'chat_tab';
	private const SEND_QUERY_EVENT = 'generate';
	private const GROUP_REGENERATION_LIMIT_EVENT = 'regenerate_limit';
	private const ANSWER_VERSION_EVENTS = [
		'start' => 'answer_version_start',
		'accepted' => 'answer_version_accepted',
		'refused' => 'answer_version_refused',
		'failed' => 'answer_version_failed',
		'stopped' => 'answer_version_stopped',
		'successfulV2' => 'answer_version_successful_v2',
		'activeDuplicate' => 'answer_version_active_duplicate',
	];
	private const ANSWER_VERSION_ATTEMPT_STATUSES = [
		'reserved',
		'submitting',
		'accepted',
		'unknown',
		'delivering',
		'success',
		'failed',
		'stopped',
	];
	private const DEFAULT_GENERATION_SOURCE = 'message';
	private const CHAT_TYPE_GENERAL = 'general';
	private const CHAT_TYPE_RIGHT = 'right';
	private const RECEIVED_RESULT_EVENT = 'received_result';
	private const TYPE_DEFAULT = 'default';
	private const STATUS_SUCCESS = 'success';
	private const STATUS_ERROR = 'error_';
	private const STATUS_SUPPORT_LINK = 'support_link';
	private const STATUS_COPILOT_LINK = 'copilot_link';
	private const PROVIDER_PARAMETER = 'provider_';
	private const CLICK_SUPPORT_EVENT = 'click_support';
	private const CLICK_COPILOT_EVENT = 'click_copilot';
	private const TOOL_CALL_START_EVENT = 'tool_call_start';
	private const TYPE_SUGGEST_TEXT = 'suggest_text=';
	private const SUGGEST_CLICK_EVENT = 'suggest_click';
	private const WELCOME_MESSAGE_SEND_EVENT = 'welcomeMessage_send';
	private const WELCOME_SUGGEST_CLICK_EVENT = 'suggests_click';
	private const FILE_PROMO_CHAT_TEMPLATE_ERROR_EVENT = 'filePromo_chatTemplate_error';
	private const FILE_PROMO_LEARN_MORE_CLICK_EVENT = 'filePromo_learnMore_click';
	private const FILE_PROMO_TYPE = 'file_onboarding';
	private const WELCOME_TYPE = 'welcome';
	private const STATUS_MESSAGE_SEND_ERROR = 'error_message_send';
	private const TRIGGER_CATEGORY = 'trigger_operations';
	private const TOOLTIP_BLOCKED_EVENT = 'tooltip_blocked';
	private const TOOLTIP_TYPE_GENERAL = 'general';
	private const REASON_TOOLTIP_COOLDOWN = 'R-BLOCK-002';
	private const TOGGLE_ON = 'on';
	private const TOGGLE_OFF = 'off';
	private const SECTION_UNKNOWN = 'unknown';
	private const FILE_PROMO_SECTIONS = [
		'crm' => true,
		'tasks' => true,
		'calendar' => true,
		'marketplace' => true,
		'workgroups' => true,
		'bizproc' => true,
		'mail' => true,
		'sign' => true,
		'unknown' => true,
	];
	private const TRUTHY_VALUES = ['1', 'y', 'yes', 'true', 'on'];
	private const MCP_AUTH_IDS_KEY = 'mcpAuthIds';
	private const MCP_AUTH_ID_KEYS = ['mcpAuthId', 'AI_ASSISTANT_MCP_AUTH_ID', 'COPILOT_MCP_AUTH_ID'];
	private const FORCE_SEARCH_KEYS = ['forceSearch', 'webSearch', 'COPILOT_FORCE_SEARCH'];
	private const REASONING_KEYS = ['reasoning', 'reasoningMode', 'COPILOT_REASONING'];
	private const AGENT_MODE_KEYS = ['agentMode', 'COPILOT_AGENT_MODE'];
	private const LEGACY_CHAT_PROPERTY_KEYS = [
		'webSearch' => 'web_search',
		'agentMode' => 'agent_mode',
		'roleMode' => 'role_mode',
		'chatType' => 'chat_type',
		'mcpCount' => 'mcp_count',
		'mcpServer' => 'mcp_server',
	];
	private const REQUIRED_CHAT_PROPERTY_KEYS = [
		'provider',
		'web_search',
		'agent_mode',
		'role_mode',
		'role',
		'reasoning',
		'chat_type',
		'mcp',
		'mcp_count',
	];
	private const TOGGLE_CHAT_PROPERTY_KEYS = [
		'web_search',
		'agent_mode',
		'role_mode',
		'reasoning',
		'mcp',
	];

	public function __construct(
		private readonly MessageParamsRepository $messageParamsRepository,
		private readonly TracedLogger $tracedLogger,
	)
	{
	}

	public function sendSuccessQueryEvent(?array $chatAnalytics, MessageDto $messageDto): void
	{
		try
		{
			$event = new AnalyticsEvent(self::SEND_QUERY_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event
				->setSection($this->getGenerateSection($messageDto))
				->setType(self::TYPE_DEFAULT)
				->setStatus(self::STATUS_SUCCESS)
				->setP1($this->getGenerationSource($messageDto))
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->applyVoiceWidgetSection($event, $chatAnalytics);
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendAnswerVersionEvent(?array $chatAnalytics, string $event, array $attemptContext): void
	{
		try
		{
			$eventName = self::ANSWER_VERSION_EVENTS[$event] ?? null;
			$triggerMessageId = $attemptContext['triggerMessageId'] ?? null;
			$attemptId = $attemptContext['attemptId'] ?? null;
			$attemptNumber = $attemptContext['attemptNumber'] ?? null;
			$attemptStatus = $attemptContext['attemptStatus'] ?? null;
			$hasVisibleResult = $attemptContext['hasVisibleResult'] ?? null;
			if (
				$eventName === null
				|| !is_int($triggerMessageId)
				|| $triggerMessageId <= 0
				|| !is_string($attemptId)
				|| preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $attemptId) !== 1
				|| !is_int($attemptNumber)
				|| $attemptNumber <= 0
				|| !in_array($attemptStatus, self::ANSWER_VERSION_ATTEMPT_STATUSES, true)
				|| !is_bool($hasVisibleResult)
			)
			{
				return;
			}

			$attemptProperties = Json::encode([
				'attemptId' => $attemptId,
				'attemptNumber' => $attemptNumber,
				'attemptStatus' => $attemptStatus,
				'hasVisibleResult' => $hasVisibleResult,
			]);
			$analyticsEvent = new AnalyticsEvent($eventName, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$analyticsEvent
				->setSection(self::DEFAULT_SECTION)
				->setType(self::TYPE_DEFAULT)
				->setStatus($attemptStatus)
				// Analytics p-fields allow at most one literal underscore, including inside JSON values.
				->setP1(str_replace('_', '\\u005f', $attemptProperties))
				->setP3('triggerMessageId_' . $triggerMessageId)
			;
			if (!$this->applyChatAnalytics($analyticsEvent, $chatAnalytics))
			{
				return;
			}

			$this->sendEvent($analyticsEvent);
		}
		catch (\Throwable)
		{
			// Telemetry must not change the result of a committed attempt or retry the AI request.
		}
	}

	/** The single accepted group repeat exhausts the source message's regeneration quota. */
	public function sendGroupRegenerationLimitEvent(
		?array $chatAnalytics,
		MessageDto $sourceMessage,
		int $answerMessageId,
	): void
	{
		if ($answerMessageId <= 0)
		{
			return;
		}

		try
		{
			$event = new AnalyticsEvent(
				self::GROUP_REGENERATION_LIMIT_EVENT,
				self::DEFAULT_TOOL,
				self::DEFAULT_CATEGORY,
			);
			$event
				->setSection($this->getGenerateSection($sourceMessage))
				->setStatus(self::STATUS_SUCCESS)
				->setP3('messageId_' . $answerMessageId)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->sendEvent($event);
		}
		catch (\Throwable)
		{
			// Telemetry cannot change an already accepted regeneration.
		}
	}

	public function sendQueryErrorEvent(
		string $errorCode,
		?array $chatAnalytics,
	): void
	{
		try
		{
			$errorCode = $errorCode ?: 'unknown';
			$event = new AnalyticsEvent(self::SEND_QUERY_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event
				->setType(self::TYPE_DEFAULT)
				->setStatus(self::STATUS_ERROR . $errorCode)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->applyVoiceWidgetSection($event, $chatAnalytics);
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendReceivedResultEventWithSupportButton(?array $chatAnalytics): void
	{
		try
		{
			$event = new AnalyticsEvent(self::RECEIVED_RESULT_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event
				->setType(self::TYPE_DEFAULT)
				->setStatus(self::STATUS_SUPPORT_LINK)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->applyVoiceWidgetSection($event, $chatAnalytics);
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendReceivedResultSuccessEvent(?array $chatAnalytics): void
	{
		try
		{
			$event = new AnalyticsEvent(self::RECEIVED_RESULT_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event
				->setType(self::TYPE_DEFAULT)
				->setStatus(self::STATUS_SUCCESS)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->applyVoiceWidgetSection($event, $chatAnalytics);
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendReceivedResultErrorEvent(string $errorCode, ?array $chatAnalytics): void
	{
		try
		{
			$event = new AnalyticsEvent(self::RECEIVED_RESULT_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event
				->setType(self::TYPE_DEFAULT)
				->setStatus(self::STATUS_ERROR . $errorCode)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->applyVoiceWidgetSection($event, $chatAnalytics);
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendClickSupportEvent(?array $chatAnalytics): void
	{
		try
		{
			$event = new AnalyticsEvent(self::CLICK_SUPPORT_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event->setSection(self::DEFAULT_SECTION);
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendReceivedResultEventWithCopilotButton(?array $chatAnalytics): void
	{
		try
		{
			$event = new AnalyticsEvent(self::RECEIVED_RESULT_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event
				->setType(self::TYPE_DEFAULT)
				->setStatus(self::STATUS_COPILOT_LINK)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->applyVoiceWidgetSection($event, $chatAnalytics);
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendClickCopilotEvent(?array $chatAnalytics): void
	{
		try
		{
			$event = new AnalyticsEvent(self::CLICK_COPILOT_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event->setSection(self::DEFAULT_SECTION);
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendToolCallStartSuccessEvent(
		string $toolName,
		?array $chatAnalytics,
	): void
	{
		try
		{
			$event = new AnalyticsEvent(self::TOOL_CALL_START_EVENT, self::DEFAULT_TOOL, self::MARTA_TOOL_CATEGORY);
			$event
				->setType($toolName)
				->setStatus(self::STATUS_SUCCESS)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendToolCallStartErrorEvent(
		string $toolName,
		string $error,
		?array $chatAnalytics,
	): void
	{
		try
		{
			$event = new AnalyticsEvent(self::TOOL_CALL_START_EVENT, self::DEFAULT_TOOL, self::MARTA_TOOL_CATEGORY);
			$event
				->setType($toolName)
				->setStatus(self::STATUS_ERROR . $error)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendClickSuggestEvent(string $type, ?array $chatAnalytics): void
	{
		try
		{
			$event = new AnalyticsEvent(self::SUGGEST_CLICK_EVENT, self::DEFAULT_TOOL, self::DEFAULT_CATEGORY);
			$event
				->setType(self::TYPE_SUGGEST_TEXT . $type)
				->setStatus(self::STATUS_SUCCESS)
			;
			if (!$this->applyChatAnalytics($event, $chatAnalytics))
			{
				return;
			}
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function saveChatAnalytics(int $messageId, int $chatId, array $chatAnalytics): void
	{
		$chatAnalytics = $this->normalizeChatAnalytics($chatAnalytics);
		if ($messageId <= 0 || $chatId <= 0 || !$this->isValidChatAnalytics($chatAnalytics))
		{
			return;
		}

		try
		{
			$this->messageParamsRepository->setParam(
				$messageId,
				$chatId,
				self::CHAT_ANALYTICS_PARAM,
				$chatAnalytics,
			);
		}
		catch (\Throwable $e)
		{
			try
			{
				$this->tracedLogger->error(
					'Failed to save chat analytics for message {messageId}: {error}',
					[
						'messageId' => $messageId,
						'error' => $e->getMessage(),
					],
				);
			}
			catch (\Throwable)
			{
			}
		}
	}

	public function getChatAnalytics(int $messageId): ?array
	{
		if ($messageId <= 0)
		{
			return null;
		}

		try
		{
			return $this->getChatAnalyticsFromParams($this->messageParamsRepository->getMessageParams($messageId));
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function getChatAnalyticsFromParams(array $params): ?array
	{
		$value = $params[self::CHAT_ANALYTICS_PARAM] ?? null;
		if (!is_array($value))
		{
			return null;
		}
		$value = $this->normalizeChatAnalytics($value);

		return $this->isValidChatAnalytics($value) ? $value : null;
	}

	/** @param array<string, string> $suggestions */
	public function sendWelcomeMessageEvent(
		WelcomeAnalyticsContextDto $context,
		int $chatId,
		array $suggestions,
		bool $messageSent,
		int $userId,
	): void
	{
		try
		{
			$event = new AnalyticsEvent(
				self::WELCOME_MESSAGE_SEND_EVENT,
				self::DEFAULT_TOOL,
				self::DEFAULT_CATEGORY,
			);
			$event
				->setSection($context->section)
				->setStatus($messageSent ? self::STATUS_SUCCESS : self::STATUS_MESSAGE_SEND_ERROR)
				->setP1($this->encodeWelcomeJson((object)$suggestions))
				->setP4($this->encodeWelcomeJson($context->toAnalyticsContext()))
				->setP5("chatId_{$chatId}")
				->setUserId($userId)
			;

			$this->sendEvent($event);
		}
		catch (\Throwable)
		{
		}
	}

	public function sendWelcomeSuggestClickEvent(
		WelcomeAnalyticsContextDto $context,
		int $chatId,
		string $suggestId,
		bool $messageSent,
		int $userId,
	): void
	{
		try
		{
			$event = new AnalyticsEvent(
				self::WELCOME_SUGGEST_CLICK_EVENT,
				self::DEFAULT_TOOL,
				self::DEFAULT_CATEGORY,
			);
			$event
				->setSection($context->section)
				->setType(self::WELCOME_TYPE)
				->setStatus($messageSent ? self::STATUS_SUCCESS : self::STATUS_MESSAGE_SEND_ERROR)
				->setP1($suggestId)
				->setP4($this->encodeWelcomeJson($context->toAnalyticsContext()))
				->setP5("chatId_{$chatId}")
				->setUserId($userId)
			;

			$this->sendEvent($event);
		}
		catch (\Throwable)
		{
		}
	}

	public function sendFileLaunchBannerChatTemplateErrorEvent(
		int $userId,
		string $sourceSection,
		string $errorCode,
	): void
	{
		try
		{
			$event = new AnalyticsEvent(
				self::FILE_PROMO_CHAT_TEMPLATE_ERROR_EVENT,
				self::DEFAULT_TOOL,
				self::TRIGGER_CATEGORY,
			);
			$event
				->setSection($this->normalizeFilePromoSection($sourceSection))
				->setType(self::FILE_PROMO_TYPE)
				->setStatus(self::STATUS_ERROR . $this->normalizeAnalyticsCode($errorCode))
				->setUserId($userId)
			;

			$this->sendEvent($event);
		}
		catch (\Throwable)
		{
		}
	}

	public function sendFileLaunchBannerLearnMoreClickEvent(
		int $userId,
		string $sourceSection,
		bool $chatCreated,
		bool $templateAnswerSent,
		?string $errorCode = null,
	): void
	{
		try
		{
			$event = new AnalyticsEvent(
				self::FILE_PROMO_LEARN_MORE_CLICK_EVENT,
				self::DEFAULT_TOOL,
				self::TRIGGER_CATEGORY,
			);
			$event
				->setSection($this->normalizeFilePromoSection($sourceSection))
				->setType(self::FILE_PROMO_TYPE)
				->setStatus($errorCode === null ? self::STATUS_SUCCESS : self::STATUS_ERROR . $this->normalizeAnalyticsCode($errorCode))
				->setP2($chatCreated ? 'chatCreated_Y' : 'chatCreated_N')
				->setP3($templateAnswerSent ? 'templateAnswerSent_Y' : 'templateAnswerSent_N')
				->setUserId($userId)
			;

			$this->sendEvent($event);
		}
		catch (\Throwable)
		{
		}
	}

	public function sendRemoteMcpCallSuccessEvent(string $toolName, int $userId): void
	{
		try
		{
			$event = new AnalyticsEvent('mcp_call', 'mcp_remote', 'mcp_operations');

			$event
				->setType($toolName)
				->setStatus(self::STATUS_SUCCESS)
				->setUserId($userId)
			;
			$this->sendEvent($event);
		}
		catch (\Throwable)
		{
		}
	}

	private function encodeWelcomeJson(mixed $value): string
	{
		// AnalyticsEvent accepts no more than one literal underscore in p1-p5.
		// JSON unicode escapes preserve the required snake_case keys after parsing.
		return str_replace('_', '\u005f', Json::encode($value));
	}

	private function normalizeFilePromoSection(string $sourceSection): string
	{
		$sourceSection = strtolower(trim($sourceSection));

		return isset(self::FILE_PROMO_SECTIONS[$sourceSection]) ? $sourceSection : self::SECTION_UNKNOWN;
	}

	private function normalizeAnalyticsCode(string $code): string
	{
		$code = strtolower(trim($code));
		$code = preg_replace('/[^a-z0-9_]+/', '_', $code) ?? '';
		$code = trim($code, '_');

		return $code !== '' ? $code : self::SECTION_UNKNOWN;
	}

	public function sendRemoteMcpCallErrorEvent(string $toolName, string $error, int $userId): void
	{
		try
		{
			$event = new AnalyticsEvent('mcp_call', 'mcp_remote', 'mcp_operations');

			$event
				->setType($toolName)
				->setStatus(self::STATUS_ERROR . $error)
				->setUserId($userId)
			;
			$this->sendEvent($event);
		}
		catch (\Throwable)
		{
		}
	}

	public function sendMartaQueryLimitEvent(string $limitPeriod, int $userId): void
	{
		try
		{
			$this->sendEvent($this->buildMartaQueryLimitEvent($limitPeriod, $userId));
		}
		catch (\Throwable $e)
		{
		}
	}

	protected function buildMartaQueryLimitEvent(
		string $limitPeriod,
		int $userId,
		?bool $isWestZone = null,
		?bool $hasActiveVibePlusEdition = null,
	): AnalyticsEvent
	{
		$event = new AnalyticsEvent('limit_exceeded', self::DEFAULT_TOOL, 'limits');
		$event
			->setType('marta_limit')
			->setP1('moduleId_aiassistant')
			->setSection('limit-exceeded-' . $limitPeriod)
			->setUserId($userId)
		;

		$isWestZone ??= Portal::isWestZone();
		if ($isWestZone)
		{
			$hasActiveVibePlusEdition ??= Portal::hasActiveVibePlusEdition();
			$event->setP2('isVibe_' . ($hasActiveVibePlusEdition ? 'true' : 'false'));
		}

		return $event;
	}

	/**
	 * Reports that a trigger tooltip show was blocked.
	 * Tooltips have a single trigger kind, so `type` is always 'general'.
	 * c_section/c_sub_section describe where the event fired; the caller passes them when it can
	 * resolve them (e.g. from the page URL), otherwise the 'unknown' default is sent.
	 *
	 * @param int $userId User who initiated the operation.
	 * @param string $reason Block reason code (e.g. R-BLOCK-003).
	 * @param string $triggerId Stable trigger code (BaseAction::getCode()) or hint id.
	 * @param string $section Module context where the event fired (crm/tasks/...), or 'unknown'.
	 * @param string $subSection In-module sub-section (deal/task_card/...), or 'unknown'.
	 */
	public function sendTooltipBlockedEvent(
		int $userId,
		string $reason,
		string $triggerId = '',
		string $section = 'unknown',
		string $subSection = 'unknown',
	): void
	{
		try
		{
			$event = new AnalyticsEvent(self::TOOLTIP_BLOCKED_EVENT, self::DEFAULT_TOOL, self::TRIGGER_CATEGORY);
			$event->setStatus(self::STATUS_SUCCESS);
			$event->setType(self::TOOLTIP_TYPE_GENERAL);
			$event->setSection($section);
			$event->setSubSection($subSection);

			if ($reason !== '')
			{
				$event->setP2($reason);
			}

			if ($triggerId !== '')
			{
				$event->setP1($triggerId);
			}

			$event->setUserId($userId);
			$this->sendEvent($event);
		}
		catch (\Throwable $e)
		{
		}
	}

	public function sendTooltipCooldownBlockedEvent(
		int $userId,
		string $section = 'unknown',
		string $subSection = 'unknown',
	): void
	{
		$this->sendTooltipBlockedEvent($userId, self::REASON_TOOLTIP_COOLDOWN, '', $section, $subSection);
	}

	/**
	 * Sends an event a feature of the module has composed itself - the survey of the agent feedback
	 * is the first of them.
	 *
	 * The composition stays with the feature, because only it knows what its funnel is made of; the
	 * sending stays here, because the tests of the module mock this class. A failure goes back to
	 * the feature: only it knows what the lost event was about and whom to tell.
	 */
	public function sendPreparedEvent(AnalyticsEvent $event): void
	{
		$this->sendEvent($event);
	}

	protected function sendEvent(AnalyticsEvent $event): void
	{
		$event->send();
	}

	private function applyChatAnalytics(AnalyticsEvent $event, ?array $chatAnalytics): bool
	{
		if ($chatAnalytics === null)
		{
			return false;
		}

		$chatAnalytics = $this->normalizeChatAnalytics($chatAnalytics);
		if (!$this->isValidChatAnalytics($chatAnalytics))
		{
			return false;
		}

		$event
			->setUserId((int)$chatAnalytics['userId'])
			->setP2('chatType_' . $chatAnalytics['chatType'])
			// Analytics p-fields allow at most one literal underscore.
			->setP4($this->encodeChatProperties($chatAnalytics['properties']))
			->setP5('chatId_' . $chatAnalytics['chatId'])
		;

		if (($chatAnalytics['properties']['requestSource'] ?? null) === VoiceAnalyticsService::REQUEST_SOURCE)
		{
			$event
				->setP3('messageId_' . $chatAnalytics[VoiceAnalyticsService::SOURCE_MESSAGE_ID_KEY])
				->setSection($chatAnalytics['section'] ?? self::SECTION_UNKNOWN)
			;
			if (isset($chatAnalytics['subSection']))
			{
				$event->setSubSection($chatAnalytics['subSection']);
			}
		}

		return true;
	}

	/**
	 * Requests and answers of the mobile voice widget are reported with the screen the widget was opened on;
	 * other chats keep the section of the event.
	 */
	private function applyVoiceWidgetSection(AnalyticsEvent $event, array $chatAnalytics): void
	{
		$section = $chatAnalytics['section'] ?? null;
		if (
			$section === null
			|| !$this->isVoiceWidgetSupported()
			|| ($chatAnalytics['properties']['origin'] ?? null) !== VoiceWidgetLabels::ORIGIN
			|| !VoiceWidgetLabels::isSection($section)
		)
		{
			return;
		}

		$event->setSection($section);
		$subSection = $chatAnalytics['subSection'] ?? null;
		if (VoiceWidgetLabels::isSection($subSection))
		{
			$event->setSubSection($subSection);
		}
	}

	/**
	 * The dictionary of the labels of the mobile voice widget belongs to im; without it the labels are
	 * neither set nor accepted.
	 */
	private function isVoiceWidgetSupported(): bool
	{
		return Loader::includeModule('im') && class_exists(VoiceWidgetLabels::class);
	}

	/** A question of a widget chat is asked by voice, by a chip or typed in the chat. */
	private function isVoiceWidgetQuestionSource(mixed $requestSource): bool
	{
		return in_array(
			$requestSource,
			[
				VoiceWidgetLabels::REQUEST_SOURCE_VOICE,
				VoiceWidgetLabels::REQUEST_SOURCE_SUGGEST,
				VoiceWidgetLabels::REQUEST_SOURCE_CHAT,
			],
			true,
		);
	}

	/** Optional properties of a widget chat (camelCase, as the widget analytics expects them). */
	private function isValidVoiceWidgetProperties(array $properties): bool
	{
		return $this->isVoiceWidgetSupported()
			&& ($properties['origin'] ?? null) === VoiceWidgetLabels::ORIGIN
			&& (
				!array_key_exists('requestSource', $properties)
				|| $this->isVoiceWidgetQuestionSource($properties['requestSource'])
			)
		;
	}

	private function isValidVoiceMessageAnalytics(array $chatAnalytics): bool
	{
		$messageId = $chatAnalytics[VoiceAnalyticsService::SOURCE_MESSAGE_ID_KEY] ?? null;
		if (!is_int($messageId) || $messageId <= 0 || $chatAnalytics['chatType'] !== 'private')
		{
			return false;
		}
		$properties = $chatAnalytics['properties'];
		if (array_key_exists('origin', $properties) && (
			!$this->isVoiceWidgetSupported() || $properties['origin'] !== VoiceWidgetLabels::ORIGIN
		))
		{
			return false;
		}
		foreach (['section', 'subSection'] as $key)
		{
			if (array_key_exists($key, $chatAnalytics) && (
				!is_string($chatAnalytics[$key])
				|| strlen($chatAnalytics[$key]) > 128
				|| preg_match('/^[a-zA-Z0-9_.-]*$/D', $chatAnalytics[$key]) !== 1
			))
			{
				return false;
			}
		}

		return true;
	}

	private function encodeChatProperties(array $properties): string
	{
		$json = $properties === [] ? '{}' : Json::encode($properties);

		return str_replace('_', '\\u005f', $json);
	}

	private function normalizeChatAnalytics(array $chatAnalytics): array
	{
		$properties = $chatAnalytics['properties'] ?? null;
		if (!is_array($properties))
		{
			return $chatAnalytics;
		}

		foreach (self::LEGACY_CHAT_PROPERTY_KEYS as $legacyKey => $canonicalKey)
		{
			if (!array_key_exists($canonicalKey, $properties) && array_key_exists($legacyKey, $properties))
			{
				$properties[$canonicalKey] = $properties[$legacyKey];
			}

			unset($properties[$legacyKey]);
		}

		if (
			!array_key_exists('mcp_count', $properties)
			&& in_array($properties['mcp'] ?? null, [self::TOGGLE_ON, self::TOGGLE_OFF], true)
		)
		{
			$properties['mcp_count'] = $properties['mcp'] === self::TOGGLE_ON ? 1 : 0;
		}

		$canonicalProperties = [];
		foreach (self::REQUIRED_CHAT_PROPERTY_KEYS as $key)
		{
			if (array_key_exists($key, $properties))
			{
				$canonicalProperties[$key] = $properties[$key];
				unset($properties[$key]);
			}
		}
		if (array_key_exists('mcp_server', $properties))
		{
			$canonicalProperties['mcp_server'] = $properties['mcp_server'];
			unset($properties['mcp_server']);
		}

		$chatAnalytics['properties'] = [...$canonicalProperties, ...$properties];

		return $chatAnalytics;
	}

	private function isValidChatAnalytics(mixed $chatAnalytics): bool
	{
		if (!is_array($chatAnalytics))
		{
			return false;
		}

		if (!isset($chatAnalytics['userId'], $chatAnalytics['chatId'], $chatAnalytics['chatType']))
		{
			return false;
		}

		if (
			!is_int($chatAnalytics['userId'])
			|| $chatAnalytics['userId'] < 0
			|| !is_int($chatAnalytics['chatId'])
			|| $chatAnalytics['chatId'] <= 0
			|| !in_array($chatAnalytics['chatType'], ['private', 'multiuser'], true)
			|| !isset($chatAnalytics['properties'])
			|| !is_array($chatAnalytics['properties'])
		)
		{
			return false;
		}

		$properties = $chatAnalytics['properties'];
		foreach (self::REQUIRED_CHAT_PROPERTY_KEYS as $key)
		{
			if (!array_key_exists($key, $properties))
			{
				return false;
			}
		}
		$hasOrigin = array_key_exists('origin', $properties);
		$hasRequestSource = array_key_exists('requestSource', $properties);
		$isVoiceMessage = ($properties['requestSource'] ?? null) === VoiceAnalyticsService::REQUEST_SOURCE;
		if (
			($isVoiceMessage && !$this->isValidVoiceMessageAnalytics($chatAnalytics))
			|| (!$isVoiceMessage && (
				array_key_exists(VoiceAnalyticsService::SOURCE_MESSAGE_ID_KEY, $chatAnalytics)
				|| (($hasOrigin || $hasRequestSource) && !$this->isValidVoiceWidgetProperties($properties))
			))
		)
		{
			return false;
		}
		$expectedPropertyCount = count(self::REQUIRED_CHAT_PROPERTY_KEYS)
			+ (array_key_exists('mcp_server', $properties) ? 1 : 0)
			+ ($hasOrigin ? 1 : 0)
			+ ($hasRequestSource ? 1 : 0)
		;
		if (count($properties) !== $expectedPropertyCount)
		{
			return false;
		}

		if (
			$properties['provider'] !== self::PROVIDER_PARAMETER . AiClient::DEFAULT_PROVIDER
			|| !is_string($properties['role'])
			|| !in_array($properties['chat_type'], [self::CHAT_TYPE_GENERAL, self::CHAT_TYPE_RIGHT], true)
			|| !is_int($properties['mcp_count'])
			|| $properties['mcp_count'] < 0
			|| (($properties['mcp'] === self::TOGGLE_ON) !== ($properties['mcp_count'] > 0))
			|| (
				array_key_exists('mcp_server', $properties)
				&& ($properties['mcp'] !== self::TOGGLE_ON || !is_string($properties['mcp_server']))
			)
		)
		{
			return false;
		}

		foreach (self::TOGGLE_CHAT_PROPERTY_KEYS as $key)
		{
			if (!in_array($properties[$key], [self::TOGGLE_ON, self::TOGGLE_OFF], true))
			{
				return false;
			}
		}

		return true;
	}

	/** Public chatAnalytics labels alone never establish voice-turn provenance. */
	public function resolveRequestChatAnalytics(
		?array $chatAnalytics,
		int $messageId,
		int $chatId,
		int $userId,
		?string $contextId,
		int $agentMessageId = 0,
		?callable $resolveAgentMessageId = null,
	): ?array
	{
		$chatAnalytics = $this->stripVoiceMessageLabels($chatAnalytics);
		if ($contextId === null || $contextId === '' || $messageId <= 0 || $chatId <= 0)
		{
			return $chatAnalytics;
		}

		try
		{
			return $this->resolveRequestChatAnalyticsFromParams(
				$chatAnalytics, $this->messageParamsRepository->getMessageParamsStrict($messageId),
				$messageId, $chatId, $userId, $contextId, $agentMessageId, $resolveAgentMessageId,
			);
		}
		catch (\Throwable)
		{
			return $chatAnalytics;
		}
	}

	/** Callback labels and voice provenance share the same authoritative source read. */
	public function resolveStoredRequestChatAnalytics(
		int $messageId,
		int $chatId,
		int $userId,
		?string $contextId,
		int $agentMessageId = 0,
		?callable $resolveAgentMessageId = null,
	): ?array
	{
		if ($messageId <= 0)
		{
			return null;
		}

		try
		{
			$params = $this->messageParamsRepository->getMessageParamsStrict($messageId);
			$chatAnalytics = $this->getChatAnalyticsFromParams($params);
		}
		catch (\Throwable)
		{
			// Preserve legacy labels on a failed strict read, without resolving voice from another copy.
			return $this->stripVoiceMessageLabels($this->getChatAnalytics($messageId));
		}

		return $this->resolveRequestChatAnalyticsFromParams(
			$chatAnalytics, $params, $messageId, $chatId, $userId, $contextId,
			$agentMessageId, $resolveAgentMessageId,
		);
	}

	private function resolveRequestChatAnalyticsFromParams(
		?array $chatAnalytics,
		array $sourceParams,
		int $messageId,
		int $chatId,
		int $userId,
		?string $contextId,
		int $agentMessageId,
		?callable $resolveAgentMessageId,
	): ?array
	{
		$chatAnalytics = $this->stripVoiceMessageLabels($chatAnalytics);
		if ($contextId === null || $contextId === '' || $messageId <= 0 || $chatId <= 0
			|| ($sourceParams !== []
				&& !array_key_exists(VoiceAnalyticsContext::PARAM_NAME, $sourceParams)
				&& !array_key_exists(VoiceTranscriptionStateDto::MARKER_PARAM_NAME, $sourceParams)))
		{
			return $chatAnalytics;
		}

		try
		{
			if ($agentMessageId <= 0 && $resolveAgentMessageId !== null)
			{
				try
				{
					$agentMessageId = (int)$resolveAgentMessageId();
				}
				catch (\Throwable)
				{
				}
			}
			$voice = new VoiceAnalyticsService($this);
			$context = (new VoiceAnalyticsLifecycle($this->messageParamsRepository, $this, $voice))->getFromSourceParams([
				'contextId' => $contextId,
				'messageId' => $messageId,
				'chatId' => $chatId,
				'userId' => $userId,
				'agentMessageId' => $agentMessageId,
			], $sourceParams);
			if ($context !== null && $context->chatAnalytics['chatType'] === 'private'
				&& $context->toArray()['startClaimed']
				&& ($context->getTerminal()['event'] ?? null) === 'finish_transcript'
				&& $context->getTerminal()['status'] === 'success')
			{
				return $voice->getAgentChatAnalytics($context);
			}
		}
		catch (\Throwable)
		{
		}

		return $chatAnalytics;
	}

	private function stripVoiceMessageLabels(?array $chatAnalytics): ?array
	{
		if ($chatAnalytics !== null)
		{
			unset($chatAnalytics[VoiceAnalyticsService::SOURCE_MESSAGE_ID_KEY]);
			if (($chatAnalytics['properties']['requestSource'] ?? null) === VoiceAnalyticsService::REQUEST_SOURCE)
			{
				unset($chatAnalytics['properties']['requestSource']);
			}
		}

		return $chatAnalytics;
	}

	public function createVoiceChatAnalytics(MessageDto $messageDto): array
	{
		$analytics = $this->createChatAnalytics([], $messageDto);
		$analytics['section'] ??= $this->getGenerateSection($messageDto);

		return $analytics;
	}

	public function createChatAnalytics(array $params, MessageDto $messageDto): array
	{
		$voiceWidgetLabels = $this->getVoiceWidgetLabels($messageDto);
		if ($voiceWidgetLabels !== null && $this->getGenerationSource($messageDto) !== self::DEFAULT_GENERATION_SOURCE)
		{
			// A regenerated or otherwise repeated answer is requested from the chat, not asked in the widget again.
			$voiceWidgetLabels = [
				'requestSource' => VoiceWidgetLabels::REQUEST_SOURCE_CHAT,
				'section' => null,
				'subSection' => null,
			];
		}
		$chatAnalytics = [
			'userId' => $messageDto->authorId,
			'chatType' => $this->resolveChatClass($messageDto->chatId),
			'chatId' => $messageDto->chatId,
			'properties' => $this->getChatProperties($params, $messageDto, $voiceWidgetLabels),
		];
		if ($voiceWidgetLabels !== null && $voiceWidgetLabels['section'] !== null)
		{
			$chatAnalytics['section'] = $voiceWidgetLabels['section'];
			if ($voiceWidgetLabels['subSection'] !== null)
			{
				$chatAnalytics['subSection'] = $voiceWidgetLabels['subSection'];
			}
		}

		return $chatAnalytics;
	}

	/**
	 * A question of the mobile voice widget carries its labels; a message typed in a chat the widget created is a
	 * request from the chat screen. Other chats have no labels.
	 *
	 * @return array{requestSource: string, section: ?string, subSection: ?string}|null
	 */
	protected function getVoiceWidgetLabels(MessageDto $messageDto): ?array
	{
		if (!$this->isVoiceWidgetSupported() || $messageDto->chatId <= 0)
		{
			return null;
		}

		try
		{
			$chat = Chat::getInstance($messageDto->chatId);
			$labels = VoiceWidgetLabels::fromMessage($messageDto->id > 0 ? $chat->getMessage($messageDto->id) : null);
			if ($labels !== null)
			{
				$requestSource = $this->isVoiceWidgetQuestionSource($labels->requestSource)
					? $labels->requestSource
					: VoiceWidgetLabels::REQUEST_SOURCE_CHAT
				;

				return [
					'requestSource' => $requestSource,
					'section' => $labels->section,
					'subSection' => $labels->subSection,
				];
			}

			if ($chat->getChatParams()->get(ImChatParams::COPILOT_ORIGIN)?->getValue() === VoiceWidgetLabels::ORIGIN)
			{
				return [
					'requestSource' => VoiceWidgetLabels::REQUEST_SOURCE_CHAT,
					'section' => null,
					'subSection' => null,
				];
			}
		}
		catch (\Throwable)
		{
		}

		return null;
	}

	private function getChatProperties(array $params, MessageDto $messageDto, ?array $voiceWidgetLabels = null): array
	{
		$messageParams = $messageDto->params;
		$requestParams = $this->getRequestParams($params);
		$requestContext = $this->getRequestContext($requestParams);
		$imMessageParams = $this->getImMessageAnalyticsParams($messageDto);
		$valueSources = [$messageParams, $imMessageParams, $params, $requestParams];
		$roleContext = $this->getRoleContext($messageDto->chatId);

		$mcpAuthIds = $this->getMcpAuthIds($valueSources);
		$mcpCount = count($mcpAuthIds);

		$contextParams = [
			'provider' => self::PROVIDER_PARAMETER . AiClient::DEFAULT_PROVIDER,
			'web_search' => $this->normalizeToggle($this->getForceSearchValue($valueSources, $requestContext)),
			'agent_mode' => $this->normalizeToggle($this->getFirstValue($valueSources, self::AGENT_MODE_KEYS)),
			'role_mode' => $roleContext['roleMode'],
			'role' => $roleContext['role'],
			'reasoning' => $this->normalizeToggle($this->getFirstValue($valueSources, self::REASONING_KEYS)),
			'chat_type' => $this->normalizeAnalyticsValue($this->getChatType($messageParams, $requestParams, $requestContext)),
			'mcp' => $mcpCount > 0 ? self::TOGGLE_ON : self::TOGGLE_OFF,
			'mcp_count' => $mcpCount,
		];

		if ($mcpCount === 1)
		{
			$contextParams['mcp_server'] = $this->getMcpServer($mcpAuthIds[0], $messageDto->authorId);
		}
		elseif ($mcpCount > 1)
		{
			$contextParams['mcp_server'] = 'multiple';
		}

		if ($voiceWidgetLabels !== null)
		{
			$contextParams['origin'] = VoiceWidgetLabels::ORIGIN;
			$contextParams['requestSource'] = $voiceWidgetLabels['requestSource'];
		}

		return $contextParams;
	}

	protected function resolveChatClass(int $chatId): string
	{
		if (!Loader::includeModule('im'))
		{
			throw new \RuntimeException('IM module is unavailable');
		}

		$chat = Chat::getInstance($chatId);
		if ($chat instanceof NullChat || !$chat->isExist())
		{
			throw new \RuntimeException('Chat is unavailable');
		}

		return $this->resolveChatClassByTypeAndUserCount($chat->getType(), $chat->getUserCount());
	}

	protected function resolveChatClassByTypeAndUserCount(string $chatType, int $userCount): string
	{
		if ($chatType === 'A' && $userCount <= 0)
		{
			throw new \RuntimeException('Chat user count is unavailable');
		}

		return $chatType === 'P' || ($chatType === 'A' && $userCount <= 2)
			? 'private'
			: 'multiuser'
		;
	}

	private function getRequestParams(array $params): array
	{
		return is_array($params['params'] ?? null) ? $params['params'] : [];
	}

	private function getRequestContext(array $requestParams): array
	{
		return is_array($requestParams['context'] ?? null) ? $requestParams['context'] : [];
	}

	private function getGenerationSource(MessageDto $messageDto): string
	{
		$generationSource = $messageDto->params['generationSource'] ?? null;

		return is_string($generationSource) && trim($generationSource) !== ''
			? $generationSource
			: self::DEFAULT_GENERATION_SOURCE
		;
	}

	private function getGenerateSection(MessageDto $messageDto): string
	{
		$params = $messageDto->params;
		$section = $params['analyticsSection']
			?? $params['analytics_section']
			?? $params['section']
			?? null
		;

		if (is_string($section) && trim($section) !== '')
		{
			return trim($section);
		}

		$pageContext = $params['pageContext'] ?? null;
		if (!is_array($pageContext))
		{
			return self::SECTION_UNKNOWN;
		}

		$custom = is_array($pageContext['custom'] ?? null) ? $pageContext['custom'] : [];
		$system = is_array($pageContext['system'] ?? null) ? $pageContext['system'] : [];
		$section = $custom['analyticsSection']
			?? $custom['section']
			?? $custom['module']
			?? $custom['entityType']
			?? $system['module']
			?? null
		;

		return is_string($section) && trim($section) !== ''
			? trim($section)
			: self::SECTION_UNKNOWN
		;
	}

	private function getImMessageAnalyticsParams(MessageDto $messageDto): array
	{
		if (!Loader::includeModule('im') || $messageDto->chatId <= 0 || $messageDto->id <= 0)
		{
			return [];
		}

		try
		{
			$paramsCollection = Chat::getInstance($messageDto->chatId)
				->getMessage($messageDto->id)
				?->getParams()
			;

			return [
				'reasoning' => $this->getImMessageParam($paramsCollection, ImMessageParams::COPILOT_REASONING),
				'forceSearch' => $this->getImMessageParam($paramsCollection, ImMessageParams::COPILOT_FORCE_SEARCH),
				'agentMode' => $this->getImMessageParam($paramsCollection, ImMessageParams::COPILOT_AGENT_MODE),
				'mcpAuthId' =>
					$this->getImMessageParam($paramsCollection, ImMessageParams::AI_ASSISTANT_MCP_AUTH_ID)
					?? $this->getImMessageParam($paramsCollection, ImMessageParams::COPILOT_MCP_AUTH_ID)
				,
			];
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	private function getImMessageParam(mixed $paramsCollection, string $code): mixed
	{
		try
		{
			return $paramsCollection?->get($code)?->getValue();
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function getRoleContext(int $chatId): array
	{
		if (!Loader::includeModule('im'))
		{
			return [
				'roleMode' => self::TOGGLE_OFF,
				'role' => '',
			];
		}

		try
		{
			$roleManager = new RoleManager();
			$roleCode = $roleManager->getMainRole($chatId);
			$defaultRoleCode = RoleManager::getDefaultRoleCode();

			if ($roleCode === null || $roleCode === $defaultRoleCode)
			{
				return [
					'roleMode' => self::TOGGLE_OFF,
					'role' => '',
				];
			}

			return [
				'roleMode' => self::TOGGLE_ON,
				'role' => $this->normalizeAnalyticsValue($roleCode),
			];
		}
		catch (\Throwable)
		{
		}

		return [
			'roleMode' => self::TOGGLE_OFF,
			'role' => '',
		];
	}

	/**
	 * @return list<int>
	 */
	private function getMcpAuthIds(array $valueSources): array
	{
		foreach ($valueSources as $source)
		{
			if (is_array($source) && array_key_exists(self::MCP_AUTH_IDS_KEY, $source))
			{
				return $this->normalizeMcpAuthIds($source[self::MCP_AUTH_IDS_KEY]);
			}
		}

		$mcpAuthId = $this->getFirstValue($valueSources, self::MCP_AUTH_ID_KEYS);
		$mcpAuthId = $this->normalizeMcpAuthId($mcpAuthId);

		return $mcpAuthId === null ? [] : [$mcpAuthId];
	}

	/**
	 * @return list<int>
	 */
	private function normalizeMcpAuthIds(mixed $value): array
	{
		if (!is_array($value) || !array_is_list($value))
		{
			return [];
		}

		$authIds = [];
		$seen = [];
		foreach ($value as $authId)
		{
			if (!is_int($authId) || $authId <= 0)
			{
				return [];
			}

			if (!isset($seen[$authId]))
			{
				$authIds[] = $authId;
				$seen[$authId] = true;
			}
		}

		return $authIds;
	}

	private function normalizeMcpAuthId(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}

		if (!is_string($value))
		{
			return null;
		}

		$value = trim($value);
		if ($value === '' || preg_match('/^[1-9]\d*$/D', $value) !== 1)
		{
			return null;
		}

		$authId = (int)$value;

		return $authId > 0 ? $authId : null;
	}

	private function getMcpServer(int $mcpAuthId, int $userId): string
	{
		try
		{
			$serverWithAuth = ServiceLocator::getInstance()
				->get(AuthorizationService::class)
				->getServerWithAuthByAuthId($mcpAuthId, $userId)
			;

			if ($serverWithAuth !== null && !empty($serverWithAuth->server->internalCode))
			{
				return $this->normalizeAnalyticsValue($serverWithAuth->server->internalCode);
			}
		}
		catch (\Throwable)
		{
		}

		return 'unknown';
	}

	private function getForceSearchValue(array $valueSources, array $requestContext): mixed
	{
		$forceSearch = $this->getFirstValue($valueSources, self::FORCE_SEARCH_KEYS);
		if ($forceSearch === null && ($requestContext['searchMode'] ?? null) === 'force')
		{
			return true;
		}

		return $forceSearch;
	}

	private function getChatType(array $messageParams, array $requestParams, array $requestContext): string
	{
		$system = is_array($messageParams['pageContext']['system'] ?? null)
			? $messageParams['pageContext']['system']
			: []
		;

		return ($system['module'] ?? null) === 'im'
			? self::CHAT_TYPE_GENERAL
			: self::CHAT_TYPE_RIGHT
		;
	}

	private function getFirstValue(array $sources, array $keys): mixed
	{
		foreach ($keys as $key)
		{
			foreach ($sources as $source)
			{
				if (is_array($source) && array_key_exists($key, $source) && $source[$key] !== null)
				{
					return $source[$key];
				}
			}
		}

		return null;
	}

	private function normalizeToggle(mixed $value): string
	{
		if (is_bool($value))
		{
			return $value ? self::TOGGLE_ON : self::TOGGLE_OFF;
		}

		if (is_int($value) || is_float($value))
		{
			return $value > 0 ? self::TOGGLE_ON : self::TOGGLE_OFF;
		}

		if (is_string($value))
		{
			return in_array(mb_strtolower(trim($value)), self::TRUTHY_VALUES, true)
				? self::TOGGLE_ON
				: self::TOGGLE_OFF
			;
		}

		return self::TOGGLE_OFF;
	}

	private function normalizeAnalyticsValue(?string $value): string
	{
		$value = trim((string)$value);
		if ($value === '')
		{
			return '';
		}

		return (new Converter(Converter::TO_CAMEL | Converter::LC_FIRST))->process($value);
	}
}
