<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\HintButton;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Trigger\Action\Service\PortalService;
use Bitrix\AiAssistant\Trigger\Action\Service\TriggerService;
use Bitrix\AiAssistant\Trigger\Action\Service\UserService;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\Localization\Loc;
use Bitrix\Intranet\UI\LeftMenu\Preset\Social;
use Bitrix\Intranet\UI\LeftMenu\Preset\Crm;
use Bitrix\Intranet\UI\LeftMenu\Preset\Manager;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class FirstMsgWithWidgetAction extends CopilotBaseAction
{
	public static function getCode(): string
	{
		return 'aiassistant.first-msg-with-widget';
	}

	public function __construct(
		protected UserService $userService,
		protected AiBot $aiBot,
		protected TriggerService $triggerService,
		protected ChatManager $chatManager,
		protected PortalService $portalService,
	)
	{
	}

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		if (
			!in_array(Manager::getPreset()->getCode(), [Crm::CODE, Social::CODE], true)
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

		if (!empty($userName = $this->userService->getFirstName()))
		{
			return Loc::getMessage(
				'AI_ASSISTANT_ACTION_WITH_WIDGET_MSG_MSGVER_3',
				[':USER_NAME' => $userName]
			) ?? '';
		}

		return Loc::getMessage('AI_ASSISTANT_ACTION_WITH_WIDGET_MSG_WITHOUT_USER_NAME_MSGVER_2') ?? '';
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		$context = $this->getContextMessage();
		$title = Loc::getMessage('AI_ASSISTANT_ACTION_WIDGET_HEADER_WITHOUT_USER_NAME') ?? '';

		if (!empty($userName = $this->userService->getFirstName()))
		{
			$title = Loc::getMessage(
				'AI_ASSISTANT_ACTION_WIDGET_HEADER',
				[':USER_NAME' => $userName]
			) ?? '';
		}

		$isRedesignAvailable = Feature::getInstance()->isBitrixGptV2Available();

		if (!$isRedesignAvailable)
		{
			$this->aiBot->onInstantMessageTrigger(
				new HintDto(
					$userId,
					'FirstMsgWithWidgetAction_MSG',
					'',
					$context,
					$this->getMessage(),
					true,
					(string)$progressId,
					'default',
					[],
					30,
					$this->getButtons($userId),
				),
			);
		}

		$this->aiBot->onTriggerHandler(
			new HintDto(
				$userId,
				'FirstMsgWithWidgetAction_Hint',
				$title,
				$context,
				$isRedesignAvailable ? $this->getMessage() : '',
				true,
				(string)$progressId,
				'default',
				['triggerCode' => static::getCode()],
				30,
				$this->getButtons($userId),
			),
		);

		return true;
	}

	/**
	 * @return HintButton[]
	 */
	private function getButtons(int $userId): array
	{
		$chatId = $this->chatManager->getChatId($userId);

		if ($this->portalService->isPortalStartedWithinLast(14))
		{
			return $this->createButtons(
				[
					'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_FIRST_STEPS' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_FIRST_STEPS',
					'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_HELP_WITH_SETTINGS' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_HELP_WITH_SETTINGS',
					'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_INVITE_COLLEAGUES' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_INVITE_COLLEAGUES',
					'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_WHAT_CAN_YOU_DO' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_WHAT_CAN_YOU_DO',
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
					'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_WHAT_CAN_YOU_DO' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_WHAT_CAN_YOU_DO',
					'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_CREATE_TASK' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_CREATE_TASK',
					'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_FIND_TASK' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_FIND_TASK',
				],
				'sendAnalyticsEvent',
				['chatId' => $chatId],
			);
		}

		return $this->createButtons(
			[
				'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_WHAT_CAN_YOU_DO' => 'AI_ASSISTANT_ACTION_WITH_WIDGET_BUTTON_WHAT_CAN_YOU_DO',
			],
			'sendAnalyticsEvent',
			['chatId' => $chatId],
		);
	}

	private function getContextMessage(): string
	{
		if ($this->isBitrixGptV2TriggersEnabled())
		{
			$copilotName = (new CopilotNameService())->getCopilotName();

			return Loc::getMessage(
				'AI_ASSISTANT_ACTION_WITH_WIDGET_CONTEXT_REDESIGN',
				['#COPILOT_NAME#' => $copilotName]
			) ?? '';
		}

		return Loc::getMessage('AI_ASSISTANT_ACTION_WITH_WIDGET_CONTEXT') ?? '';
	}
}
