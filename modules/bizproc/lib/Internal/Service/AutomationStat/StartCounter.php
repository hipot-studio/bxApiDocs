<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Internal\Model\AutomationStat\AutomationDailyStatTable;
use Bitrix\Bizproc\Internal\Service\StartStat\PortalDate;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * A started process, counted into the bucket of its template and of the portal day it started on.
 *
 * The counter is derived statistics of the automation and never a part of the start, so the whole body is
 * guarded: an unusable template id, a table that is not there, a rejected write - each of them ends as a
 * warning in the log and leaves the start alone. A process that failed after its state was created stays
 * counted: the state is not rolled back either, and the metric of runs answers about started processes.
 *
 * Writing the bucket and taking the logger are separate methods so that a test double can make each of
 * them fail; nothing else is meant to be overridden.
 */
class StartCounter
{
	private const LOGGER_ID = 'bizproc.automation_stat';

	private ?LoggerInterface $logger = null;

	/**
	 * @param DateTime $startedAt The moment the process started, which the portal day is taken from.
	 */
	public function record(int $templateId, DateTime $startedAt): void
	{
		try
		{
			if ($templateId <= 0)
			{
				return;
			}

			$this->incrementBucket($templateId, PortalDate::of($startedAt));
		}
		catch (Throwable $error)
		{
			$this->warn('Bizproc: a started process was not counted into the automation statistics', [
				'templateId' => $templateId,
				'error' => $error->getMessage(),
				'errorClass' => get_class($error),
			]);
		}
	}

	/**
	 * Two starts of one template and one day meet on the primary key, so the bucket is raised by a merge:
	 * parallel starts add up instead of fighting over the row, and the query stays the same on both
	 * supported databases. The price is that they serialize on the lock of that single row.
	 */
	protected function incrementBucket(int $templateId, Date $statDate): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = AutomationDailyStatTable::getTableName();

		$queries = $sqlHelper->prepareMerge(
			$tableName,
			['TEMPLATE_ID', 'STAT_DATE'],
			[
				'TEMPLATE_ID' => $templateId,
				'STAT_DATE' => $statDate,
				'STARTED_CNT' => 1,
			],
			[
				'STARTED_CNT' => new SqlExpression('?#.?# + ?i', $tableName, 'STARTED_CNT', 1),
			],
		);

		foreach ($queries as $query)
		{
			if ($query !== '')
			{
				$connection->queryExecute($query);
			}
		}
	}

	protected function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}

	/**
	 * @param array<string, mixed> $context Safe identifiers of the start only - never its parameters, its
	 * document or the values of its fields.
	 */
	private function warn(string $message, array $context): void
	{
		try
		{
			$this->getLogger()->warning($message, $context);
		}
		catch (Throwable)
		{
			// a broken log must not turn a skipped unit of statistics into a broken start
		}
	}
}
