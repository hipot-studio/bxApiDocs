<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunPhase;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\CleanupState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunIterationState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchBucketStorage;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Type\DateTime;

final class SearchRunRepository implements SearchRunRepositoryInterface
{
	private const EXPIRED_RUNS_PER_PASS = 200;
	public const RESULT_TTL_SECONDS = 30 * 86400;

	private readonly \Closure $clock;

	/**
	 * The only columns `advanceProgress()` is allowed to touch. Everything else — status changes
	 * and ERROR_CODE included — goes through `updateFields()`, so `UPDATED_AT` is stamped exactly
	 * where the run is declared alive and nowhere else, and ERROR_CODE keeps a single, explicit
	 * writer at each call site instead of riding along with unrelated progress writes (С5).
	 */
	private const PROGRESS_COLUMNS = [
		'CURSOR_ID', 'CURSOR_KEY', 'PROCESSED_ITEMS',
		'FOUND_GROUPS', 'SKIPPED_BUCKETS',
		'AUTO_MERGE_GROUP_CURSOR', 'AUTO_MERGE_GROUP_ID',
		'AUTO_MERGE_SURVIVOR_ID', 'AUTO_MERGE_ENTITY_CURSOR',
		'AUTO_MERGE_PICK_STATE', 'AUTO_MERGE_ENTITY_SCAN_CURSOR', 'AUTO_MERGE_VERIFY_CURSOR',
	];

	public function __construct(?\Closure $clock = null)
	{
		$this->clock = $clock ?? static fn(): int => time();
	}

	public function add(array $run): int
	{
		$result = SearchRunTable::add($run + [
			'BUCKET_STATE' => 'ready',
			'AUTO_MERGE' => 'N',
			'AUTO_MERGE_GROUP_CURSOR' => 0,
			'AUTO_MERGE_GROUP_ID' => 0,
			'AUTO_MERGE_SURVIVOR_ID' => 0,
			'AUTO_MERGE_ENTITY_CURSOR' => 0,
			'AUTO_MERGE_PICK_STATE' => null,
			'AUTO_MERGE_ENTITY_SCAN_CURSOR' => 0,
			'AUTO_MERGE_VERIFY_CURSOR' => 0,
		]);
		if (!$result->isSuccess())
		{
			throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
		}

		return (int)$result->getId();
	}

	public function getById(int $runId): ?array
	{
		return SearchRunTable::getRowById($runId);
	}

	public function findActiveByUserAndType(int $userId, int $entityTypeId): ?array
	{
		$row = SearchRunTable::query()
			->addSelect('*')
			->where('USER_ID', $userId)
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->whereIn('STATUS', RunStatus::activeValues())
			->addOrder('ID', 'DESC')
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $row : null;
	}

	/**
	 * The user's most recent run of the type regardless of status — the fallback `RunStateView`
	 * reaches for once {@see findActiveByUserAndType()} finds nothing. Ordered by ID, not by
	 * UPDATED_AT: two runs finishing in the same
	 * second are ordinary, and a later status change can touch UPDATED_AT of an older run.
	 */
	public function findLastByUserAndType(int $userId, int $entityTypeId): ?array
	{
		$row = SearchRunTable::query()
			->addSelect('*')
			->where('USER_ID', $userId)
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->addOrder('ID', 'DESC')
			->setLimit(1)
			->fetch()
		;

		return is_array($row) && $this->isResultReadable($row) ? $row : null;
	}

	/** Whether a stored result is still visible to a user-facing read. */
	public function isResultReadable(array $run): bool
	{
		if (($run['CLEANUP_STATE'] ?? CleanupState::None->value) === CleanupState::All->value)
		{
			return false;
		}
		$status = RunStatus::tryFrom((string)($run['STATUS'] ?? ''));
		if ($status === null)
		{
			return false;
		}
		if ($status->isActive())
		{
			return true;
		}

		$updatedAt = $run['UPDATED_AT'] ?? null;

		return $updatedAt instanceof DateTime
			&& $updatedAt->getTimestamp() >= ($this->clock)() - self::RESULT_TTL_SECONDS;
	}

