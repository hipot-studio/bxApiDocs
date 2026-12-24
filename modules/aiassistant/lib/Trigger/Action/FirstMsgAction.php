<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\HintButton;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Trigger\Action\Service\PortalService;
use Bitrix\AiAssistant\Trigger\Action\Service\TriggerService;
use Bitrix\AiAssistant\Trigger\Action\Service\UserService;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Service\ChatExistenceChecker;
use Bitrix\AiAssistant\Trigger\Service\ChatResolutionService;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\AiAssistant\Trigger\Service\Dto\WelcomeAnalyticsContextDto;
use Bitrix\AiAssistant\Trigger\Service\Exception\InitialMessageSendFailedException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Intranet\UI\LeftMenu\Preset\Social;
use Bitrix\Intranet\UI\LeftMenu\Preset\Crm;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class FirstMsgAction extends CopilotBaseAction
{
	private const WELCOME_V2_MESSAGE = 'AI_ASSISTANT_ACTION_WELCOME_V2_MESSAGE';
	private const WELCOME_SUGGEST_FIRST_STEPS = '1';
	private const WELCOME_SUGGEST_SETTINGS = '2';
	private const WELCOME_SUGGEST_CAPABILITIES = '3';
	private const WELCOME_ORIGIN = 'welcome';
	private const WELCOME_SUGGEST_CONFIGS = [
		self::WELCOME_SUGGEST_FIRST_STEPS => [
			'labelKey' => 'AI_ASSISTANT_ACTION_WELCOME_V2_SUGGEST_1',
			'legacyType' => 'AI_ASSISTANT_ACTION_BUTTON_FIRST_STEPS',
		],
		self::WELCOME_SUGGEST_SETTINGS => [
			'labelKey' => 'AI_ASSISTANT_ACTION_WELCOME_V2_SUGGEST_2',
			'legacyType' => 'AI_ASSISTANT_ACTION_BUTTON_HELP_WITH_SETTINGS',
		],
		self::WELCOME_SUGGEST_CAPABILITIES => [
			'labelKey' => 'AI_ASSISTANT_ACTION_WELCOME_V2_SUGGEST_3',
			'legacyType' => 'AI_ASSISTANT_ACTION_BUTTON_WHAT_CAN_YOU_DO',
		],
	];

	private bool $retryAfterFailure = false;

	public static function getCode(): string
	{
		return 'aiassistant.first-msg';
	}

	public function __construct(
		protected UserService $userService,
		protected AiBot $aiBot,
		protected TriggerService $triggerService,
		protected PortalService $portalService,
		protected ChatManager $chatManager,
		protected ChatResolutionService $chatResolutionService,
		protected ChatExistenceChecker $chatExistenceChecker,
		protected TracedLogger $tracedLogger,
		protected AnalyticsService $analyticsService,
	)
	{
	}

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		if ($this->isWelcomeRun())
		{
			// V2: the goal-based reject is handled by the welcome entry point of
			// RunnerService (registration preset), and the legacy Marta chat check
			// is irrelevant - a copilot conversation is the V2 equivalent.
			if ($this->chatExistenceChecker->hasCopilotConversation($triggerInitDto->userId))
			{
				$this->rejectTriggerForUser($triggerInitDto);

				return false;
			}
		}
		elseif (
			in_array($this->portalService->getPortalPresetCode(), [Crm::CODE, Social::CODE], true)
			|| !$this->chatManager->isEmptyChat($triggerInitDto->userId)
		)
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		if ($this->triggerService->getCountProgressForUser($triggerInitDto->userId) >= 1)
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		return true;
	}

	protected function needCompleteAfterRun(): bool
	{
		return false;
	}

	public function getMessage(?string $entityId = null): string
	{
		Loc::loadMessages(__FILE__);

		if ($this->isWelcomeRun())
		{
			return Loc::getMessage(
				self::WELCOME_V2_MESSAGE,
				['#COPILOT_AGENT_NAME#' => $this->getCopilotAgentName()],
			) ?? '';
		}

		if (!empty($userName = $this->userService->getFirstName()))
		{
			return Loc::getMessage(
				'AI_ASSISTANT_ACTION_MSG_MSGVER_3',
				[':USER_NAME' => $userName]
			) ?? '';
		}

		return Loc::getMessage('AI_ASSISTANT_ACTION_MSG_WITHOUT_USER_NAME_MSGVER_1') ?? '';
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		if ($this->isWelcomeRun())
		{
			return $this->runV2Action($userId);
		}

		$context = $this->getContextMessage();
		$contextTitle = Loc::getMessage('AI_ASSISTANT_ACTION_MSG_CONTEXT_TITLE_WITHOUT_USERNAME') ?? '';

		if (!empty($userName = $this->userService->getFirstName()))
		{
			$contextTitle = Loc::getMessage(
				'AI_ASSISTANT_ACTION_MSG_CONTEXT_TITLE',
				[':USER_NAME' => $userName]
			) ?? '';
		}

		$isRedesignAvailable = Feature::getInstance()->isBitrixGptV2Available();

		if (!$isRedesignAvailable)
		{
			$this->aiBot->onInstantMessageTrigger(
				new HintDto(
					$userId,
					'FirstMsgAction_MSG',
					$contextTitle,
					'',
					$this->getMessage(),
					false,
					(string)$progressId,
					'FirstMsgSocialAction',
					[],
					30,
					$this->getButtons($userId),
				),
			);
		}

		$this->aiBot->onTriggerHandler(
			new HintDto(
				$userId,
				'FirstMsgAction_Hint',
				$contextTitle,
				$context,
				$isRedesignAvailable ? $this->getMessage() : '',
				false,
				(string)$progressId,
				'FirstMsgSocialAction',
				['triggerCode' => static::getCode()],
				30,
				$this->getButtons($userId),
			),
		);

		return true;
	}

	/**
	 * V2 transport: the welcome message goes into a fresh copilot chat via the
	 * direct-trigger mechanism; the legacy instant channel targets a dialog that
	 * is invisible in the V2 interface, and the hint channel stays gated off.
	 * A transport failure leaves no progress record, so the next background job
	 * can retry without surfacing the legacy banner.
	 */
	private function runV2Action(int $userId): bool
	{
		$this->retryAfterFailure = false;

		try
		{
			$result = $this->chatResolutionService->resolveWithoutEntity($userId, new ChatContextDto(), $this);
		}
		catch (\Throwable $throwable)
		{
			$this->tracedLogger->error($throwable);
			$this->retryAfterFailure = true;
			if ($throwable instanceof InitialMessageSendFailedException && $throwable->getChatId() !== null)
			{
				try
				{
					$this->analyticsService->sendWelcomeMessageEvent(
						$this->getWelcomeAnalyticsContext(),
						$throwable->getChatId(),
						$this->getWelcomeSuggestions(),
						false,
						$userId,
					);
				}
				catch (\Throwable)
				{
				}
			}

			return false;
		}

		if ($result->initialMessageSent === null)
		{
			return false;
		}
		if ($result->initialMessageSent === false)
		{
			$this->retryAfterFailure = true;
		}

		try
		{
			$this->analyticsService->sendWelcomeMessageEvent(
				$this->getWelcomeAnalyticsContext(),
				$result->chatId,
				$this->getWelcomeSuggestions(),
				$result->initialMessageSent,
				$userId,
			);
		}
		catch (\Throwable)
		{
		}

		return $result->initialMessageSent;
	}

	public function shouldRetryAfterFailure(): bool
	{
		return $this->retryAfterFailure;
	}

	/**
	 * @return HintButton[]
	 */
	public function getInitialButtons(int $userId, ?string $entityId, int $chatId = 0): array
	{
		if ($this->isWelcomeRun())
		{
			return $this->getWelcomeButtons($chatId);
		}

		return $this->getButtons($userId, $chatId);
	}

	/**
	 * Unlike CTA-driven direct triggers, the welcome message is proactive:
	 * without a notification the user would never learn about the new chat
	 * (the legacy instant channel notified as well).
	 */
	public function shouldNotifyInitialMessage(): bool
	{
		return $this->isWelcomeRun();
	}

	/**
	 * @param int $chatId Target chat of the message. On the V2 path the created
	 *  copilot chat id comes in here; resolving it via ChatManager would create
	 *  a phantom legacy dialog invisible in V2 and misattribute the buttons.
	 * @return HintButton[]
	 */
	private function getButtons(int $userId, int $chatId = 0): array
	{
		if ($chatId <= 0)
		{
			$chatId = $this->chatManager->getChatId($userId);
		}

		if ($this->portalService->isPortalStartedWithinLast(14))
		{
			return $this->createButtons(
				[
					'AI_ASSISTANT_ACTION_BUTTON_FIRST_STEPS' => 'AI_ASSISTANT_ACTION_BUTTON_FIRST_STEPS',
					'AI_ASSISTANT_ACTION_BUTTON_HELP_WITH_SETTINGS' => 'AI_ASSISTANT_ACTION_BUTTON_HELP_WITH_SETTINGS',
					'AI_ASSISTANT_ACTION_BUTTON_INVITE_COLLEAGUES' => 'AI_ASSISTANT_ACTION_BUTTON_INVITE_COLLEAGUES',
					'AI_ASSISTANT_ACTION_BUTTON_WHAT_CAN_YOU_DO' => 'AI_ASSISTANT_ACTION_BUTTON_WHAT_CAN_YOU_DO',
				],
				'sendAnalyticsEvent',
				['chatId' => $chatId],
			);
		}

		if (
			Feature::getInstance()->isSearchTasksToolEnabled($userId)
			&& Feature::getInstance()->isCreateTasksToolEnabled($userId)
		)
		{
			return $this->createButtons(
				[
					'AI_ASSISTANT_ACTION_BUTTON_WHAT_CAN_YOU_DO' => 'AI_ASSISTANT_ACTION_BUTTON_WHAT_CAN_YOU_DO',
					'AI_ASSISTANT_ACTION_BUTTON_CREATE_TASK' => 'AI_ASSISTANT_ACTION_BUTTON_CREATE_TASK',
					'AI_ASSISTANT_ACTION_BUTTON_FIND_TASK' => 'AI_ASSISTANT_ACTION_BUTTON_FIND_TASK',
				],
				'sendAnalyticsEvent',
				['chatId' => $chatId],
			);
		}

		return $this->createButtons(
			[
				'AI_ASSISTANT_ACTION_BUTTON_WHAT_CAN_YOU_DO' => 'AI_ASSISTANT_ACTION_BUTTON_WHAT_CAN_YOU_DO',
			],
			'sendAnalyticsEvent',
			['chatId' => $chatId],
		);
	}

	/** @return HintButton[] */
	private function getWelcomeButtons(int $chatId): array
	{
		$context = $this->getWelcomeAnalyticsContext();
		$suggestions = $this->getWelcomeSuggestions();
		$buttons = [];

		foreach (self::WELCOME_SUGGEST_CONFIGS as $suggestId => $config)
		{
			$label = $suggestions[$suggestId];
			$buttons[] = new HintButton(
				title: $label,
				text: $label,
				command: 'sendAnalyticsEvent',
				commandData: [
					'chatId' => $chatId,
					'type' => $config['legacyType'],
					'origin' => self::WELCOME_ORIGIN,
					'suggestId' => (string)$suggestId,
					'section' => $context->section,
					'context' => $context->toCommandContext(),
				],
				style: ButtonStyle::Base,
				keepActive: true,
			);
		}

		return $buttons;
	}

	/** @return array<string, string> */
	private function getWelcomeSuggestions(): array
	{
		Loc::loadMessages(__FILE__);

		$suggestions = [];
		foreach (self::WELCOME_SUGGEST_CONFIGS as $suggestId => $config)
		{
			$suggestions[(string)$suggestId] = Loc::getMessage($config['labelKey']) ?? '';
		}

		return $suggestions;
	}

	private function getWelcomeAnalyticsContext(): WelcomeAnalyticsContextDto
	{
		return isset($this->context) && $this->context instanceof WelcomeAnalyticsContextDto
			? $this->context
			: WelcomeAnalyticsContextDto::fromActivationUrl('')
		;
	}

	protected function getCopilotAgentName(): string
	{
		return (new CopilotNameService())->getCopilotAgentName();
	}

	private function getContextMessage(): string
	{
		if ($this->isBitrixGptV2TriggersEnabled())
		{
			$copilotName = (new CopilotNameService())->getCopilotName();

			return Loc::getMessage(
				'AI_ASSISTANT_ACTION_MSG_CONTEXT_WITHOUT_USER_NAME_REDESIGN',
				['#COPILOT_NAME#' => $copilotName],
			) ?? '';
		}

		return Loc::getMessage('AI_ASSISTANT_ACTION_MSG_CONTEXT_WITHOUT_USER_NAME') ?? '';
	}
}
