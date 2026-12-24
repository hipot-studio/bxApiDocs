<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent\SyncConflict;

use Bitrix\Disk\Infrastructure\Agent\BaseDiskAgent;
use Bitrix\Disk\Infrastructure\Agent\RunResult;
use Bitrix\Disk\Internal\Model\SyncConflictCopyTable;
use Bitrix\Disk\Internal\Repository\SyncConflictCopyRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Throwable;

/**
 * Drops the expectations of sync conflict copies no copy came for: they are of no use after the window of linking,
 * and a day is kept so that a late look into a row is still possible. Links to uploaded copies stay.
 */
class ConflictCopyCleanupAgent extends BaseDiskAgent
{
	private const KEEP_SECONDS = 86400;
	private const PORTION = 1000;
	private const PORTIONS_PER_RUN = 10;

	private readonly SyncConflictCopyRepository $repository;

	public function __construct(?SyncConflictCopyRepository $repository = null)
	{
		$this->repository = $repository ?? new SyncConflictCopyRepository();
	}

	protected function runInternal(): RunResult
	{
		try
		{
			if (!Application::getConnection()->isTableExists(SyncConflictCopyTable::getTableName()))
			{
				return new RunResult(true);
			}

			$before = (new DateTime())->add('-' . self::KEEP_SECONDS . ' seconds');
			for ($portion = 0; $portion < self::PORTIONS_PER_RUN; $portion++)
			{
				if ($this->repository->deleteOpenExpectationsBefore($before, self::PORTION) < self::PORTION)
				{
					break;
				}
			}
		}
		catch (Throwable $exception)
		{
			LoggerFactory::create('sync_conflict')->error('Sync conflict copy cleanup failed: {message}', [
				'message' => $exception->getMessage(),
			]);
		}

		return new RunResult(true);
	}
}