	/** Whether the queue holds at least one run in an active status — the agent decides whether to keep going by this. */
	public function hasActiveRuns(): bool
	{
		$row = SearchRunTable::query()
			->setSelect(['ID'])
			->whereIn('STATUS', RunStatus::activeValues())
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	/** Whether any user's new duplicate search of this type is active. */
	public function hasActiveByType(int $entityTypeId): bool
	{
		$row = SearchRunTable::query()
			->setSelect(['ID'])
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->whereIn('STATUS', RunStatus::activeValues())
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	/**
	 * Stopping is included with Waiting on purpose: a run the user asked to stop only actually
	 * becomes Stopped at the beginning of the next pass it is taken for
	 * ({@see \Bitrix\Crm\V2\Internal\Service\Duplicate\SearchRunner::stopIfRequested()}).
	 *
	 * Deferred runs are tried only once nothing else is waiting, and among themselves the one
	 * retried longest ago goes first: `changeStatus()` re-stamps UPDATED_AT on every deferral, so
	 * an unsuccessful retry pushes that run to the back of this very ordering and gives every other
	 * deferred run its turn. Without this split, the oldest deferred run — say, one parked because
	 * its initiator lost access to the type — would be re-selected by CREATED_AT forever and starve
	 * every Waiting run behind it, including other users' (Б1).
	 */
	public function takeNextForProcessing(): ?array
	{
		$row = SearchRunTable::query()
			->addSelect('*')
			->whereIn('STATUS', [RunStatus::Waiting->value, RunStatus::Stopping->value])
			->addOrder('UPDATED_AT', 'ASC')
			->addOrder('ID', 'ASC')
			->setLimit(1)
			->fetch()
		;
		if (is_array($row))
		{
			return $row;
		}

		$row = SearchRunTable::query()
			->addSelect('*')
			->where('STATUS', RunStatus::Deferred->value)
			->addOrder('UPDATED_AT', 'ASC')
			->addOrder('ID', 'ASC')
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $row : null;
	}

	public function findStalled(int $timeoutSeconds): ?array
	{
		$threshold = DateTime::createFromTimestamp(time() - $timeoutSeconds);

		$row = SearchRunTable::query()
			->addSelect('*')
			->whereIn('STATUS', [RunStatus::Running->value, RunStatus::Stopping->value])
			->where('UPDATED_AT', '<', $threshold)
			->addOrder('UPDATED_AT', 'ASC')
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $row : null;
	}

	/**
	 * Moves cursors and counters and, by doing so, declares the run alive: UPDATED_AT is always
	 * stamped with the current time. Both watchdogs — the stalled run interceptor and the key
	 * cleaner — read that stamp.
	 */
	public function advanceProgress(int $runId, array $progress): void
	{
		$unexpected = array_diff(array_keys($progress), self::PROGRESS_COLUMNS);
		if ($unexpected !== [])
		{
			throw new ArgumentException('Not a progress column: ' . implode(', ', $unexpected));
		}

		$progress['UPDATED_AT'] = new DateTime();

		$this->updateFields($runId, $progress);
	}

	/** Stores the exact selection size before the agent starts collecting keys. */
	public function finishCounting(int $runId, int $totalItems): void
	{
		$run = $this->getById($runId);
		$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$fields = [
			'TOTAL_ITEMS' => $totalItems,
			'PHASE' => RunPhase::Keys->value,
			'UPDATED_AT' => new DateTime(),
		];
		if ($iteration->iteration === 1 || ($run['TOTAL_ENTITIES'] ?? null) === null)
		{
			$fields['TOTAL_ENTITIES'] = $totalItems;
			$iteration->unresolvedEntities = $totalItems;
			$fields['AUTO_MERGE_PICK_STATE'] = $iteration->toJson();
		}
		$this->updateFields($runId, $fields);
	}

	/**
	 * Dismissing the last duplicate pair or completing auto-merge removes one result group. Keep the stored result
	 * count in step with that mutation without a read-modify-write race between concurrent AJAX
	 * requests from the same result screen.
	 */
	public function decreaseFoundGroups(int $runId): int
	{
		$this->updateFields($runId, [
			'FOUND_GROUPS' => new SqlExpression(
				'CASE WHEN ?# > 0 THEN ?# - 1 ELSE 0 END',
				'FOUND_GROUPS',
				'FOUND_GROUPS',
			),
			'UPDATED_AT' => new DateTime(),
		]);

		return $this->getFoundGroups($runId);
	}

	public function getFoundGroups(int $runId): int
	{
		$row = SearchRunTable::getRowById($runId, ['select' => ['FOUND_GROUPS']]);

		return (int)($row['FOUND_GROUPS'] ?? 0);
	}

	/**
	 * Writes exactly the given columns and nothing else — UPDATED_AT included only when the caller
	 * asks for it. Status changes, retry counting and the tests that age a run go through here.
	 */
	public function updateFields(int $runId, array $fields): void
	{
		if ($fields === [])
		{
			return;
		}

		$result = SearchRunTable::update($runId, $fields);
		if (!$result->isSuccess())
		{
			throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
		}
	}

	/** An access failure must not overwrite a concurrent stop or completion. */
	public function saveAccessFailureIfCurrent(
		int $runId,
		RunStatus $currentStatus,
		RunStatus $targetStatus,
		?DateTime $deferredSince,
	): bool
	{
		if (
			!in_array($currentStatus, [RunStatus::Waiting, RunStatus::Running, RunStatus::Deferred], true)
			|| !in_array($targetStatus, [RunStatus::Deferred, RunStatus::Failed], true)
		)
		{
			return false;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$deferredAt = $helper->quote('DEFERRED_AT');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$extra = $targetStatus === RunStatus::Failed
			? $helper->quote('ERROR_CODE') . " = 'ACCESS_DENIED'"
			: $deferredAt . ' = ' . $helper->convertToDbDateTime($deferredSince);
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$helper->forSql($targetStatus->value)}', "
			. "{$extra}, {$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} "
			. "AND {$status} = '{$helper->forSql($currentStatus->value)}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	/** Saves a retry result only while the run still has the status observed by the caller. */
	public function saveRetryTargetIfCurrent(
		int $runId,
		RunStatus $currentStatus,
		RunStatus $targetStatus,
		int $retryCount,
		string $errorCode,
	): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$retry = $helper->quote('RETRY_COUNT');
		$error = $helper->quote('ERROR_CODE');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$helper->forSql($targetStatus->value)}', "
			. "{$retry} = {$retryCount}, {$error} = '{$helper->forSql($errorCode)}', "
			. "{$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} "
			. "AND {$status} = '{$helper->forSql($currentStatus->value)}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	public function adjustFoundGroups(int $runId, int $delta): void
	{
		if ($delta === 0)
		{
			return;
		}

		$this->updateFields($runId, [
			'FOUND_GROUPS' => new SqlExpression('?# + ?i', 'FOUND_GROUPS', $delta),
		]);
	}

	/**
	 * STATUS and ERROR_CODE have separate owners (С5): this never touches ERROR_CODE, so a status
	 * change made for an unrelated reason (a run resurrected by a stale pre-lock read, a cooperative
	 * stop, a deferral) can no longer wipe out the reason a run already recorded for reaching
	 * Failed. Callers that do need to change or clear ERROR_CODE write it explicitly through
	 * {@see updateFields()}.
	 */
	public function changeStatus(int $runId, RunStatus $status): void
	{
		$this->updateFields($runId, [
			'STATUS' => $status->value,
			'UPDATED_AT' => new DateTime(),
		]);
	}

	/** An idempotent Running update can report zero affected rows on MySQL; callers verify on master. */
	public function startIfActive(int $runId): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$waiting = $helper->forSql(RunStatus::Waiting->value);
		$running = $helper->forSql(RunStatus::Running->value);
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$running}', {$updatedAt} = CURRENT_TIMESTAMP "
			. "WHERE {$id} = {$runId} AND {$status} IN ('{$waiting}', '{$running}')",
		);
	}

	public function resumeIfDeferred(int $runId): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$deferredAt = $helper->quote('DEFERRED_AT');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$deferred = $helper->forSql(RunStatus::Deferred->value);
		$waiting = $helper->forSql(RunStatus::Waiting->value);
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$waiting}', {$deferredAt} = NULL, "
			. "{$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} AND {$status} = '{$deferred}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	public function deferIfRunning(int $runId): bool
	{
		return $this->changeStatusIfCurrent($runId, RunStatus::Running, RunStatus::Waiting);
	}

	/** Stops only a waiting run and saves its group count in the same conditional update. */
	public function stopIfWaiting(int $runId, ?int $foundGroups = null): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$groupCount = $foundGroups === null ? '' : $helper->quote('FOUND_GROUPS') . " = {$foundGroups}, ";
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$helper->forSql(RunStatus::Stopped->value)}', "
			. "{$groupCount}{$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} "
			. "AND {$status} = '{$helper->forSql(RunStatus::Waiting->value)}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	private function changeStatusIfCurrent(int $runId, RunStatus $currentStatus, RunStatus $nextStatus): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$helper->forSql($nextStatus->value)}', "
			. "{$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} "
			. "AND {$status} = '{$helper->forSql($currentStatus->value)}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	/** Requests a cooperative stop without overwriting a terminal status. */
	public function markStoppingIfActive(int $runId): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$activeStatuses = array_map(
			fn(string $value): string => "'" . $helper->forSql($value) . "'",
			RunStatus::activeValues(),
		);
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$helper->forSql(RunStatus::Stopping->value)}', "
			. "{$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} "
			. "AND {$status} IN (" . implode(', ', $activeStatuses) . ')',
		);

		if ($connection->getAffectedRowsCount() === 1)
		{
			return true;
		}

		$run = $this->getById($runId);

		return $run !== null && $run['STATUS'] === RunStatus::Stopping->value;
	}

	public function startGroupsIfRunning(int $runId, int $totalBuckets): bool
	{
		$run = $this->getById($runId);
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$state->setPick(null);
		$state->setGrouping(null);
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$iterationJson = $helper->forSql($state->toJson());
		$table = $helper->quote(SearchRunTable::getTableName());
		$phase = $helper->quote('PHASE');
		$status = $helper->quote('STATUS');
		$cursorKey = $helper->quote('CURSOR_KEY');
		$processed = $helper->quote('PROCESSED_ITEMS');
		$total = $helper->quote('TOTAL_ITEMS');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$connection->queryExecute(
			"UPDATE {$table} SET {$phase} = '{$helper->forSql(RunPhase::Groups->value)}', {$cursorKey} = '', "
			. $helper->quote('CURSOR_ID') . ' = 0, '
			. $helper->quote('AUTO_MERGE_PICK_STATE') . " = '{$iterationJson}', "
			. "{$processed} = 0, {$total} = {$totalBuckets}, {$updatedAt} = CURRENT_TIMESTAMP "
			. "WHERE {$id} = {$runId} AND {$status} = '{$helper->forSql(RunStatus::Running->value)}' "
			. "AND {$phase} = '{$helper->forSql(RunPhase::Keys->value)}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	/** Starts auto-merge only after grouping; a concurrent cooperative stop keeps ownership of the status. */
	public function startAutoMergeIfRunning(int $runId, int $totalItems): bool
	{
		$run = $this->getById($runId);
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$state->setPick(null);
		$state->setGrouping(null);
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$iterationJson = $helper->forSql($state->toJson());
		$table = $helper->quote(SearchRunTable::getTableName());
		$phase = $helper->quote('PHASE');
		$status = $helper->quote('STATUS');
		$autoMerge = $helper->quote('AUTO_MERGE');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$totalItemsField = $helper->quote('TOTAL_ITEMS');
		$processed = $helper->quote('PROCESSED_ITEMS');
		$connection->queryExecute(
			"UPDATE {$table} SET {$phase} = '{$helper->forSql(RunPhase::AutoMerge->value)}', "
			. $helper->quote('AUTO_MERGE_PICK_STATE') . " = '{$iterationJson}', "
			. "{$processed} = 0, {$totalItemsField} = {$totalItems}, "
			. "{$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} "
			. "AND {$status} = '{$helper->forSql(RunStatus::Running->value)}' "
			. "AND {$phase} = '{$helper->forSql(RunPhase::Groups->value)}' AND {$autoMerge} = 'Y'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	public function startNextIterationIfRunning(int $runId, int $currentSelectionSize): bool
	{
		$run = $this->getById($runId);
		if ($run === null || $currentSelectionSize < 0 || $run['STATUS'] !== RunStatus::Running->value
			|| $run['PHASE'] !== RunPhase::AutoMerge->value || $run['AUTO_MERGE'] !== 'Y'
			|| (int)$run['SKIPPED_BUCKETS'] === 0)
		{
			return false;
		}
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		if ($state->stage !== RunIterationState::STAGE_SEARCH || !$state->mergeSucceeded
			|| $state->selectionSizeBeforeMerge === null || $state->selectionSizeBeforeMerge === 0
			|| $currentSelectionSize >= $state->selectionSizeBeforeMerge)
		{
			return false;
		}
		++$state->iteration;
		$state->stage = RunIterationState::STAGE_RESETTING;
		$state->priorSkippedBuckets += (int)$run['SKIPPED_BUCKETS'];
		$state->selectionSizeBeforeMerge = null;
		$state->mergeSucceeded = false;
		$state->progressInitCursor = 0;
		$state->progressInitPendingEntities = 0;
		$state->groupFinalizeCursor = 0;
		$state->groupFinalizeDelta = 0;
		$state->setPick(null);
		$state->setGrouping(null);

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$assignments = [];
		foreach ([
			'CURSOR_ID', 'PROCESSED_ITEMS', 'TOTAL_ITEMS', 'SKIPPED_BUCKETS',
			'AUTO_MERGE_GROUP_CURSOR', 'AUTO_MERGE_GROUP_ID', 'AUTO_MERGE_SURVIVOR_ID',
			'AUTO_MERGE_ENTITY_CURSOR', 'AUTO_MERGE_ENTITY_SCAN_CURSOR', 'AUTO_MERGE_VERIFY_CURSOR',
		] as $field)
		{
			$assignments[] = $helper->quote($field) . ' = 0';
		}
		$assignments[] = $helper->quote('CURSOR_KEY') . " = ''";
		$assignments[] = $helper->quote('AUTO_MERGE_PICK_STATE') . " = '" . $helper->forSql($state->toJson()) . "'";
		$assignments[] = $helper->quote('UPDATED_AT') . ' = CURRENT_TIMESTAMP';
		$connection->queryExecute(
			"UPDATE {$table} SET " . implode(', ', $assignments)
			. ' WHERE ' . $helper->quote('ID') . ' = ' . $runId
			. ' AND ' . $helper->quote('STATUS') . " = '" . RunStatus::Running->value . "'"
			. ' AND ' . $helper->quote('PHASE') . " = '" . RunPhase::AutoMerge->value . "'"
			. ' AND ' . $helper->quote('AUTO_MERGE') . " = 'Y'"
			. ' AND ' . $helper->quote('SKIPPED_BUCKETS') . ' > 0'
			. ' AND ' . $helper->quote('AUTO_MERGE_PICK_STATE') . " = '"
			. $helper->forSql((string)$run['AUTO_MERGE_PICK_STATE']) . "'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	public function finishGroup(int $runId, int $groupId): void
	{
		$run = $this->getById($runId);
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		if ($state->unresolvedEntities !== null)
		{
			$state->unresolvedEntities = max(0, $state->unresolvedEntities - $state->groupFinalizeDelta);
		}
		$state->setPick(null);
		$state->groupFinalizeCursor = 0;
		$state->groupFinalizeDelta = 0;
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$id = $helper->quote('ID');
		$cursor = $helper->quote('AUTO_MERGE_GROUP_CURSOR');
		$currentGroup = $helper->quote('AUTO_MERGE_GROUP_ID');
		$processed = $helper->quote('PROCESSED_ITEMS');
		$survivor = $helper->quote('AUTO_MERGE_SURVIVOR_ID');
		$entityCursor = $helper->quote('AUTO_MERGE_ENTITY_CURSOR');
		$scanCursor = $helper->quote('AUTO_MERGE_ENTITY_SCAN_CURSOR');
		$verifyCursor = $helper->quote('AUTO_MERGE_VERIFY_CURSOR');
		$pickState = $helper->quote('AUTO_MERGE_PICK_STATE');
		$iterationJson = $helper->forSql($state->toJson());
		$updatedAt = $helper->quote('UPDATED_AT');
		$connection->queryExecute(
			"UPDATE {$table} SET {$cursor} = {$groupId}, {$processed} = {$processed} + 1, "
			. "{$currentGroup} = 0, {$survivor} = 0, {$entityCursor} = 0, {$scanCursor} = 0, "
			. "{$verifyCursor} = 0, {$pickState} = '{$iterationJson}', {$updatedAt} = CURRENT_TIMESTAMP "
			. "WHERE {$id} = {$runId} AND {$currentGroup} = {$groupId} AND {$cursor} < {$groupId}",
		);
	}

	/** Completes only a running pass; a concurrent cooperative stop keeps ownership of the status. */
	public function completeIfRunning(int $runId): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$helper->forSql(RunStatus::Done->value)}', "
			. "{$updatedAt} = CURRENT_TIMESTAMP WHERE {$id} = {$runId} "
			. "AND {$status} = '{$helper->forSql(RunStatus::Running->value)}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	/** Completes an auto-merge run and reconciles its group counter with the snapshot total. */
	public function completeAutoMergeIfRunning(int $runId): bool
	{
		$run = $this->getById($runId);
		if ($run === null)
		{
			return false;
		}
		$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$iteration->priorSkippedBuckets = 0;
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->quote('STATUS');
		$phase = $helper->quote('PHASE');
		$processed = $helper->quote('PROCESSED_ITEMS');
		$total = $helper->quote('TOTAL_ITEMS');
		$updatedAt = $helper->quote('UPDATED_AT');
		$id = $helper->quote('ID');
		$pickState = $helper->quote('AUTO_MERGE_PICK_STATE');
		$iterationJson = $helper->forSql($iteration->toJson());
		$connection->queryExecute(
			"UPDATE {$table} SET {$status} = '{$helper->forSql(RunStatus::Done->value)}', "
			. "{$processed} = {$total}, {$pickState} = '{$iterationJson}', {$updatedAt} = CURRENT_TIMESTAMP "
			. "WHERE {$id} = {$runId} "
			. "AND {$status} = '{$helper->forSql(RunStatus::Running->value)}' "
			. "AND {$phase} = '{$helper->forSql(RunPhase::AutoMerge->value)}'",
		);

		return $connection->getAffectedRowsCount() === 1;
	}

	/** Advances cleanup for results explicitly marked for deletion. */
	public function deleteExpiredResults(int $ttlSeconds, ?array $runIds = null): int
	{
		if ($runIds === [])
		{
			return 0;
		}

		$threshold = time() - $ttlSeconds;
		$storage = new SearchBucketStorage();
		$deleted = 0;
		$expiredRunIds = $this->pendingCleanupRunIds($runIds);
		foreach ($expiredRunIds as $runId)
		{
			if ($storage->cleanupPage($runId, 'ttl', $threshold, true))
			{
				++$deleted;
			}
		}

		return $deleted;
	}

	public function hasPendingCleanupWork(): bool
	{
		return $this->pendingCleanupRunIds() !== [];
	}

	/** @return int[] */
	public function finishedRunIdsByUserAndType(int $userId, int $entityTypeId): array
	{
		$rows = SearchRunTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $userId)
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->whereNotIn('STATUS', RunStatus::activeValues())
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}

	public function markFinishedForCleanup(int $userId, int $entityTypeId): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$active = implode(', ', array_map(
			static fn(string $status): string => "'" . $helper->forSql($status) . "'",
			RunStatus::activeValues(),
		));
		$state = $helper->forSql(CleanupState::All->value);
		$connection->queryExecute(
			"UPDATE {$table} SET CLEANUP_STATE = '{$state}' WHERE USER_ID = {$userId} "
			. "AND ENTITY_TYPE_ID = {$entityTypeId} AND STATUS NOT IN ({$active})",
		);
	}

	public function nextFullCleanupRunId(): ?int
	{
		$row = SearchRunTable::query()
			->setSelect(['ID'])
			->where('CLEANUP_STATE', CleanupState::All->value)
			->whereNotIn('STATUS', RunStatus::activeValues())
			->addOrder('ID')
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? (int)$row['ID'] : null;
	}

	public function touchPreparation(int $runId): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(SearchRunTable::getTableName());
		$status = $helper->forSql(RunStatus::Waiting->value);
		$phase = $helper->forSql(RunPhase::Preparing->value);
		// Datetime columns have second precision on supported MySQL versions. Advancing one
		// second gives other waiting runs a turn even when several agent passes share a second.
		$nextTurn = $connection->getType() === 'pgsql'
			? "CURRENT_TIMESTAMP + INTERVAL '1 second'"
			: 'DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 1 SECOND)';
		$connection->queryExecute(
			"UPDATE {$table} SET UPDATED_AT = {$nextTurn} WHERE ID = {$runId} "
			. "AND STATUS = '{$status}' AND PHASE = '{$phase}'",
		);
	}

	/** @return int[] */
	private function pendingCleanupRunIds(?array $runIds = null): array
	{
		$query = SearchRunTable::query()
			->setSelect(['ID'])
			->where('CLEANUP_STATE', CleanupState::All->value)
			->whereNotIn('STATUS', RunStatus::activeValues())
			->addOrder('UPDATED_AT', 'ASC')
			->addOrder('ID', 'ASC')
			->setLimit(self::EXPIRED_RUNS_PER_PASS)
		;
		if ($runIds !== null)
		{
			$query->whereIn('ID', $runIds);
		}

		$rows = $query->fetchAll();

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}
}
