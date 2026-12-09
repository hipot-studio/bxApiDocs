<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\Collections\DebugSessionCollection;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Exception\Debugger\DebuggerException;
use Bitrix\Bizproc\Internal\Exception\Debugger\PersistenceException;
use Bitrix\Bizproc\Internal\Model\Debugger\DebugSessionTable;
use Bitrix\Bizproc\Internal\Model\Debugger\DebugTraceTable;
use Bitrix\Bizproc\Internal\Model\Debugger\EO_DebugSession;
use Bitrix\Bizproc\Internal\Repository\Mapper\DebugSessionOrmMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\DebugTraceOrmMapper;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\ORM\Query\QueryHelper;
use Bitrix\Main\Provider\Params\FilterInterface;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;
use Exception;
use Throwable;

final class DebugSessionRepository implements DebugSessionRepositoryInterface
{
	private DebugSessionOrmMapper $debugSessionOrmMapper;
	private DebugTraceOrmMapper $debugTraceOrmMapper;
	private TestRunNodeSnapshotRepository $snapshotRepository;

	public function __construct(
		?DebugSessionOrmMapper $debugSessionOrmMapper = new DebugSessionOrmMapper(),
		?DebugTraceOrmMapper $debugTraceOrmMapper = new DebugTraceOrmMapper(),
		?TestRunNodeSnapshotRepository $snapshotRepository = null,
	)
	{
		$this->debugSessionOrmMapper = $debugSessionOrmMapper;
		$this->debugTraceOrmMapper = $debugTraceOrmMapper;
		$this->snapshotRepository = $snapshotRepository ?? new TestRunNodeSnapshotRepository();
	}

	private const SUMMARY_SELECT = [
		'ID' => 'ID',
		'USER_ID' => 'USER_ID',
		'TEMPLATE_ID' => 'TEMPLATE_ID',
		'START_TIME' => 'START_TIME',
		'END_TIME' => 'END_TIME',
	];

	public function findFailedStartSummary(int $id, int $userId, int $templateId): ?array
	{
		$rows = $this->readSummaryRows(
			DebugSessionTable::query()
				->setSelect(self::SUMMARY_SELECT + ['METADATA' => 'METADATA'])
				->where('ID', $id)
				->where('USER_ID', $userId)
				->where('TEMPLATE_ID', $templateId)
				->whereNotNull('END_TIME')
				->setLimit(1),
		);
		$row = $rows[0] ?? null;

		return $row !== null && $this->isFailedSummary($row) ? $row : null;
	}

	/** Returns raw, eligible rows and a bounded continuation; never loads a Session or its traces. */
	public function getFailedStartSummaryPage(
		int $userId,
		int $templateId,
		?array $state,
		int $limit,
	): array
	{
		if ($userId <= 0 || $templateId <= 0 || $limit < 1 || $limit > 100)
		{
			throw new ArgumentException('Invalid summary arguments.');
		}
		if ($state !== null)
		{
			$this->validateSummaryState($state);
		}
		$items = [];
		if (($state['mode'] ?? null) === 'large-group')
		{
			return $this->readLargeSummaryGroup($userId, $templateId, $state, $limit);
		}

		$exactUsed = false;
		if (($state['mode'] ?? null) === 'small-group')
		{
			$exactUsed = true;
			$rows = $this->readExactSummaryGroup($userId, $templateId, $state);
			if (count($rows) === 201)
			{
				return $this->enterLargeSummaryGroup($userId, $templateId, $state, $limit);
			}
			if (!$this->consumeSmallSummaryGroup($rows, $state, $items, $limit))
			{
				return ['items' => $items, 'state' => $state];
			}
			$state = $this->summaryState('pair', $state);
		}

		$rows = $this->readOrdinarySummaryBatch($userId, $templateId, $state);
		$hasBoundary = count($rows) === 201;
		$groups = [];
		foreach ($rows as $row)
		{
			$key = $row['END_TIME'] . ':' . $row['START_TIME'];
			$groups[$key][] = $row;
		}
		$lastKey = array_key_last($groups);
		$completed = false;
		foreach ($groups as $key => $group)
		{
			$pair = $this->summaryState('small-group', $group[0]);
			if ($hasBoundary && $key === $lastKey)
			{
				if ($completed)
				{
					return ['items' => $items, 'state' => $state];
				}
				if ($exactUsed)
				{
					return ['items' => $items, 'state' => $pair];
				}
				$group = $this->readExactSummaryGroup($userId, $templateId, $pair);
				if (count($group) === 201)
				{
					$page = $this->enterLargeSummaryGroup($userId, $templateId, $pair, $limit - count($items));

					return ['items' => [...$items, ...$page['items']], 'state' => $page['state']];
				}
				if (!$this->consumeSmallSummaryGroup($group, $pair, $items, $limit))
				{
					return ['items' => $items, 'state' => $pair];
				}

				return ['items' => $items, 'state' => $this->summaryState('pair', $pair)];
			}
			if (!$this->consumeSmallSummaryGroup($group, $pair, $items, $limit))
			{
				return ['items' => $items, 'state' => $pair];
			}
			$completed = true;
			$state = $this->summaryState('pair', $pair);
		}

		return ['items' => $items, 'state' => null];
	}

