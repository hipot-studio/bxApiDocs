<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\BackgroundAgent;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\ScheduledTask\Service\ScheduledTaskDispatcher;
use Bitrix\Main\DI\ServiceLocator;

final class ScheduledTaskDispatcherAgent
{
	private const MAX_DISPATCH_BATCHES = 10;
	private const DISPATCH_TIME_BUDGET_SECONDS = 20.0;

	private const AGENT_NAME = 'Bitrix\\AiAssistant\\ScheduledTask\\BackgroundAgent'
		. '\\ScheduledTaskDispatcherAgent::run();';

	public static function run(
		?ScheduledTaskDispatcher $dispatcher = null,
		?Feature $feature = null,
		?callable $clock = null,
	): string
	{
		$feature ??= Feature::getInstance();
		$featureEnabled = $feature->isScheduledTasksEnabled();
		$dispatcher ??= ServiceLocator::getInstance()->get(ScheduledTaskDispatcher::class);
		if (!$featureEnabled && !$dispatcher->hasStoredTasks())
		{
			return self::AGENT_NAME;
		}

		$dispatcher->recover();
		if ($featureEnabled)
		{
			$clock ??= static fn(): float => hrtime(true) / 1_000_000_000;
			$startedAt = $clock();

			for ($batch = 0; $batch < self::MAX_DISPATCH_BATCHES; $batch++)
			{
				$processed = $dispatcher->dispatch();
				if ($processed === 0)
				{
					break;
				}

				if ($clock() - $startedAt >= self::DISPATCH_TIME_BUDGET_SECONDS)
				{
					break;
				}
			}
		}

		return self::AGENT_NAME;
	}
}
