<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Model\AutomationStat\ForgottenBulkJobTable;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;

/**
 * Stepper deletes the jobs of the bulk actions over the forgotten processes that were not touched for a day, in
 * any status: the outcome of a done job is read by the page within minutes, and a running job that has not moved
 * for a day is stuck - its background is gone, and nobody will read it either.
 */
class ForgottenBulkJobCleanupAgent extends Stepper
{
	public const RETENTION_SECONDS = 86400;

	private const RECORD_LIMIT = 100;

	protected static $moduleId = 'bizproc';

	/**
	 * Run stepper as agent, for periodic runs.
	 */
	public static function runAgent(): string
	{
		self::bind(0);

		return __METHOD__ . '();';
	}

	/**
	 * @inheritDoc
	 */
	public function execute(array &$option)
	{
		$deletedCount = self::deleteExpired(self::RECORD_LIMIT);

		return $deletedCount < self::RECORD_LIMIT ? self::FINISH_EXECUTION : self::CONTINUE_EXECUTION;
	}

	/**
	 * Deletes at most $limit expired jobs and reports how many it took. Every job read is deleted, so the next
	 * pass starts where this one stopped without a cursor.
	 */
	public static function deleteExpired(int $limit): int
	{
		$expiredBefore = DateTime::createFromTimestamp(time() - self::RETENTION_SECONDS);

		$rows = ForgottenBulkJobTable::query()
			->setSelect(['ID'])
			->where('MODIFIED', '<', $expiredBefore)
			->setLimit($limit)
			->fetchAll()
		;

		if ($rows === [])
		{
			return 0;
		}

		ForgottenBulkJobTable::deleteByFilter(['@ID' => array_column($rows, 'ID')]);

		return count($rows);
	}
}
