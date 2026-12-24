<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Service\GuardService;
use Bitrix\AiAssistant\Trigger\Action\BaseAction;
use Bitrix\AiAssistant\Trigger\Enum\ModulesEnum;
use Bitrix\AiAssistant\Trigger\Enum\RestartRuleEnum;
use Bitrix\AiAssistant\Trigger\Repository\TriggerRepository;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ObjectNotFoundException;
use Psr\Container\NotFoundExceptionInterface;

abstract class BaseService
{
	protected function getTriggerActionByClassName(string $classNameTrigger, string $moduleName): ?BaseAction
	{
		try
		{
			if (!Loader::includeModule($moduleName))
			{
				return null;
			}
		}
		catch (LoaderException)
		{
			return null;
		}

		if (!class_exists($classNameTrigger) || !is_subclass_of($classNameTrigger, BaseAction::class))
		{
			return null;
		}

		try
		{
			return ServiceLocator::getInstance()->get($classNameTrigger);
		}
		catch (NotFoundExceptionInterface|ObjectNotFoundException)
		{
			return null;
		}
	}

	public function getUrlWithoutDigits(string $url): string
	{
		return (string)preg_replace('/\d+/', '', $url);
	}

	public function getModuleByUrl(string $url): ?ModulesEnum
	{
		$crmPattern = '#^/crm/(lead|deal)/((kanban|list|category|activity|details|calendar)/)?#';
		preg_match_all($crmPattern, $url, $matches, PREG_SET_ORDER);
		if (!empty($matches))
		{
			return ModulesEnum::Crm;
		}

		if (str_starts_with($url, '/bizprocdesigner/editor'))
		{
			return ModulesEnum::BizprocDesigner;
		}

		return null;
	}

	protected function getTriggerInitDto(
		int $triggerId,
		string $classWork,
		string $moduleName,
		int $userId,
		int $status
	): TriggerInitDto
	{
		return new TriggerInitDto($triggerId, $classWork, $moduleName, $userId, $status);
	}

	public function getTriggerInitDtoByProgressId(int $progressId): ?TriggerInitDto
	{
		$triggerData = $this->getTriggerRepository()->getBasicDataByProgressId($progressId);

		if (
			empty($triggerData['ID'])
			|| empty($triggerData['CLASS_FOR_WORK'])
			|| empty($triggerData['MODULE_NAME'])
			|| empty($triggerData['USER_ID'])
			|| empty($triggerData['STATUS'])
		)
		{
			return null;
		}

		$triggerInitDto = $this->getTriggerInitDto(
			(int)$triggerData['ID'],
			$triggerData['CLASS_FOR_WORK'],
			$triggerData['MODULE_NAME'],
			(int)$triggerData['USER_ID'],
			(int)$triggerData['STATUS']
		);

		if (!empty($triggerData['RESTART_RULE']) && !empty($triggerData['RESTART_TIME_VALUE']))
		{
			$restartRule = $this->getRuleFromString($triggerData['RESTART_RULE']);

			if ($restartRule !== null)
			{
				$triggerInitDto->setRestartData(
					$restartRule,
					(int)$triggerData['RESTART_TIME_VALUE']
				);
			}
		}

		return $triggerInitDto;
	}

	protected function getRuleFromString(string $value): ?RestartRuleEnum
	{
		if (empty($value))
		{
			return null;
		}

		return RestartRuleEnum::tryFrom($value);
	}

	protected function getTriggerRepository(): TriggerRepository
	{
		return ServiceLocator::getInstance()->get(TriggerRepository::class);
	}

	protected function getConnection(): \Bitrix\Main\Data\Connection|\Bitrix\Main\DB\Connection
	{
		return Application::getConnection();
	}

	protected function isActiveAiAssistant()
	{
		return ServiceLocator::getInstance()->get(GuardService::class)->canUseMarta();
	}
}
