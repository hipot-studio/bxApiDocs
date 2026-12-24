<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Repository;

use Bitrix\AiAssistant\RequestTemplate\Access\VisibilityScope;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateUsageTable;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * The launches of a user: what was run last and what is run often.
 *
 * Both sections read the rows joined to the record under {@see VisibilityScope} and cut the list
 * only after that, so a record taken off the air frees its slot instead of holding it (ADR 3.2).
 * A caller that shows only some of the visible records - those with a text in the language of the
 * reader - passes their keys, and the limit is applied among them as well.
 * The join is a runtime one: the table stores TEMPLATE_KEY and declares no relation of its own, so
 * that a reload of the system set cannot orphan a counter.
 */
final class UsageRepository
{
	/**
	 * The window both the reading of the frequent ones and the pruning of the marks live by. One
	 * constant, because a write that pruned a shorter window than a read counts would quietly
	 * lower the numbers.
	 */
	public const WINDOW_DAYS = 30;

	private const SECONDS_IN_DAY = 86400;
	private const TEMPLATE_ALIAS = 'TEMPLATE';

	private readonly VisibilityScope $visibilityScope;

	public function __construct(?VisibilityScope $visibilityScope = null)
	{
		$this->visibilityScope = $visibilityScope ?? new VisibilityScope();
	}

	/**
	 * @param string[]|null $amongKeys the only records that may take a place; null means any visible
	 * @return string[] the keys of the records run last, newest first
	 */
	public function findRecent(int $userId, int $limit, ?array $amongKeys = null): array
	{
		if ($userId < 1 || $limit < 1 || $amongKeys === [])
		{
			return [];
		}

		$query = $this->visibleUsageQuery($userId)
			->setSelect(['TEMPLATE_KEY'])
			->whereNotNull('LAST_RUN_AT')
			->setOrder(['LAST_RUN_AT' => 'DESC', 'ID' => 'DESC'])
			->setLimit($limit)
		;
		if ($amongKeys !== null)
		{
			$query->whereIn('TEMPLATE_KEY', array_values($amongKeys));
		}
		$rows = $query->fetchAll();

		return array_map(static fn(array $row): string => (string)$row['TEMPLATE_KEY'], $rows);
	}

	/**
	 * The window is counted here and not at write time: pruning on write is an optimization, and a
	 * row that was not pruned must not report more runs than it really has.
	 *
	 * @param string[]|null $amongKeys the only records that may take a place; null means any visible
	 * @return string[] the keys of the records run at least $minRuns times within the window,
	 *                  the most run first and, at a draw, the one run last
	 */
	public function findFrequent(int $userId, int $minRuns, int $days, int $limit, ?array $amongKeys = null): array
	{
		if ($userId < 1 || $minRuns < 1 || $days < 1 || $limit < 1 || $amongKeys === [])
		{
			return [];
		}

		$allowed = $amongKeys === null ? null : array_fill_keys($amongKeys, true);

		$since = $this->windowStart($days);
		$rows = $this->visibleUsageQuery($userId)
			->setSelect(['TEMPLATE_KEY', 'RUNS_RECENT', 'LAST_RUN_AT'])
			// A row whose last run is older than the window has no mark inside it either.
			->where('LAST_RUN_AT', '>=', $since)
			->setOrder(['LAST_RUN_AT' => 'DESC'])
			->fetchAll()
		;

		$frequent = [];
		foreach ($rows as $row)
		{
			if ($allowed !== null && !isset($allowed[(string)$row['TEMPLATE_KEY']]))
			{
				continue;
			}

			$runs = count($this->marksSince($row['RUNS_RECENT'], $since));
			if ($runs < $minRuns)
			{
				continue;
			}

			$lastRunAt = $row['LAST_RUN_AT'];
			$frequent[] = [
				'key' => (string)$row['TEMPLATE_KEY'],
				'runs' => $runs,
				'lastRunAt' => $lastRunAt instanceof DateTime ? $lastRunAt->getTimestamp() : 0,
			];
		}

		usort(
			$frequent,
			static fn(array $left, array $right): int => $right['runs'] <=> $left['runs']
				?: $right['lastRunAt'] <=> $left['lastRunAt'],
		);

		return array_slice(array_column($frequent, 'key'), 0, $limit);
	}