	private function readOrdinarySummaryBatch(int $userId, int $templateId, ?array $state): array
	{
		if ($state === null)
		{
			return $this->readSummaryRows($this->createClosedSummaryQuery($userId, $templateId));
		}
		$sameEnd = $this->createClosedSummaryQuery($userId, $templateId)
			->where('END_TIME', '=', $this->summaryDecimalExpression($state['end']))
			->where('START_TIME', '<', $this->summaryDecimalExpression($state['start']))
		;
		$olderEnd = $this->createClosedSummaryQuery($userId, $templateId)
			->where('END_TIME', '<', $this->summaryDecimalExpression($state['end']))
		;
		$rows = [...$this->readSummaryRows($sameEnd), ...$this->readSummaryRows($olderEnd)];
		usort($rows, function(array $left, array $right): int {
			return $this->compareSummaryDecimal($right['END_TIME'], $left['END_TIME'])
				?: $this->compareSummaryDecimal($right['START_TIME'], $left['START_TIME']);
		});

		return array_slice($rows, 0, 201);
	}

	private function readExactSummaryGroup(int $userId, int $templateId, array $state): array
	{
		return $this->readSummaryRows(
			DebugSessionTable::query()
				->setSelect(self::SUMMARY_SELECT + ['METADATA' => 'METADATA'])
				->where('USER_ID', $userId)
				->where('TEMPLATE_ID', $templateId)
				->where('END_TIME', '=', $this->summaryDecimalExpression($state['end']))
				->where('START_TIME', '=', $this->summaryDecimalExpression($state['start']))
				->setLimit(201),
		);
	}

	private function consumeSmallSummaryGroup(array $rows, array &$state, array &$items, int $limit): bool
	{
		usort($rows, fn(array $left, array $right): int => $this->compareSummaryId($right['ID'], $left['ID']));
		foreach ($rows as $row)
		{
			if ($state['lastId'] !== null && $this->compareSummaryId($row['ID'], $state['lastId']) >= 0)
			{
				continue;
			}
			$state['lastId'] = $row['ID'];
			if ($this->isFailedSummary($row))
			{
				$items[] = $row;
				if (count($items) === $limit)
				{
					return false;
				}
			}
		}

		return true;
	}

	private function enterLargeSummaryGroup(int $userId, int $templateId, array $state, int $limit): array
	{
		$result = DebugSessionTable::query()
			->setSelect(['ID' => 'ID'])
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->exec()
		;
		$row = $result->fetchRaw();
		if ($row === false)
		{
			return ['items' => [], 'state' => $this->summaryState('pair', $state)];
		}
		$state['mode'] = 'large-group';
		$state['highWater'] = $this->normalizeSummaryId($row['ID']);

		return $this->readLargeSummaryGroup($userId, $templateId, $state, $limit);
	}

