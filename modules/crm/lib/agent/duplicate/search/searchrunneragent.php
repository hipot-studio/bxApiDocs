<?php

declare(strict_types=1);

namespace Bitrix\Crm\Agent\Duplicate\Search;

use Bitrix\Crm\Agent\AgentBase;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchRunner;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchBucketStorage;

/**
 * Runs one pass of the duplicate search queue per invocation and reschedules itself: MIN_PERIOD
 * while the queue holds an active run, IDLE_PERIOD once it is empty. `doRun()` returns true on
 * every branch — an empty queue is a reason to slow down, never a reason to stop being an agent,
 * because nothing on the portal would ever put it back on the schedule.
 */
final class SearchRunnerAgent extends AgentBase
{
	private const MIN_PERIOD = 6;
	private const IDLE_PERIOD = 300;

	public static function doRun(): bool
	{
		$instance = new self();

		try
		{
			$runs = new SearchRunRepository();
			$cleanupRunId = $runs->nextFullCleanupRunId();
			if ($cleanupRunId !== null)
			{
				(new SearchBucketStorage())->cleanupPage($cleanupRunId, 'replacement', 0, true);
			}
			(new SearchRunner())->runPass();

			$hasWork = $runs->hasActiveRuns() || $runs->nextFullCleanupRunId() !== null;
			$instance->setExecutionPeriod($hasWork ? self::MIN_PERIOD : self::IDLE_PERIOD);
		}
		catch (\Throwable $exception)
		{
			// Returning false here would delete the agent from the whole portal, and nothing
			// would recreate it: a failed pass is never a reason to stop being an agent. Covering
			// hasActiveRuns() too: left outside, a transient failure there would skip
			// setExecutionPeriod() and leave the schedule wherever the previous run left it instead
			// of picking a period for this one.
			$instance->logFailure($exception);
		}

		return true;
	}

	public static function getAgentName(): string
	{
		return self::class . '::run();';
	}

	public static function isRegistered(): bool
	{
		// CAgent::GetList() parses its filter by a fixed switch over known keys: NAME gives a LIKE,
		// =NAME an exact match, and an unknown key such as @NAME is silently dropped — which would
		// leave MODULE_ID='crm' AND ACTIVE='Y' and answer true for any live crm agent.
		$row = \CAgent::GetList(['ID' => 'DESC'], [
			'MODULE_ID' => 'crm',
			'ACTIVE' => 'Y',
			'NAME' => static::class . '::run(%',
		])->Fetch();

		return is_array($row);
	}

	private function logFailure(\Throwable $exception): void
	{
		// The context array ends up cloned by the ORM on its way into the log table
		// (Bitrix\Main\Type\Collection::clone()), and Throwable::__clone() is private: passing the
		// exception object itself here would crash the very code meant to report the failure.
		Container::getInstance()->getLogger('Agent')->error(
			static::class . ': pass failed: {message}',
			['message' => $exception->getMessage()],
		);
	}
}

