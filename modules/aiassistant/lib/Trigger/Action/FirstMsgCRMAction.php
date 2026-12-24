<?php
declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Integrations\Crm\Service\CrmConditionService;
use Bitrix\AiAssistant\Trigger\Action\Service\CrmService;
use Bitrix\AiAssistant\Trigger\Action\Service\PortalService;
use Bitrix\AiAssistant\Trigger\Action\Service\TriggerService;
use Bitrix\AiAssistant\Trigger\Action\Service\UserService;
use Bitrix\AiAssistant\Trigger\Enum\RestartStatusEnum;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Intranet\UI\LeftMenu\Preset\Crm;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\AiAssistant\Core\Dto\HintButton;


class FirstMsgCRMAction extends CopilotBaseAction
{
	public static function getCode(): string
	{
		return 'aiassistant.first-msg-crm';
	}

	private const MAX_COUNT_STARTED = 30;

	public function __construct(
		protected PortalService $portalService,
		protected TriggerService $triggerService,
		protected AiBot $aiBot,
		protected CrmService $crmService,
		protected UserService $userService,
		protected ChatManager $chatManager,
		protected CrmConditionService $crmConditionService,
	)
	{
	}

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		// First line on purpose: the checks below inactivate the portal-wide trigger row.
		if (!$this->isTooltipAllowed())
		{
			return false;
		}

		if (!Loader::includeModule('crm') || !Loader::includeModule('intranet'))
		{
			return false;
		}

		if ($this->portalService->getPortalPresetCode() !== Crm::CODE)
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		$dataStart = $this->portalService->getDatePortalStart();
		if (
			$dataStart === null
			|| (new \DateTime())->modify('-30 day')->getTimestamp() >= $dataStart->getTimestamp()
		)
		{
			$this->getTriggerRepository()->inactivate($triggerInitDto->triggerId);

			return false;
		}

		if (!$this->crmService->isUserCrmAdmin($triggerInitDto->userId))
		{
			$this->setNewDateStart($triggerInitDto);

			return false;
		}

		if (!$this->hasRemainingAttempts($triggerInitDto))
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		if (!$this->crmConditionService->hasLowCrmConfigurationPercentage($triggerInitDto->userId))
		{
			// Per-user condition: the configuration percentage is counted for this user, so the
			// portal-wide row must survive for the users who still need the hint.
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		return true;
	}

	protected function needCompleteAfterRun(): bool
	{
		return false;
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		$userName = $this->userService->getFirstName();
		[$context, $message, $buttons] = $this->getDataForTriggerHandler($userId, $userName);

		$this->aiBot->onTriggerHandler(
			new HintDto(
				$userId,
				'FirstMsgCrmAction',
				$this->getTitle($userName),
				$context,
				$message,
				true,
				(string)$progressId,
				'empty_crm_setup', /** @see \Bitrix\Crm\Integration\AiAssistant\Scenario\EmptyCrmSetupScenario::getCode */
				['triggerCode' => static::getCode()],
				30,
				$buttons,
			),
		);

		return true;
	}

	/**
	 * @return array{string, string, HintButton[]}
	 */
	protected function getDataForTriggerHandler(int $userId, string $userName): array
	{
		$context = Loc::getMessage('AI_ASSISTANT_ACTION_MSG_CRM_CONTEXT') ?? '';
		$message = Loc::getMessage('AI_ASSISTANT_ACTION_MSG_CRM_BOT_START_MESSAGE_WITHOUT_USER_NAME_MSGVER_3');

		if (!empty($userName = $this->userService->getFirstName()))
		{
			$message = Loc::getMessage(
				'AI_ASSISTANT_ACTION_MSG_CRM_BOT_START_MESSAGE_MSGVER_3',
				[':USER_NAME' => $userName]
			);
		}

		return [$context, $message, $this->getEmptyCrmSetupButtons($userId)];
	}

	protected function getTitle(string $userName): string
	{
		if (empty($userName))
		{
			return Loc::getMessage('AI_ASSISTANT_ACTION_MSG_CRM_TITLE_WITHOUT_USER_NAME') ?? '';
		}

		return Loc::getMessage(
			'AI_ASSISTANT_ACTION_MSG_CRM_TITLE',
			[':USER_NAME' => $userName]
		);
	}

	protected function setNewDateStart(TriggerInitDto $triggerInitDto): void
	{
		$this->getRestartRepository()->update(
			$triggerInitDto,
			(new DateTime())->getTimestamp(),
			RestartStatusEnum::InProgress
		);
	}

	protected function hasRemainingAttempts(TriggerInitDto $triggerInitDto): bool
	{
		$countTriggerStarts = $this->triggerService->getTriggerStartCount(
			$triggerInitDto->triggerId,
			$triggerInitDto->userId
		);

		return $countTriggerStarts < static::MAX_COUNT_STARTED;
	}

	/**
	 * @return HintButton[]
	 */
	private function getEmptyCrmSetupButtons(int $userId): array
	{
		$chatId = $this->chatManager->getChatId($userId);

		return $this->createButtons(
			[
				'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_FIRST_STEPS' => 'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_FIRST_STEPS',
				'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_HELP_WITH_SETTINGS' => 'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_HELP_WITH_SETTINGS',
				'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_WHAT_CAN_YOU_DO' => 'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_WHAT_CAN_YOU_DO',
				'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_INVITE_COLLEAGUES' => 'AI_ASSISTANT_ACTION_CRM_MSG_BUTTON_INVITE_COLLEAGUES',
			],
			'sendAnalyticsEvent',
			['chatId' => $chatId]
		);
	}
}

