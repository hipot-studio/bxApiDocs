<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Core\Enum\ScenarioCompletedStatus;
use Bitrix\AiAssistant\Definition\DefinitionProvider;
use Bitrix\AiAssistant\Definition\Scenario\BaseScenario;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Throwable;

class CompleteScenario extends BaseCommand
{
	protected function validate(): bool
	{
		if (!isset($this->args['status']) || !is_string($this->args['status']))
		{
			return false;
		}

		if (!isset($this->args['scenarioId']) || !is_string($this->args['scenarioId']))
		{
			return false;
		}

		if (!isset($this->args['moduleId']) || !is_string($this->args['moduleId']))
		{
			return false;
		}

		return true;
	}

	protected function process(): void
	{
		$scenarioId = $this->args['scenarioId'];
		$moduleId = $this->args['moduleId'];

		if (empty($moduleId) || empty($scenarioId))
		{
			return;
		}

		$status = ScenarioCompletedStatus::tryFrom($this->args['status']);
		$scenarioClassName = $this->getDefinitionProvider()->getScenarioClass($moduleId, $scenarioId);

		if (!is_string($scenarioClassName))
		{
			return;
		}

		if (!$status instanceof ScenarioCompletedStatus)
		{
			return;
		}

		try
		{
			$scenario = $this->getScenarioInstance($moduleId, $scenarioClassName);
			$scenario?->onScenarioCompleted($this->chatContext, $status);
		}
		catch (Throwable)
		{
			return;
		}
	}

	protected function getDefinitionProvider(): DefinitionProvider
	{
		return ServiceLocator::getInstance()->get(DefinitionProvider::class);
	}

	private function getScenarioInstance(string $moduleId, string $scenarioClassName): ?BaseScenario
	{
		try
		{
			Loader::requireModule($moduleId);
		}
		catch (LoaderException $e)
		{
			return null;
		}

		if (!class_exists($scenarioClassName) || !is_subclass_of($scenarioClassName, BaseScenario::class))
		{
			return null;
		}

		return ServiceLocator::getInstance()->get($scenarioClassName);
	}
}