	private function readLargeSummaryGroup(int $userId, int $templateId, array $state, int $limit): array
	{
		$query = DebugSessionTable::query()
			->setSelect(self::SUMMARY_SELECT)
			->where('ID', '<=', (int)$state['highWater'])
			->setOrder(['ID' => 'DESC'])
			->setLimit(200)
		;
		if ($state['lastId'] !== null)
		{
			$query->where('ID', '<', (int)$state['lastId']);
		}
		$window = $this->readSummaryRows($query);
		$matchedIds = [];
		foreach ($window as $row)
		{
			if ($this->matchesSummaryPair($row, $userId, $templateId, $state))
			{
				$matchedIds[] = (int)$row['ID'];
			}
		}
		$rows = [];
		if ($matchedIds !== [])
		{
			$rows = $this->readSummaryRows(
				DebugSessionTable::query()
					->setSelect(self::SUMMARY_SELECT + ['METADATA' => 'METADATA'])
					->whereIn('ID', $matchedIds),
			);
		}

		return $this->mergeLargeSummaryWindow($window, $rows, $userId, $templateId, $state, $limit);
	}

	private function mergeLargeSummaryWindow(
		array $window,
		array $rows,
		int $userId,
		int $templateId,
		array $state,
		int $limit,
	): array
	{
		$byId = [];
		foreach ($rows as $row)
		{
			if ($this->matchesSummaryPair($row, $userId, $templateId, $state) && $this->isFailedSummary($row))
			{
				$byId[$row['ID']] = $row;
			}
		}
		$items = [];
		foreach ($window as $row)
		{
			$state['lastId'] = $row['ID'];
			if (isset($byId[$row['ID']]))
			{
				$items[] = $byId[$row['ID']];
				if (count($items) === $limit)
				{
					return ['items' => $items, 'state' => $state];
				}
			}
		}
		if (count($window) < 200)
		{
			$state = $this->summaryState('pair', $state);
		}

		return ['items' => $items, 'state' => $state];
	}

	private function matchesSummaryPair(array $row, int $userId, int $templateId, array $state): bool
	{
		return (int)$row['USER_ID'] === $userId
			&& (int)$row['TEMPLATE_ID'] === $templateId
			&& $row['END_TIME'] === $state['end']
			&& $row['START_TIME'] === $state['start'];
	}

	private function isFailedSummary(array $row): bool
	{
		try
		{
			$metadata = Json::decode($row['METADATA'] ?? '[]');
		}
		catch (ArgumentException)
		{
			return false;
		}

		return is_array($metadata) && DebugSession::mapFromArray(['metadata' => $metadata])->isStartFailed();
	}

	private function readSummaryRows(Query $query): array
	{
		$result = $query->exec();
		$rows = [];
		while ($row = $result->fetchRaw())
		{
			$row['ID'] = $this->normalizeSummaryId($row['ID']);
			$row['START_TIME'] = $this->normalizeSummaryDecimal($row['START_TIME']);
			$row['END_TIME'] = $row['END_TIME'] === null ? null : $this->normalizeSummaryDecimal($row['END_TIME']);
			$rows[] = $row;
		}

		return $rows;
	}

	private function summaryState(string $mode, array $row): array
	{
		return [
			'mode' => $mode,
			'end' => $row['end'] ?? $row['END_TIME'],
			'start' => $row['start'] ?? $row['START_TIME'],
			'lastId' => null,
			'highWater' => null,
		];
	}

	private function validateSummaryState(array $state): void
	{
		if (array_keys($state) !== ['mode', 'end', 'start', 'lastId', 'highWater']
			|| !in_array($state['mode'], ['pair', 'small-group', 'large-group'], true)
			|| !is_string($state['end']) || !is_string($state['start'])
			|| $this->normalizeSummaryDecimal($state['end']) !== $state['end']
			|| $this->normalizeSummaryDecimal($state['start']) !== $state['start'])
		{
			throw new ArgumentException('Invalid summary cursor.', 'cursor');
		}
		foreach (['lastId', 'highWater'] as $key)
		{
			if ($state[$key] !== null
				&& (!is_string($state[$key]) || $this->normalizeSummaryId($state[$key]) !== $state[$key]))
			{
				throw new ArgumentException('Invalid summary cursor.', 'cursor');
			}
		}
		if (($state['mode'] === 'pair' && $state['lastId'] !== null)
			|| ($state['mode'] === 'large-group') !== ($state['highWater'] !== null))
		{
			throw new ArgumentException('Invalid summary cursor.', 'cursor');
		}
	}