	/**
	 * Adds the mark of a launch and grows the all-time counter. The marks of the window have no
	 * limit: cutting them would change not the order of the frequent records but their very
	 * composition, and mediumtext does not ask for a limit.
	 *
	 * Two launches of one record may arrive at once. The row is first ensured by a merge over the
	 * unique pair, so neither of them fails on a row the other has just added, and then read under
	 * a lock, so neither of them loses the mark of the other.
	 */
	public function registerRun(int $userId, string $key, DateTime $at): Result
	{
		$result = new Result();
		if ($userId < 1 || $key === '')
		{
			return $result->addError(new Error('A run is registered for a user and a key.'));
		}

		try
		{
			return Transaction::run(function () use ($userId, $key, $at): Result {
				$this->ensureUsageRow($userId, $key);
				$row = $this->lockUsageRow($userId, $key);

				$marks = $this->marksSince($row['RUNS_RECENT'] ?? null, $this->windowStart(self::WINDOW_DAYS));
				$marks[] = $at->getTimestamp();
				sort($marks);

				return RequestTemplateUsageTable::update((int)$row['ID'], [
					'RUNS_RECENT' => Json::encode($marks),
					'LAST_RUN_AT' => $at,
					'RUN_COUNT' => (int)$row['RUN_COUNT'] + 1,
				]);
			});
		}
		catch (SqlQueryException)
		{
			return $result->addError(new Error('The run was not registered.'));
		}
	}

	/** A no-op on a row that is already there, whoever wrote it. */
	private function ensureUsageRow(int $userId, string $key): void
	{
		$connection = Application::getConnection();
		$queries = $connection->getSqlHelper()->prepareMerge(
			RequestTemplateUsageTable::getTableName(),
			['USER_ID', 'TEMPLATE_KEY'],
			[
				'USER_ID' => $userId,
				'TEMPLATE_KEY' => $key,
				'RUN_COUNT' => 0,
				'RUNS_RECENT' => '[]',
			],
			['USER_ID' => $userId],
		);

		foreach ($queries as $query)
		{
			$connection->queryExecute($query);
		}
	}

	/**
	 * A locking read: it sees the row as the launch that held it last has left it, whatever
	 * snapshot the transaction was started with. The ORM builds the query and has no clause for
	 * the lock, so the clause is appended.
	 *
	 * @return array<string, mixed>
	 */
	private function lockUsageRow(int $userId, string $key): array
	{
		$sql = RequestTemplateUsageTable::query()
			->setSelect(['ID', 'RUN_COUNT', 'RUNS_RECENT'])
			->where('USER_ID', $userId)
			->where('TEMPLATE_KEY', $key)
			->getQuery()
		;

		$row = Application::getConnection()->query($sql . ' FOR UPDATE')->fetch();
		if (!is_array($row))
		{
			throw new SqlQueryException('The counter row is missing right after its merge.');
		}

		return array_change_key_case($row, CASE_UPPER);
	}

	private function visibleUsageQuery(int $userId): Query
	{
		return RequestTemplateUsageTable::query()
			->registerRuntimeField(new Reference(
				self::TEMPLATE_ALIAS,
				RequestTemplateTable::class,
				Join::on('this.TEMPLATE_KEY', 'ref.TEMPLATE_KEY'),
				['join_type' => Join::TYPE_INNER],
			))
			->where('USER_ID', $userId)
			->where($this->visibilityScope->buildCondition($userId, self::TEMPLATE_ALIAS . '.'))
		;
	}

	/**
	 * @param mixed $runsRecent the stored json of the marks
	 * @return int[] the marks inside the window, oldest first
	 */
	private function marksSince($runsRecent, DateTime $since): array
	{
		if (!is_string($runsRecent) || trim($runsRecent) === '')
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($runsRecent);
		}
		catch (ArgumentException)
		{
			return [];
		}

		if (!is_array($decoded))
		{
			return [];
		}

		$border = $since->getTimestamp();
		$marks = [];
		foreach ($decoded as $mark)
		{
			if (is_numeric($mark) && (int)$mark >= $border)
			{
				$marks[] = (int)$mark;
			}
		}

		sort($marks);

		return $marks;
	}

	private function windowStart(int $days): DateTime
	{
		return DateTime::createFromTimestamp(time() - $days * self::SECONDS_IN_DAY);
	}
}
