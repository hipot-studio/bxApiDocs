<?php

declare(strict_types=1);

namespace Bitrix\Crm\Agent\Duplicate\Search;

use Bitrix\Crm\Agent\AgentBase;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchKeyRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchBucketStorage;

/**
 * Cleanup of intermediate keys and counters older than KEY_TTL (two days), counted from a
 * run's UPDATED_AT and skipping active runs
 * ({@see \Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus::activeValues()}). The agent runs
 * frequently while cleanup is pending and daily when idle.
 */
final class SearchKeyCleanerAgent extends AgentBase
{
	private const KEY_TTL = 172800;
	private const ACTIVE_PERIOD = 6;
	private const IDLE_PERIOD = 86400;
	/**
	 * @param int[]|null $runIds null sweeps all runs; an explicit list scopes maintenance to those runs.
	 */
	public static function doRun(?array $runIds = null): bool
	{
		$instance = new self();

		try
		{
			(new SearchKeyRepository())->deleteExpired(self::KEY_TTL, $runIds);
			$runs = new SearchRunRepository();
			$runs->deleteExpiredResults(SearchRunRepository::RESULT_TTL_SECONDS, $runIds);
			$hasWork = (new SearchBucketStorage())->getExpiredRunIds(time() - self::KEY_TTL, $runIds) !== []
				|| $runs->hasPendingCleanupWork();
			$instance->setExecutionPeriod($hasWork ? self::ACTIVE_PERIOD : self::IDLE_PERIOD);
		}
		catch (\Throwable $exception)
		{
			// Same contract as the runner agent: returning false would delete the agent from the portal.
			$instance->logFailure($exception);
			$instance->setExecutionPeriod(self::ACTIVE_PERIOD);
		}

		return true;
	}

	public static function getAgentName(): string
	{
		return self::class . '::run();';
	}

	public static function isRegistered(): bool
	{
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

