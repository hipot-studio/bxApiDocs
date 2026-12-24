<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Trigger\Action\Service\CrmService;
use Bitrix\AiAssistant\Trigger\Action\Service\PortalService;
use Bitrix\AiAssistant\Trigger\Action\Service\TriggerService;
use Bitrix\AiAssistant\Trigger\Action\Service\UserService;
use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Intranet\UI\LeftMenu\Preset\Crm;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class FirstMsgAfterCRMAction extends CopilotBaseAction
{
	public static function getCode(): string
	{
		return 'aiassistant.first-msg-after-crm';
	}

	private bool $needCheckEmptyChatWithMarta = true;

	public function __construct(
		protected UserService $userService,
		protected AiBot $aiBot,
		protected TriggerService $triggerService,
		protected PortalService $portalService,
		protected CrmService $crmService,
		protected ChatManager $chatManager,
	)
	{
	}

	public function getMessage(?string $entityId = null): string
	{
		Loc::loadMessages(__FILE__);

		if (!empty($userName = $this->userService->getFirstName()))
		{
			return Loc::getMessage(
				'AI_ASSISTANT_ACTION_AFTER_CRM_MSG_MSGVER_2',
				[':USER_NAME' => $userName],
			) ?? '';
		}

		return Loc::getMessage('AI_ASSISTANT_ACTION_AFTER_CRM_MSG_WITHOUT_USER_NAME_MSGVER_1') ?? '';
	}

	public function shouldRunActionWithSkipCheckEmptyChat(TriggerInitDto $triggerInitDto): bool
	{
		$this->skipCheckForEmptyChatWithMarta();

		return $this->shouldRunAction($triggerInitDto);
	}

	protected function needCompleteAfterRun(): bool
	{
		return true;
	}

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		/*
		 * First line on purpose: the checks below reject the trigger for the user, and this method
		 * is also reached from ChatManager::getMessageForEmptyChat() bypassing RunnerService.
		 */
		if (!$this->isTooltipAllowed())
		{
			return false;
		}

		if (!Loader::includeModule('crm'))
		{
			return false;
		}

		if ($this->needCheckEmptyChatWithMarta && !$this->chatManager->isEmptyChat($triggerInitDto->userId))
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		if (
			$this->portalService->getPortalPresetCode() !== Crm::CODE
			|| !$this->crmService->isUserCrmAdmin($triggerInitDto->userId)
		)
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		if ($this->triggerService->getCountProgressForUser($triggerInitDto->userId) > 1)
		{
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		if (
			$this->triggerService->hasProgressForUserInStatus(
				$triggerInitDto->userId,
				FirstMsgCRMAction::class,
				ProgressStatusEnum::Completed,
			)
		)
		{
			return true;
		}

		return false;
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		$context = $this->getContextMessage();

		$hintDto = new HintDto(
			$userId,
			'FirstMsgAfterCRMAction',
			'',
			$context,
			$this->getMessage(),
			false,
			(string)$progressId,
			'FirstMsgSocialAction',
			['triggerCode' => static::getCode()],
			30,
		);

		if (!Feature::getInstance()->isBitrixGptV2Available())
		{
			$this->aiBot->onInstantMessageTrigger($hintDto);
		}
		else
		{
			$this->aiBot->onTriggerHandler($hintDto);
		}

		return true;
	}

	private function getContextMessage(): string
	{
		$copilotName = $this->isBitrixGptV2TriggersEnabled()
			? (new CopilotNameService())->getCopilotName()
			: null;

		$userName = $this->userService->getFirstName();

		if ($copilotName !== null)
		{
			$replacements = ['#COPILOT_NAME#' => $copilotName];

			if (!empty($userName))
			{
				return Loc::getMessage(
					'AI_ASSISTANT_ACTION_AFTER_CRM_CONTEXT_REDESIGN',
					array_merge($replacements, [':USER_NAME' => $userName]),
				) ?? '';
			}

			return Loc::getMessage(
				'AI_ASSISTANT_ACTION_AFTER_CRM_CONTEXT_WITHOUT_USER_NAME_REDESIGN',
				$replacements,
			) ?? '';
		}

		if (!empty($userName))
		{
			return Loc::getMessage(
				'AI_ASSISTANT_ACTION_AFTER_CRM_CONTEXT',
				[':USER_NAME' => $userName],
			) ?? '';
		}

		return Loc::getMessage('AI_ASSISTANT_ACTION_AFTER_CRM_CONTEXT_WITHOUT_USER_NAME') ?? '';
	}

	protected function skipCheckForEmptyChatWithMarta(): void
	{
		$this->needCheckEmptyChatWithMarta = false;
	}
}
