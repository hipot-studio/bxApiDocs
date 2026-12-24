<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Trigger\Action\Service\CrmService;
use Bitrix\AiAssistant\Trigger\Action\Service\PortalService;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Crm\Service\Container;
use Bitrix\Intranet\UI\LeftMenu\Preset\Crm;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use CCrmOwnerType;

class FirstDealAction extends CopilotBaseAction
{
	public static function getCode(): string
	{
		return 'aiassistant.first-deal';
	}

	public function __construct(
		protected TracedLogger $tracedLogger,
	) {
	}

	protected function needCompleteAfterRun(): bool
	{
		return false;
	}

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		// First line on purpose: the checks below inactivate the portal-wide trigger row.
		if (!$this->isTooltipAllowed())
		{
			return false;
		}

		$triggerId = $triggerInitDto->triggerId;

		if (!Loader::includeModule('intranet') || !Loader::includeModule('crm'))
		{
			$this->tracedLogger->info('Cant load module');

			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		$preset = $this->getPortalService()?->getPortalPresetCode();
		if ($preset !== Crm::CODE)
		{
			$this->tracedLogger->info('Preset is not CRM');
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		if (!$this->getCrmService()->isUserCrmAdmin($triggerInitDto->userId))
		{
			// Per-user condition: rejecting it for the whole portal would hide the trigger from the
			// admins too, as soon as any non-admin pings a page.
			$this->tracedLogger->info('User is not CRM admin');
			$this->rejectTriggerForUser($triggerInitDto);

			return false;
		}

		$factory = Container::getInstance()->getFactory(CCrmOwnerType::Deal);

		if ($factory?->checkIfTotalItemsCountExceeded(0))
		{
			$this->tracedLogger->info('Deal already exists');
			$this->getTriggerRepository()->inactivate($triggerId);

			return false;
		}

		return true;
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		ServiceLocator::getInstance()->get(AiBot::class)->onTriggerHandler(
			new HintDto(
				$userId,
				'FirstDealAction',
				'',
				Loc::getMessage('AI_ASSISTANT_ACTION_FIRST_DEAL') ?? '',
				'',
				false,
				(string)$progressId,
				'empty_crm_setup', /** @see \Bitrix\AiAssistant\Scenario\EmptyCrmSetupScenario::getCode */
				['triggerCode' => static::getCode()],
				15,
			),
		);

		return true;
	}

	private function getPortalService(): PortalService
	{
		return ServiceLocator::getInstance()->get(PortalService::class);
	}

	private function getCrmService(): CrmService
	{
		return ServiceLocator::getInstance()->get(CrmService::class);
	}
}
