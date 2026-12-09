<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Dispatch;

use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\Tasks\Internals\Task\Reminder\AdditionalRecipientTable;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionRecipientTable;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\Internals\Task\ReminderTable;
use Bitrix\Tasks\Internals\Task\MemberTable;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\V2\Internal\Entity\Group;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\User;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\TaskStatusMapper;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceCalculator;
use Bitrix\Tasks\V2\Internal\Traits\TimestampTrait;
use Bitrix\Tasks\V2\Internal\Traits\TransactionTrait;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderDispatchStateChangedException;
use WeakMap;

class ReminderDispatchRepository
{
	use TimestampTrait;
	use TransactionTrait { transaction as public; }

	private const ROOT_FIELDS = [
		'ID',
		'USER_ID',
		'TASK_ID',
		'REMIND_DATE',
		'TYPE',
		'TRANSPORT',
		'RECEPIENT_TYPE',
		'BEFORE_DEADLINE',
		'RRULE',
	];
	private const TASK_FIELDS = [
		'ID',
		'TITLE',
		'CREATED_BY',
		'RESPONSIBLE_ID',
		'GROUP_ID',
		'STATUS',
		'DEADLINE',
		'SITE_ID',
		'CHANGED_DATE',
	];

	/**
	 * Raw column values of every task loaded here: the conditional writes compare the stored row
	 * with them, because the entity loses values it cannot represent (a legacy status, NULL ids).
	 *
	 * @var WeakMap<Task, array>|null
	 */
	private ?WeakMap $taskFingerprints = null;

	public function findDueCandidates(int $now, int $perStreamLimit, int $batchLimit): array
	{
		$streams = [];
		foreach (
			[
				ReminderTable::TYPE_COMMON,
				ReminderTable::TYPE_DEADLINE,
				ReminderTable::TYPE_RECURRING,
			] as $type
		)
		{
			$stream = [];
			$rows = ReminderTable::query()
				->setSelect(['ID', 'TYPE', 'REMIND_DATE'])
				->where('TYPE', $type)
				->where('REMIND_DATE', '<=', DateTime::createFromTimestamp($now))
				->setOrder(['REMIND_DATE' => 'ASC', 'ID' => 'ASC'])
				->setLimit($perStreamLimit)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$stream[] = [
					'id' => (int)$row['ID'],
					'type' => (string)$row['TYPE'],
					'effectiveTs' => $this->timestampOrNull($row['REMIND_DATE']),
				];
			}
			$streams[] = $stream;
		}

		$series = SeriesTable::query()
			->registerRuntimeField(
				(new Reference(
					'ROOT',
					ReminderTable::getEntity(),
					Join::on('this.REMINDER_ID', 'ref.ID')
						->where('ref.TYPE', ReminderTable::TYPE_SERIES),
				))->configureJoinType(Join::TYPE_INNER),
			)
			->setSelect(['REMINDER_ID', 'NEXT_EXECUTION_AT'])
			->whereNotNull('NEXT_EXECUTION_AT')
			->where('NEXT_EXECUTION_AT', '<=', DateTime::createFromTimestamp($now))
			->setOrder(['NEXT_EXECUTION_AT' => 'ASC', 'REMINDER_ID' => 'ASC'])
			->setLimit($perStreamLimit)
			->fetchAll()
		;
		$seriesStream = [];
		foreach ($series as $row)
		{
			$seriesStream[] = [
				'id' => (int)$row['REMINDER_ID'],
				'type' => ReminderTable::TYPE_SERIES,
				'effectiveTs' => $this->timestampOrNull($row['NEXT_EXECUTION_AT']),
			];
		}
		$streams[] = $seriesStream;