	private function normalizeSummaryId(mixed $value): string
	{
		if ((!is_string($value) && !is_int($value))
			|| preg_match('/^[1-9][0-9]{0,18}$/D', (string)$value) !== 1)
		{
			throw new ArgumentException('Invalid summary identity.');
		}
		$value = (string)$value;
		if ($this->compareSummaryId($value, '9223372036854775807') > 0
			|| $this->compareSummaryId($value, (string)PHP_INT_MAX) > 0)
		{
			throw new ArgumentException('Summary identity exceeds the native integer range.');
		}

		return $value;
	}

	private function compareSummaryId(string $left, string $right): int
	{
		return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
	}

	private function normalizeSummaryDecimal(mixed $value): string
	{
		if ((!is_string($value) && !is_int($value))
			|| preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,6}))?$/D', (string)$value, $parts) !== 1)
		{
			throw new ArgumentException('Invalid summary time.');
		}
		$integer = ltrim($parts[2], '0');
		$integer = $integer === '' ? '0' : $integer;
		if (strlen($integer) > 10)
		{
			throw new ArgumentException('Invalid summary time range.');
		}
		$fraction = str_pad($parts[3] ?? '', 6, '0');
		$sign = $integer === '0' && $fraction === '000000' ? '' : $parts[1];

		return $sign . $integer . '.' . $fraction;
	}

	private function compareSummaryDecimal(string $left, string $right): int
	{
		$leftNegative = str_starts_with($left, '-');
		$rightNegative = str_starts_with($right, '-');
		if ($leftNegative !== $rightNegative)
		{
			return $leftNegative ? -1 : 1;
		}
		$left = ltrim($left, '-');
		$right = ltrim($right, '-');
		$order = (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);

		return $leftNegative ? -$order : $order;
	}

	private function summaryDecimalExpression(string $value): SqlExpression
	{
		if ($this->normalizeSummaryDecimal($value) !== $value)
		{
			throw new ArgumentException('Invalid summary time.');
		}

		return new SqlExpression('CAST(?s AS DECIMAL(16,6))', $value);
	}

	private function createClosedSummaryQuery(int $userId, int $templateId): ClosedDebugSessionQuery
	{
		return (new ClosedDebugSessionQuery())
			->setSelect([
				'ID' => 'ID',
				'USER_ID' => 'USER_ID',
				'TEMPLATE_ID' => 'TEMPLATE_ID',
				'START_TIME' => 'START_TIME',
				'END_TIME' => 'END_TIME',
				'METADATA' => 'METADATA',
			])
			->where('USER_ID', $userId)
			->where('TEMPLATE_ID', $templateId)
			->whereNotNull('END_TIME')
			->setOrder(['END_TIME' => 'DESC', 'START_TIME' => 'DESC'])
			->setLimit(201)
		;
	}

	/**
	 * @throws ArgumentException
	 * @throws DebuggerException
	 * @throws PersistenceException
	 * @throws SystemException
	 */
	public function save(DebugSession $debugSessionEntity): void
	{
		try
		{
			$ormDebugSessionModel = $this->debugSessionOrmMapper->convertToOrm($debugSessionEntity);
			$result = $ormDebugSessionModel->save();
		}
		catch (PersistenceException $exception)
		{
			throw $exception;
		}
		catch (Throwable $exception)
		{
			throw PersistenceException::saveError($exception);
		}

		if (!$result->isSuccess())
		{
			throw PersistenceException::saveError()->setResult($result);
		}

		if ($debugSessionEntity->isNew())
		{
			$debugSessionEntity->setId($result->getId());
		}
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 * @throws Exception
	 */
	public function delete(int $id): void
	{
		$session = $this->first($id, false);

		if ($session === null || $session->isNew())
		{
			throw PersistenceException::deleteError();
		}

		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$result = DebugSessionTable::delete($session->getId());

			if (!$result->isSuccess())
			{
				//TODO Logger

				throw PersistenceException::deleteError();
			}

			$this->snapshotRepository->deleteBySessionIds([(int)$session->getId()]);

			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function first(int $id, bool $withTraces = true): ?DebugSession
	{
		$debugSessionModel = DebugSessionTable::query()
			->setSelect(['*'])
			->where('ID', $id)
			->fetchObject()
		;

		if ($debugSessionModel === null)
		{
			return null;
		}

		$debugSessionEntity = $this->debugSessionOrmMapper->convertFromOrm($debugSessionModel);

		if ($withTraces)
		{
			$this->fillDebugTrace($debugSessionEntity, $debugSessionModel);
		}

		return $debugSessionEntity;
	}

	/**
	 * @throws ArgumentException
	 */
	private function fillDebugTrace(DebugSession $debugSessionEntity, EO_DebugSession $debugSessionModel): void
	{
		$debugTracesCollection = $debugSessionModel->getDebugTraces();

		foreach ($debugTracesCollection as $debugTraceModel)
		{
			$debugSessionEntity->putTrace($this->debugTraceOrmMapper->convertFromOrm($debugTraceModel));
		}
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public function exists(int $id): bool
	{
		$result = DebugSessionTable::query()
			->where('ID', $id)
			->setSelect(['ID'])
			->fetch()
		;

		return $result !== false;
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function findByUserId(int $userId, bool $withTraces = false): DebugSessionCollection
	{
		$query = DebugSessionTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->setOrder(['START_TIME' => 'DESC'])
		;

		$ormDebugSessionCollection = $query->fetchCollection();
		$debugSessionCollection = new DebugSessionCollection();

		if ($ormDebugSessionCollection === null || $ormDebugSessionCollection->isEmpty())
		{
			return $debugSessionCollection;
		}

		foreach ($ormDebugSessionCollection as $ormDebugSessionModel)
		{
			$debugSessionEntity = $this->debugSessionOrmMapper->convertFromOrm($ormDebugSessionModel);

			if ($withTraces)
			{
				$this->fillDebugTrace($debugSessionEntity, $ormDebugSessionModel);
			}

			$debugSessionCollection[] = $debugSessionEntity;
		}

		return $debugSessionCollection;
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getList(
		?int $limit = null,
		?int $offset = null,
		?FilterInterface $filter = null,
		?array $sort = null,
		?array $select = null,
	): DebugSessionCollection
	{
		$query = DebugSessionTable::query()
			->setSelect($select ?: ['*'])
			->setOrder($sort ?: ['START_TIME' => 'DESC'])
		;

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		if ($offset !== null)
		{
			$query->setOffset($offset);
		}

		if ($filter !== null)
		{
			$query->where($filter->prepareFilter());
		}

		$debugSessionCollection = new DebugSessionCollection();

		foreach (QueryHelper::decompose($query) as $ormDebugSessionModel)
		{
			$debugSessionCollection->add(
				$this->debugSessionOrmMapper->convertFromOrm($ormDebugSessionModel),
			);
		}

		return $debugSessionCollection;
	}

	/** @param array{start: string, id: int}|null $before */
	public function getStartTimePage(
		FilterInterface $filter,
		int $limit,
		?array $before,
		array $select,
	): DebugSessionCollection
	{
		$query = DebugSessionTable::query()
			->setSelect($select)
			->where($filter->prepareFilter())
			->setOrder(['START_TIME' => 'DESC', 'ID' => 'DESC'])
			->setLimit($limit)
		;
		if ($before !== null)
		{
			$start = new SqlExpression('CAST(?s AS DECIMAL(16,6))', $before['start']);
			$start->setConnection(DebugSessionTable::getEntity()->getConnection());
			$query->where(
				Query::filter()->logic('or')
					->where('START_TIME', '<', $start)
					->where(
						Query::filter()
							->where('START_TIME', '=', $start)
							->where('ID', '<', $before['id']),
					),
			);
		}

		$sessions = new DebugSessionCollection();
		foreach ($query->fetchCollection() as $model)
		{
			$sessions->add($this->debugSessionOrmMapper->convertFromOrm($model));
		}

		return $sessions;
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getByWorkflowId(string $workflowId): DebugSessionCollection
	{
		$query = DebugSessionTable::query()
			->setSelect(['*'])
			->where('WORKFLOW_ID', $workflowId)
			->setOrder(['START_TIME' => 'DESC'])
		;

		$ormDebugSessionCollection = $query->fetchCollection();
		$debugSessionCollection = new DebugSessionCollection();

		if ($ormDebugSessionCollection === null || $ormDebugSessionCollection->isEmpty())
		{
			return $debugSessionCollection;
		}

		foreach ($ormDebugSessionCollection as $ormDebugSessionModel)
		{
			$debugSessionCollection->add($this->debugSessionOrmMapper->convertFromOrm($ormDebugSessionModel));
		}

		return $debugSessionCollection;
	}

	/**
	 * @throws SqlQueryException
	 */
	public function deleteOlderThan(int $days): int
	{
		$threshold = time() - ($days * 86400);
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$this->snapshotRepository->deleteBySessionFilter(['<SESSION.START_TIME' => $threshold]);

			$deleteTracesSql = new SqlExpression(
				'DELETE FROM ?# WHERE ?# IN (SELECT ?# FROM ?# WHERE ?# < ?i)',
				DebugTraceTable::getTableName(),
				'DEBUG_SESSION_ID',
				'ID',
				DebugSessionTable::getTableName(),
				'START_TIME',
				$threshold,
			);
			$connection->query($deleteTracesSql);

			$deletedCount = (int)DebugSessionTable::getCount(
				Query::filter()->where('START_TIME', '<', $threshold),
			);

			$deleteSessionsSql = new SqlExpression(
				'DELETE FROM ?# WHERE ?# < ?i',
				DebugSessionTable::getTableName(),
				'START_TIME',
				$threshold,
			);
			$connection->query($deleteSessionsSql);

			$connection->commitTransaction();

			return $deletedCount;
		}
		catch (Throwable $e)
		{
			$connection->rollbackTransaction();
			Application::getInstance()->getExceptionHandler()->writeToLog($e);

			return 0;
		}
	}

	/**
	 * @param int[] $keptSessionIds
	 * @throws SqlQueryException
	 */
	public function deleteByUserId(int $userId, array $keptSessionIds = []): int
	{
		// 0 is no id of a session and keeps the list of the placeholder non-empty
		$keptSessionIds = [0, ...array_map('intval', $keptSessionIds)];
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$deletedCount = (int)DebugSessionTable::getCount(
				Query::filter()
					->where('USER_ID', $userId)
					->whereNotIn('ID', $keptSessionIds),
			);

			$this->snapshotRepository->deleteBySessionFilter([
				'=SESSION.USER_ID' => $userId,
				'!@DEBUG_SESSION_ID' => $keptSessionIds,
			]);

			$deleteTracesSql = new SqlExpression(
				'DELETE FROM ?# WHERE ?# IN (SELECT ?# FROM ?# WHERE ?# = ?i AND ?# NOT IN (?@))',
				DebugTraceTable::getTableName(),
				'DEBUG_SESSION_ID',
				'ID',
				DebugSessionTable::getTableName(),
				'USER_ID',
				$userId,
				'ID',
				$keptSessionIds,
			);
			$connection->query($deleteTracesSql);

			$deleteSessionsSql = new SqlExpression(
				'DELETE FROM ?# WHERE ?# = ?i AND ?# NOT IN (?@)',
				DebugSessionTable::getTableName(),
				'USER_ID',
				$userId,
				'ID',
				$keptSessionIds,
			);
			$connection->query($deleteSessionsSql);
			$connection->commitTransaction();

			return $deletedCount;
		}
		catch (Throwable $e)
		{
			$connection->rollbackTransaction();
			Application::getInstance()->getExceptionHandler()->writeToLog($e);

			return 0;
		}
	}

	/**
	 * @throws SqlQueryException
	 */
	public function deleteAll(): int
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$deletedCount = (int)DebugSessionTable::getCount();

			$this->snapshotRepository->deleteBySessionFilter([]);

			$deleteTracesSql = new SqlExpression('DELETE FROM ?#', DebugTraceTable::getTableName());
			$connection->query($deleteTracesSql);

			$deleteSessionsSql = new SqlExpression('DELETE FROM ?#', DebugSessionTable::getTableName());
			$connection->query($deleteSessionsSql);

			$connection->commitTransaction();

			return $deletedCount;
		}
		catch (Throwable $e)
		{
			$connection->rollbackTransaction();
			Application::getInstance()->getExceptionHandler()->writeToLog($e);

			return 0;
		}
	}
}