		return $this->mergeCandidateStreams($streams, $batchLimit);
	}

	public function mergeCandidateStreams(array $streams, int $batchLimit): array
	{
		$candidates = array_merge(...$streams);

		usort(
			$candidates,
			static fn (array $left, array $right): int => [
				$left['effectiveTs'],
				$left['type'],
				$left['id'],
			] <=> [
				$right['effectiveTs'],
				$right['type'],
				$right['id'],
			],
		);

		return array_slice($candidates, 0, $batchLimit);
	}

	public function hydrateCandidates(array $candidates, int $now): array
	{
		$reminderIds = array_values(array_unique(array_map(
			static fn (array $candidate): int => (int)$candidate['id'],
			$candidates,
		)));
		$roots = $this->getRootsByIds($reminderIds);
		$seriesReminderIds = array_values(array_filter(
			$reminderIds,
			static fn (int $reminderId): bool => (
				($roots[$reminderId]['TYPE'] ?? null) === ReminderTable::TYPE_SERIES
			),
		));
		$series = $this->getSeriesByReminderIds($seriesReminderIds);
		$tasks = $this->getTasksByIds(array_values(array_unique(array_map(
			static fn (array $root): int => (int)$root['TASK_ID'],
			$roots,
		))));
		$exceptions = $this->getExceptionsByReminderIds($seriesReminderIds);

		foreach ($candidates as &$candidate)
		{
			$reminderId = (int)$candidate['id'];
			$root = $roots[$reminderId] ?? null;
			$taskId = (int)($root['TASK_ID'] ?? 0);
			$candidate['root'] = $root;
			$candidate['series'] = $series[$reminderId] ?? null;
			$candidate['task'] = $tasks[$taskId] ?? null;
			$candidate['exceptions'] = $exceptions[$reminderId] ?? [];
			$candidate['current'] = $this->isCandidateCurrentState(
				$candidate,
				$candidate['root'],
				$candidate['series'],
				$now,
			);
		}
		unset($candidate);

		return $candidates;
	}

	public function getRoot(int $reminderId): ?array
	{
		return $this->getRootsByIds([$reminderId])[$reminderId] ?? null;
	}

	public function getSeries(int $reminderId): ?array
	{
		return $this->getSeriesByReminderIds([$reminderId])[$reminderId] ?? null;
	}

	public function getTask(int $taskId): ?Task
	{
		return $this->getTasksByIds([$taskId])[$taskId] ?? null;
	}

	public function isCandidateCurrentState(
		array $candidate,
		?array $root,
		?array $series,
		int $now,
	): bool
	{
		if ($candidate['type'] === ReminderTable::TYPE_SERIES)
		{
			return ($root['TYPE'] ?? null) === ReminderTable::TYPE_SERIES
				&& $series !== null
				&& $this->timestampOrNull($series['NEXT_EXECUTION_AT'] ?? null) === (int)$candidate['effectiveTs']
				&& (int)$candidate['effectiveTs'] <= $now;
		}

		return ($root['TYPE'] ?? null) === $candidate['type']
			&& $this->timestampOrNull($root['REMIND_DATE'] ?? null) === (int)$candidate['effectiveTs']
			&& (int)$candidate['effectiveTs'] <= $now;
	}

	public function getExceptionsByReminderIds(array $reminderIds): array
	{
		$reminderIds = $this->normalizeIds($reminderIds);
		if (empty($reminderIds))
		{
			return [];
		}

		$rows = ExceptionTable::query()
			->setSelect([
				'ID',
				'REMINDER_ID',
				'ORIGINAL_SLOT_AT',
				'EFFECTIVE_AT',
				'ACTION',
				'TRANSPORT',
			])
			->whereIn('REMINDER_ID', $reminderIds)
			->setOrder(['REMINDER_ID' => 'ASC', 'ORIGINAL_SLOT_AT' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;
		if (empty($rows))
		{
			return [];
		}

		$rolesByExceptionId = [];
		$exceptionIds = array_map('intval', array_column($rows, 'ID'));
		$recipientRows = ExceptionRecipientTable::query()
			->setSelect(['EXCEPTION_ID', 'ROLE'])
			->whereIn('EXCEPTION_ID', $exceptionIds)
			->fetchAll()
		;
		foreach ($recipientRows as $recipientRow)
		{
			$rolesByExceptionId[(int)$recipientRow['EXCEPTION_ID']][] = (string)$recipientRow['ROLE'];
		}

		$exceptions = [];
		foreach ($rows as $row)
		{
			$row = $this->normalizeException($row);
			$row['REMINDER_ID'] = (int)$row['REMINDER_ID'];
			$row['RECIPIENTS'] = $rolesByExceptionId[(int)$row['ID']] ?? [];
			$exceptions[(int)$row['REMINDER_ID']][] = $row;
		}

		return $exceptions;
	}

	private function getRootsByIds(array $reminderIds): array
	{
		$reminderIds = $this->normalizeIds($reminderIds);
		if (empty($reminderIds))
		{
			return [];
		}

		$rows = ReminderTable::query()
			->setSelect(self::ROOT_FIELDS)
			->whereIn('ID', $reminderIds)
			->fetchAll()
		;

		return array_column($rows, null, 'ID');
	}

	private function getSeriesByReminderIds(array $reminderIds): array
	{
		$reminderIds = $this->normalizeIds($reminderIds);
		if (empty($reminderIds))
		{
			return [];
		}

		$rows = SeriesTable::query()
			->setSelect(['*'])
			->whereIn('REMINDER_ID', $reminderIds)
			->fetchAll()
		;

		return array_column($rows, null, 'REMINDER_ID');
	}

	private function getTasksByIds(array $taskIds): array
	{
		$taskIds = $this->normalizeIds($taskIds);
		if (empty($taskIds))
		{
			return [];
		}

		// dates are read as text, otherwise the result converter turns them into objects and drops zero dates
		$sqlHelper = Application::getConnection()->getSqlHelper();
		$rows = TaskTable::query()
			->registerRuntimeField(
				new ExpressionField('FINGERPRINT_TITLE_HASH', $sqlHelper->getSha1Function('%s'), ['TITLE']),
			)
			->registerRuntimeField(
				new ExpressionField('FINGERPRINT_DEADLINE', $sqlHelper->castToChar('%s'), ['DEADLINE']),
			)
			->registerRuntimeField(
				new ExpressionField('FINGERPRINT_CHANGED_DATE', $sqlHelper->castToChar('%s'), ['CHANGED_DATE']),
			)
			->setSelect([
				...self::TASK_FIELDS,
				'FINGERPRINT_TITLE_HASH',
				'FINGERPRINT_DEADLINE',
				'FINGERPRINT_CHANGED_DATE',
			])
			->whereIn('ID', $taskIds)
			->fetchAll()
		;
		$accompliceIdsByTaskId = $this->getAccompliceIdsByTaskIds(array_column($rows, 'ID'));
		$tasks = [];
		foreach ($rows as $row)
		{
			$taskId = (int)$row['ID'];
			$tasks[$taskId] = $this->createTask(
				$row,
				$accompliceIdsByTaskId[$taskId] ?? [],
			);
		}

		return $tasks;
	}

	private function getAccompliceIdsByTaskIds(array $taskIds): array
	{
		$taskIds = $this->normalizeIds($taskIds);
		if (empty($taskIds))
		{
			return [];
		}

		$rows = MemberTable::query()
			->setSelect(['TASK_ID', 'USER_ID'])
			->whereIn('TASK_ID', $taskIds)
			->where('TYPE', MemberTable::MEMBER_TYPE_ACCOMPLICE)
			->fetchAll()
		;
		$accompliceIdsByTaskId = [];
		foreach ($rows as $row)
		{
			$accompliceIdsByTaskId[(int)$row['TASK_ID']][] = (int)$row['USER_ID'];
		}

		return $accompliceIdsByTaskId;
	}

	private function createTask(array $row, array $accompliceIds): Task
	{
		$creatorId = (int)($row['CREATED_BY'] ?? 0);
		$responsibleId = (int)($row['RESPONSIBLE_ID'] ?? 0);

		$task = new Task(
			id: (int)$row['ID'],
			title: (string)$row['TITLE'],
			creator: $creatorId > 0 ? User::mapFromId($creatorId) : null,
			responsible: $responsibleId > 0 ? User::mapFromId($responsibleId) : null,
			deadlineTs: $this->timestampOrNull($row['DEADLINE'] ?? null),
			group: new Group(id: (int)($row['GROUP_ID'] ?? 0)),
			accomplices: UserCollection::mapFromIds($accompliceIds),
			status: (new TaskStatusMapper())->mapToEnum((int)$row['STATUS']),
			changedTs: $this->timestampOrNull($row['CHANGED_DATE'] ?? null),
			siteId: (string)$row['SITE_ID'],
		);

		$this->taskFingerprints ??= new WeakMap();
		$this->taskFingerprints[$task] = [
			'TITLE_HASH' => $this->nullableString($row['FINGERPRINT_TITLE_HASH'] ?? null),
			'CREATED_BY' => $this->nullableInteger($row['CREATED_BY'] ?? null),
			'RESPONSIBLE_ID' => $this->nullableInteger($row['RESPONSIBLE_ID'] ?? null),
			'GROUP_ID' => $this->nullableInteger($row['GROUP_ID'] ?? null),
			'STATUS' => $this->nullableInteger($row['STATUS'] ?? null),
			'DEADLINE' => $this->nullableString($row['FINGERPRINT_DEADLINE'] ?? null),
			'CHANGED_DATE' => $this->nullableString($row['FINGERPRINT_CHANGED_DATE'] ?? null),
			'SITE_ID' => $this->nullableString($row['SITE_ID'] ?? null),
		];

		return $task;
	}

	public function lockTaskIfCurrent(Task $expectedTask): void
	{
		$taskAlias = 'DISPATCH_TASK';
		$row = $this->fetchSql(sprintf(
			'SELECT %s.ID FROM %s %s WHERE %s FOR UPDATE',
			$taskAlias,
			TaskTable::getTableName(),
			$taskAlias,
			implode(' AND ', $this->taskFingerprintConditions($expectedTask, $taskAlias)),
		));
		if (!is_array($row))
		{
			throw new ReminderDispatchStateChangedException();
		}
	}

	/**
	 * The locking read returns the latest committed deadline, which stays in force until the transaction ends.
	 */
	public function lockTaskDeadline(int $taskId): ?int
	{
		$row = $this->fetchSql(sprintf(
			'SELECT ID, DEADLINE FROM %s WHERE ID = %d FOR UPDATE',
			TaskTable::getTableName(),
			$taskId,
		));
		if (!is_array($row))
		{
			throw new ReminderDispatchStateChangedException();
		}

		return $this->timestampOrNull($row['DEADLINE'] ?? null);
	}

	public function deleteCompatibleIfCurrent(
		array $candidate,
		?array $expectedRoot = null,
		?Reminder $expectedReminder = null,
		?Task $expectedTask = null,
	): bool
	{
		$reminderId = (int)$candidate['id'];
		$where = $expectedRoot !== null && $expectedReminder !== null
			? $this->compatibleFingerprintSql($candidate, $expectedRoot, $expectedReminder, $expectedTask)
			: sprintf(
				'ID = %d AND TYPE = %s AND REMIND_DATE = %s',
				$reminderId,
				$this->quoteSqlString((string)$candidate['type']),
				$this->dateSql((int)$candidate['effectiveTs']),
			);
		$this->executeSql(sprintf(
			'DELETE FROM %s WHERE %s',
			ReminderTable::getTableName(),
			$where,
		));
		if ($this->affectedRows() !== 1)
		{
			return false;
		}

		$this->deleteAggregateDependencies($reminderId);

		return true;
	}

	public function countExceptionsInRange(int $reminderId, int $firstTs, int $lastTs): int
	{
		$tolerance = RecurrenceCalculator::SLOT_MATCH_TOLERANCE;

		return (int)ExceptionTable::query()
			->where('REMINDER_ID', $reminderId)
			->where('ORIGINAL_SLOT_AT', '>=', DateTime::createFromTimestamp($firstTs - $tolerance))
			->where('ORIGINAL_SLOT_AT', '<=', DateTime::createFromTimestamp($lastTs + $tolerance))
			->queryCountTotal()
		;
	}

	public function getExceptionAt(int $reminderId, int $originalTs): ?array
	{
		$tolerance = RecurrenceCalculator::SLOT_MATCH_TOLERANCE;
		$row = ExceptionTable::query()
			->setSelect(['ID', 'ORIGINAL_SLOT_AT', 'EFFECTIVE_AT', 'ACTION', 'TRANSPORT'])
			->where('REMINDER_ID', $reminderId)
			->where('ORIGINAL_SLOT_AT', '>=', DateTime::createFromTimestamp($originalTs - $tolerance))
			->where('ORIGINAL_SLOT_AT', '<=', DateTime::createFromTimestamp($originalTs + $tolerance))
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $this->normalizeException($row) : null;
	}

	public function getLatestDueOverride(int $reminderId, int $now): ?array
	{
		$row = ExceptionTable::query()
			->setSelect(['ID', 'ORIGINAL_SLOT_AT', 'EFFECTIVE_AT', 'ACTION', 'TRANSPORT'])
			->where('REMINDER_ID', $reminderId)
			->where('ACTION', ExceptionTable::ACTION_OVERRIDE)
			->where('EFFECTIVE_AT', '<=', DateTime::createFromTimestamp($now))
			->setOrder(['EFFECTIVE_AT' => 'DESC', 'ORIGINAL_SLOT_AT' => 'DESC', 'ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $this->normalizeException($row) : null;
	}

	public function getExceptionRecipients(int $exceptionId): array
	{
		return array_column(
			ExceptionRecipientTable::query()
				->setSelect(['ROLE'])
				->where('EXCEPTION_ID', $exceptionId)
				->fetchAll(),
			'ROLE',
		);
	}

	public function countDueExceptionsByAction(int $reminderId, string $action, int $now): int
	{
		return (int)ExceptionTable::query()
			->where('REMINDER_ID', $reminderId)
			->where('ACTION', $action)
			->where('ORIGINAL_SLOT_AT', '<=', DateTime::createFromTimestamp($now))
			->queryCountTotal()
		;
	}

	public function settleExceptions(
		int $reminderId,
		int $now,
		?int $nextBaseSlotAt,
		?int $selectedOverrideId,
		bool $selectedOverrideSent,
		bool $preserveFutureOverrides = false,
	): void
	{
		$dueMarkerCondition = sprintf(
			'REMINDER_ID = %d AND ACTION IN (\'%s\', \'%s\') AND ORIGINAL_SLOT_AT <= %s',
			$reminderId,
			ExceptionTable::ACTION_SKIP,
			ExceptionTable::ACTION_EARLY_DELIVERED,
			$this->dateSql($now),
		);
		$this->deleteExceptionsBySql($dueMarkerCondition);

		$reconciledSource = match (true)
		{
			$nextBaseSlotAt !== null => 'ORIGINAL_SLOT_AT < ' . $this->dateSql($nextBaseSlotAt),
			$preserveFutureOverrides => 'ORIGINAL_SLOT_AT <= ' . $this->dateSql($now),
			default => '1 = 1',
		};
		$dueReconciledOverrides = sprintf(
			'REMINDER_ID = %d AND ACTION = \'%s\' AND EFFECTIVE_AT <= %s AND (%s)',
			$reminderId,
			ExceptionTable::ACTION_OVERRIDE,
			$this->dateSql($now),
			$reconciledSource,
		);
		$this->deleteExceptionsBySql($dueReconciledOverrides);

		if ($nextBaseSlotAt === null)
		{
			if (!$preserveFutureOverrides)
			{
				return;
			}

			$pendingOverrides = sprintf(
				'REMINDER_ID = %d AND ACTION = \'%s\' AND EFFECTIVE_AT <= %s AND ORIGINAL_SLOT_AT > %s',
				$reminderId,
				ExceptionTable::ACTION_OVERRIDE,
				$this->dateSql($now),
				$this->dateSql($now),
			);
		}
		else
		{
			$pendingOverrides = sprintf(
				'REMINDER_ID = %d AND ACTION = \'%s\' AND EFFECTIVE_AT <= %s AND ORIGINAL_SLOT_AT >= %s',
				$reminderId,
				ExceptionTable::ACTION_OVERRIDE,
				$this->dateSql($now),
				$this->dateSql($nextBaseSlotAt),
			);
		}
		$this->deleteExceptionRecipientsBySql($pendingOverrides);
		if ($selectedOverrideSent && $selectedOverrideId !== null)
		{
			$this->updateExceptionsBySql(
				$pendingOverrides . ' AND ID = ' . $selectedOverrideId,
				ExceptionTable::ACTION_EARLY_DELIVERED,
			);
			$pendingOverrides .= ' AND ID <> ' . $selectedOverrideId;
		}
		$this->updateExceptionsBySql($pendingOverrides, ExceptionTable::ACTION_SKIP);
	}

	public function getEarliestOverrideAt(int $reminderId): ?int
	{
		$row = ExceptionTable::query()
			->setSelect(['EFFECTIVE_AT'])
			->where('REMINDER_ID', $reminderId)
			->where('ACTION', ExceptionTable::ACTION_OVERRIDE)
			->setOrder(['EFFECTIVE_AT' => 'ASC', 'ORIGINAL_SLOT_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit(1)
			->fetch()
		;

		return $this->timestampOrNull($row['EFFECTIVE_AT'] ?? null);
	}

	public function updateSeriesState(
		int $reminderId,
		int $expectedVersion,
		int $consumedCount,
		?int $nextBaseSlotAt,
		?int $nextExecutionAt,
		?int $nextOccurrenceAt,
		?string $pauseReason = null,
		?Task $expectedTask = null,
	): void
	{
		$where = sprintf(
			'REMINDER_ID = %d AND VERSION = %d',
			$reminderId,
			$expectedVersion,
		);
		if ($expectedTask !== null)
		{
			$where .= ' AND ' . $this->taskFingerprintSql($expectedTask, $expectedTask->getId());
		}
		$this->executeSql(sprintf(
			'UPDATE %s SET VERSION = VERSION + 1, CONSUMED_COUNT = %d, '
			. 'NEXT_BASE_SLOT_AT = %s, NEXT_EXECUTION_AT = %s, '
			. 'PAUSE_REASON = %s WHERE %s',
			SeriesTable::getTableName(),
			$consumedCount,
			$this->nullableDateSql($nextBaseSlotAt),
			$this->nullableDateSql($nextExecutionAt),
			$pauseReason === null ? 'NULL' : $this->quoteSqlString($pauseReason),
			$where,
		));
		if ($this->affectedRows() !== 1)
		{
			throw new ReminderDispatchStateChangedException();
		}

		if ($nextOccurrenceAt !== null)
		{
			$this->executeSql(sprintf(
				'UPDATE %s SET REMIND_DATE = %s WHERE ID = %d AND TYPE = \'%s\'',
				ReminderTable::getTableName(),
				$this->dateSql($nextOccurrenceAt),
				$reminderId,
				ReminderTable::TYPE_SERIES,
			));
		}
	}

	public function deleteSeriesIfCurrent(
		int $reminderId,
		int $expectedVersion,
		?Task $expectedTask = null,
		?int $expectedTaskId = null,
	): void
	{
		$where = sprintf(
			'REMINDER_ID = %d AND VERSION = %d',
			$reminderId,
			$expectedVersion,
		);
		if ($expectedTask !== null)
		{
			$where .= ' AND ' . $this->taskFingerprintSql($expectedTask, $expectedTask->getId());
		}
		elseif ($expectedTaskId !== null)
		{
			$where .= ' AND ' . $this->taskFingerprintSql(null, $expectedTaskId);
		}
		$this->executeSql(sprintf(
			'DELETE FROM %s WHERE %s',
			SeriesTable::getTableName(),
			$where,
		));
		if ($this->affectedRows() !== 1)
		{
			throw new ReminderDispatchStateChangedException();
		}

		$this->deleteAggregateDependencies($reminderId);
		$this->executeSql(sprintf(
			'DELETE FROM %s WHERE ID = %d AND TYPE = %s',
			ReminderTable::getTableName(),
			$reminderId,
			$this->quoteSqlString(ReminderTable::TYPE_SERIES),
		));
		if ($this->affectedRows() !== 1)
		{
			throw new ReminderDispatchStateChangedException();
		}
	}

	public function advanceLegacyIfCurrent(array $candidate, int $nextRemindTs): bool
	{
		$this->executeSql(sprintf(
			'UPDATE %s SET REMIND_DATE = %s WHERE ID = %d AND TYPE = %s AND REMIND_DATE = %s',
			ReminderTable::getTableName(),
			$this->dateSql($nextRemindTs),
			(int)$candidate['id'],
			$this->quoteSqlString(ReminderTable::TYPE_RECURRING),
			$this->dateSql((int)$candidate['effectiveTs']),
		));

		return $this->affectedRows() === 1;
	}

	public function rescheduleDeadlineIfCurrent(
		array $candidate,
		int $nextRemindTs,
		array $expectedRoot,
		Reminder $expectedReminder,
		Task $expectedTask,
	): bool
	{
		$this->executeSql(sprintf(
			'UPDATE %s SET REMIND_DATE = %s WHERE %s',
			ReminderTable::getTableName(),
			$this->dateSql($nextRemindTs),
			$this->compatibleFingerprintSql(
				$candidate,
				$expectedRoot,
				$expectedReminder,
				$expectedTask,
			),
		));

		return $this->affectedRows() === 1;
	}

	private function normalizeException(array $row): array
	{
		$row['ID'] = (int)$row['ID'];
		$row['ORIGINAL_SLOT_AT'] = $this->timestampOrNull($row['ORIGINAL_SLOT_AT']);
		$row['EFFECTIVE_AT'] = $this->timestampOrNull($row['EFFECTIVE_AT']);

		return $row;
	}

	private function normalizeIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
	}

	private function compatibleFingerprintSql(
		array $candidate,
		array $expectedRoot,
		Reminder $expectedReminder,
		?Task $expectedTask,
	): string
	{
		$reminderId = (int)$candidate['id'];
		$conditions = [
			'ID = ' . $reminderId,
			'USER_ID = ' . (int)$expectedRoot['USER_ID'],
			'TASK_ID = ' . (int)$expectedRoot['TASK_ID'],
			'TYPE = ' . $this->quoteSqlString((string)$candidate['type']),
			'TRANSPORT = ' . $this->quoteSqlString((string)$expectedRoot['TRANSPORT']),
			$this->nullableStringCondition(
				'RECEPIENT_TYPE',
				$this->nullableString($expectedRoot['RECEPIENT_TYPE'] ?? null),
			),
			'REMIND_DATE = ' . $this->dateSql((int)$candidate['effectiveTs']),
			$this->nullableIntegerCondition(
				'BEFORE_DEADLINE',
				isset($expectedRoot['BEFORE_DEADLINE']) ? (int)$expectedRoot['BEFORE_DEADLINE'] : null,
			),
			$this->rruleCondition($expectedRoot['RRULE'] ?? null),
			$this->taskFingerprintSql($expectedTask, (int)$expectedRoot['TASK_ID']),
			$this->recipientFingerprintSql($reminderId, $expectedRoot, $expectedReminder),
		];

		return implode(' AND ', $conditions);
	}

	private function taskFingerprintSql(?Task $task, int $expectedTaskId): string
	{
		if ($task === null)
		{
			return sprintf(
				'NOT EXISTS (SELECT 1 FROM %s DISPATCH_TASK WHERE DISPATCH_TASK.ID = %d)',
				TaskTable::getTableName(),
				$expectedTaskId,
			);
		}

		$taskAlias = 'DISPATCH_TASK';
		$conditions = $this->taskFingerprintConditions($task, $taskAlias);

		return sprintf(
			'EXISTS (SELECT 1 FROM %s %s WHERE %s)',
			TaskTable::getTableName(),
			$taskAlias,
			implode(' AND ', $conditions),
		);
	}

	private function rruleCondition(mixed $rrule): string
	{
		if (!empty($rrule))
		{
			return 'RRULE = ' . $this->quoteSqlString(Json::encode($rrule, 0));
		}

		// the array field stores an empty rule it was given as an encoded value instead of NULL
		return "(RRULE IS NULL OR RRULE IN ('', 'null', '[]'))";
	}

	private function taskFingerprintConditions(Task $task, string $taskAlias): array
	{
		$titleHash = Application::getConnection()
			->getSqlHelper()
			->getSha1Function("{$taskAlias}.TITLE");
		$stored = $this->taskFingerprints === null ? null : ($this->taskFingerprints[$task] ?? null);
		if (is_array($stored))
		{
			return [
				"{$taskAlias}.ID = {$task->getId()}",
				$this->nullableStringCondition($titleHash, $stored['TITLE_HASH']),
				$this->nullableIntegerCondition("{$taskAlias}.CREATED_BY", $stored['CREATED_BY']),
				$this->nullableIntegerCondition("{$taskAlias}.RESPONSIBLE_ID", $stored['RESPONSIBLE_ID']),
				$this->nullableIntegerCondition("{$taskAlias}.GROUP_ID", $stored['GROUP_ID']),
				$this->nullableIntegerCondition("{$taskAlias}.STATUS", $stored['STATUS']),
				$this->nullableStringCondition("{$taskAlias}.DEADLINE", $stored['DEADLINE']),
				$this->nullableStringCondition("{$taskAlias}.CHANGED_DATE", $stored['CHANGED_DATE']),
				$this->nullableStringCondition("{$taskAlias}.SITE_ID", $stored['SITE_ID']),
				$this->accompliceFingerprintSql($task),
			];
		}

		$encodedTitle = Emoji::encode((string)$task->title);

		return [
			"{$taskAlias}.ID = {$task->getId()}",
			$titleHash . ' = ' . $this->quoteSqlString(sha1($encodedTitle)),
			"{$taskAlias}.CREATED_BY = " . (int)$task->creator?->getId(),
			"{$taskAlias}.RESPONSIBLE_ID = " . (int)$task->responsible?->getId(),
			"{$taskAlias}.GROUP_ID = " . (int)$task->group?->getId(),
			$this->nullableIntegerCondition(
				"{$taskAlias}.STATUS",
				$task->status === null ? null : (new TaskStatusMapper())->mapFromEnum($task->status),
			),
			$this->nullableDateCondition("{$taskAlias}.DEADLINE", $task->deadlineTs),
			$this->nullableDateCondition("{$taskAlias}.CHANGED_DATE", $task->changedTs),
			"{$taskAlias}.SITE_ID = " . $this->quoteSqlString((string)$task->siteId),
			$this->accompliceFingerprintSql($task),
		];
	}

	private function accompliceFingerprintSql(Task $task): string
	{
		$userIds = array_values(array_unique(array_map(
			'intval',
			$task->accomplices?->getIdList() ?? [],
		)));
		$tableName = MemberTable::getTableName();
		$memberType = $this->quoteSqlString(MemberTable::MEMBER_TYPE_ACCOMPLICE);
		$taskId = $task->getId();
		$condition = sprintf(
			'(SELECT COUNT(DISTINCT DISPATCH_MEMBER.USER_ID) FROM %s DISPATCH_MEMBER '
			. 'WHERE DISPATCH_MEMBER.TASK_ID = %d AND DISPATCH_MEMBER.TYPE = %s) = %d',
			$tableName,
			$taskId,
			$memberType,
			count($userIds),
		);
		foreach ($userIds as $userId)
		{
			$condition .= sprintf(
				' AND EXISTS (SELECT 1 FROM %s DISPATCH_EXPECTED_MEMBER '
				. 'WHERE DISPATCH_EXPECTED_MEMBER.TASK_ID = %d '
				. 'AND DISPATCH_EXPECTED_MEMBER.TYPE = %s '
				. 'AND DISPATCH_EXPECTED_MEMBER.USER_ID = %d)',
				$tableName,
				$taskId,
				$memberType,
				$userId,
			);
		}

		return $condition;
	}

	private function recipientFingerprintSql(
		int $reminderId,
		array $expectedRoot,
		Reminder $expectedReminder,
	): string
	{
		$roles = array_values(array_filter(array_map(
			$this->mapRecipientToDatabaseRole(...),
			$expectedReminder->recipients ?? [$expectedReminder->recipient],
		)));
		$primaryRole = $expectedRoot['RECEPIENT_TYPE'] ?? null;
		$roles = array_values(array_unique(array_filter(
			$roles,
			static fn (string $role): bool => $role !== $primaryRole,
		)));
		$tableName = AdditionalRecipientTable::getTableName();
		$condition = sprintf(
			'(SELECT COUNT(DISTINCT DISPATCH_RECIPIENT.ROLE) FROM %s DISPATCH_RECIPIENT '
			. 'WHERE DISPATCH_RECIPIENT.REMINDER_ID = %d) = %d',
			$tableName,
			$reminderId,
			count($roles),
		);
		foreach ($roles as $role)
		{
			$condition .= sprintf(
				' AND EXISTS (SELECT 1 FROM %s DISPATCH_EXPECTED_RECIPIENT '
				. 'WHERE DISPATCH_EXPECTED_RECIPIENT.REMINDER_ID = %d '
				. 'AND DISPATCH_EXPECTED_RECIPIENT.ROLE = %s)',
				$tableName,
				$reminderId,
				$this->quoteSqlString($role),
			);
		}

		return $condition;
	}

	private function mapRecipientToDatabaseRole(?Reminder\Recipient $recipient): ?string
	{
		return match ($recipient)
		{
			Reminder\Recipient::Responsible => ReminderTable::RECIPIENT_TYPE_RESPONSIBLE,
			Reminder\Recipient::Creator => ReminderTable::RECIPIENT_TYPE_ORIGINATOR,
			Reminder\Recipient::Accomplice => ReminderTable::RECIPIENT_TYPE_ACCOMPLICE,
			Reminder\Recipient::Myself => ReminderTable::RECIPIENT_TYPE_SELF,
			default => null,
		};
	}

	private function nullableIntegerCondition(string $column, ?int $value): string
	{
		return $value === null ? "{$column} IS NULL" : "{$column} = {$value}";
	}

	private function nullableDateCondition(string $column, ?int $timestamp): string
	{
		return $timestamp === null ? "{$column} IS NULL" : "{$column} = " . $this->dateSql($timestamp);
	}

	private function nullableStringCondition(string $column, ?string $value): string
	{
		return $value === null ? "{$column} IS NULL" : "{$column} = " . $this->quoteSqlString($value);
	}

	private function nullableInteger(mixed $value): ?int
	{
		return $value === null ? null : (int)$value;
	}

	private function nullableString(mixed $value): ?string
	{
		return $value === null ? null : (string)$value;
	}

	private function deleteExceptionsBySql(string $where): void
	{
		$this->deleteExceptionRecipientsBySql($where);
		$this->executeSql(
			'DELETE FROM ' . ExceptionTable::getTableName() . ' WHERE ' . $where,
		);
	}

	protected function deleteAggregateDependencies(int $reminderId): void
	{
		$this->deleteExceptionRecipientsBySql('REMINDER_ID = ' . $reminderId);
		ExceptionTable::deleteByFilter(['=REMINDER_ID' => $reminderId]);
		SeriesTable::deleteByFilter(['=REMINDER_ID' => $reminderId]);
		AdditionalRecipientTable::deleteByFilter(['=REMINDER_ID' => $reminderId]);
	}

	private function deleteExceptionRecipientsBySql(string $where): void
	{
		$this->executeSql(
			'DELETE FROM ' . ExceptionRecipientTable::getTableName()
			. ' WHERE EXCEPTION_ID IN (SELECT ID FROM ' . ExceptionTable::getTableName() . ' WHERE ' . $where . ')',
		);
	}

	private function updateExceptionsBySql(string $where, string $action): void
	{
		$this->executeSql(
			'UPDATE ' . ExceptionTable::getTableName()
			. ' SET ACTION = ' . $this->quoteSqlString($action) . ", TRANSPORT = NULL WHERE {$where}",
		);
	}

	protected function fetchSql(string $sql): array|false
	{
		return Application::getConnection()->query($sql)->fetch();
	}

	protected function executeSql(string $sql): void
	{
		Application::getConnection()->queryExecute($sql);
	}

	protected function affectedRows(): int
	{
		return Application::getConnection()->getAffectedRowsCount();
	}

	protected function nullableDateSql(?int $timestamp): string
	{
		return $timestamp === null ? 'NULL' : $this->dateSql($timestamp);
	}

	protected function dateSql(int $timestamp): string
	{
		$value = DateTime::createFromTimestamp($timestamp)->format('Y-m-d H:i:s');

		return "'" . Application::getConnection()->getSqlHelper()->forSql($value) . "'";
	}

	protected function quoteSqlString(string $value): string
	{
		return "'" . Application::getConnection()->getSqlHelper()->forSql($value) . "'";
	}
}
