<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\Tasks\Internals\Task\Reminder\AdditionalRecipientTable;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionRecipientTable;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\Internals\Task\ReminderTable;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\Recipient;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindBy;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Reminder\RecipientMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Reminder\RemindViaMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\ReminderMapper;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceCalculator;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceRule;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderStoredIntervalValidator;
use Bitrix\Tasks\V2\Internal\Traits\TimestampTrait;
use Bitrix\Tasks\V2\Internal\Traits\TransactionTrait;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderLifecycleStateChangedException;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrencePauseReason;

class ReminderRepository implements ReminderRepositoryInterface
{
	use TimestampTrait;
	use TransactionTrait;

	private const LEGACY_TYPES = [
		ReminderTable::TYPE_COMMON,
		ReminderTable::TYPE_DEADLINE,
		ReminderTable::TYPE_RECURRING,
	];
	private const LEGACY_RECIPIENT_TYPES = [
		ReminderTable::RECIPIENT_TYPE_SELF,
		ReminderTable::RECIPIENT_TYPE_ORIGINATOR,
		ReminderTable::RECIPIENT_TYPE_RESPONSIBLE,
	];

	private const RECIPIENT_ORDER = [
		Recipient::Responsible->value,
		Recipient::Creator->value,
		Recipient::Accomplice->value,
		Recipient::Myself->value,
	];

	public function __construct(
		private readonly ReminderMapper $reminderMapper,
		private readonly RecipientMapper $recipientMapper,
		private readonly RemindViaMapper $remindViaMapper,
	)
	{

	}

	public function save(Reminder $reminder): int
	{
		return $this->transaction(function () use ($reminder): int {
			$this->lockReminderWrites([$reminder]);
			$this->assertUniqueDeadlineIntervals([$reminder]);

			return $this->saveInternal($reminder);
		});
	}

	public function promoteToSeries(Reminder $reminder, Reminder $expectedRoot): void
	{
		$this->transaction(function () use ($reminder, $expectedRoot): void {
			$taskId = (int)$reminder->taskId;
			$this->assertTasksExist([$taskId], $this->lockTasks([$taskId]));
			$this->assertRootIsPromotable($reminder->getId(), $taskId, $expectedRoot);

			$this->saveInternal($reminder);
		});
	}

	public function saveBatch(ReminderCollection $reminders): array
	{
		$remindersToSave = [];
		foreach ($reminders as $reminder)
		{
			$remindersToSave[] = $reminder;
		}

		return $this->transaction(function () use ($remindersToSave): array {
			$this->lockReminderWrites($remindersToSave);
			$this->assertUniqueDeadlineIntervals($remindersToSave);

			$ids = [];
			foreach ($remindersToSave as $reminder)
			{
				$ids[] = $this->saveInternal($reminder);
			}

			return $ids;
		});
	}

	public function replaceForOwner(int $taskId, int $userId, ReminderCollection $reminders): array
	{
		$remindersToSave = [];
		foreach ($reminders as $reminder)
		{
			if ((int)$reminder->taskId !== $taskId)
			{
				throw new SqlQueryException('Replacement reminder belongs to another task');
			}
			$remindersToSave[] = $reminder;
		}

		return $this->transaction(function () use ($taskId, $userId, $remindersToSave): array {
			$this->lockReminderWrites($remindersToSave, [$taskId]);

			$ids = array_map(
				'intval',
				array_column(
					ReminderTable::query()
						->setSelect(['ID'])
						->where('TASK_ID', $taskId)
						->where('USER_ID', $userId)
						->fetchAll(),
					'ID',
				),
			);
			$this->deleteAggregates($ids);

			$savedIds = [];
			foreach ($remindersToSave as $reminder)
			{
				$savedIds[] = $this->saveInternal($reminder);
			}

			return $savedIds;
		});
	}

	public function deleteByFilter(array $filter): void
	{
		// the query builder drops an empty condition, so its WHERE part comes back as null rather than ''
		$where = empty($filter) ? '' : trim((string)Query::buildFilterSql(ReminderTable::getEntity(), $filter));
		if ($where === '')
		{
			throw new ArgumentException('Deleting reminders by an empty filter is not allowed', 'filter');
		}

		$this->transaction(function () use ($filter): void {
			$this->lockTasks($this->getTaskIdsByReminderFilter($filter));

			$ids = array_map('intval', array_column($this->getReminderRowsByFilter($filter, ['ID']), 'ID'));
			$this->deleteAggregates($ids);
		});
	}

	public function deleteCompatibleByTaskAndUser(int $taskId, int $userId): void
	{
		$this->transaction(function () use ($taskId, $userId): void {
			$this->lockTasks([$taskId]);

			$ids = array_map(
				'intval',
				array_column(
					ReminderTable::query()
						->setSelect(['ID'])
						->where('TASK_ID', $taskId)
						->where('USER_ID', $userId)
						->whereIn('TYPE', self::LEGACY_TYPES)
						->whereIn('RECEPIENT_TYPE', self::LEGACY_RECIPIENT_TYPES)
						->fetchAll(),
					'ID',
				),
			);
			if (empty($ids))
			{
				return;
			}

			$extendedIds = array_map(
				'intval',
				array_column(
					AdditionalRecipientTable::query()
						->setSelect(['REMINDER_ID'])
						->whereIn('REMINDER_ID', $ids)
						->fetchAll(),
					'REMINDER_ID',
				),
			);

			$this->deleteAggregates(array_values(array_diff($ids, $extendedIds)));
		});
	}

	public function getAggregatesByTaskId(int $taskId): array
	{
		$roots = ReminderTable::query()
			->setSelect([
				'ID',
				'USER_ID',
				'TASK_ID',
				'REMIND_DATE',
				'TYPE',
				'TRANSPORT',
				'RECEPIENT_TYPE',
				'BEFORE_DEADLINE',
				'RRULE',
			])
			->where('TASK_ID', $taskId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$ids = array_map('intval', array_column($roots, 'ID'));
		if (empty($ids))
		{
			return [];
		}

		$additionalRecipients = $this->getAdditionalRecipients($ids);
		$series = $this->getSeries($ids);
		$exceptions = $this->getExceptions($ids);

		foreach ($roots as &$root)
		{
			$id = (int)$root['ID'];
			$root['ADDITIONAL_RECIPIENTS'] = $additionalRecipients[$id] ?? [];
			$root['SERIES'] = $series[$id] ?? null;
			$root['EXCEPTIONS'] = $exceptions[$id] ?? [];
		}
		unset($root);

		return $roots;
	}

	public function restoreAggregates(int $taskId, array $aggregates): void
	{
		$restoredAt = time();
		$this->transaction(function () use ($taskId, $aggregates, $restoredAt): void {
			$this->assertTasksExist([$taskId], $this->lockTasks([$taskId]));
			$taskDeadlineTs = $this->getTaskDeadlineTs($taskId);

			// a restore broken after this step leaves the task in the recycle bin, and the retry brings the snapshot
			// back once more; a task being restored has no reminders of its own, so the rows found here are the ones
			// the broken attempt wrote
			$this->deleteAggregates(array_map(
				'intval',
				array_column($this->getReminderRowsByFilter(['=TASK_ID' => $taskId], ['ID']), 'ID'),
			));

			foreach ($aggregates as $aggregate)
			{
				$additionalRecipients = (array)($aggregate['ADDITIONAL_RECIPIENTS'] ?? []);
				$series = $aggregate['SERIES'] ?? null;
				$exceptions = (array)($aggregate['EXCEPTIONS'] ?? []);
				if (is_array($series))
				{
					$prepared = $this->prepareSeriesForRestore(
						$aggregate,
						$series,
						$exceptions,
						$restoredAt,
						$taskDeadlineTs,
					);
					if ($prepared === null)
					{
						continue;
					}

					[$aggregate, $series, $exceptions] = $prepared;
				}

				unset(
					$aggregate['ID'],
					$aggregate['ADDITIONAL_RECIPIENTS'],
					$aggregate['SERIES'],
					$aggregate['EXCEPTIONS'],
				);
				$aggregate = $this->prepareRruleForRestore($aggregate);
				$aggregate['TASK_ID'] = $taskId;
				if (is_string($aggregate['REMIND_DATE'] ?? null))
				{
					$aggregate['REMIND_DATE'] = DateTime::createFromUserTime($aggregate['REMIND_DATE']);
				}

				$isSeries = ($aggregate['TYPE'] ?? null) === ReminderTable::TYPE_SERIES;
				if ($isSeries !== is_array($series))
				{
					throw new SqlQueryException('Reminder series aggregate is inconsistent');
				}

				$addResult = ReminderTable::add($aggregate);
				if (!$addResult->isSuccess())
				{
					throw new SqlQueryException($addResult->getError()?->getMessage());
				}

				$reminderId = (int)$addResult->getId();
				$this->addAdditionalRecipients($reminderId, $additionalRecipients);

				if ($isSeries)
				{
					unset($series['REMINDER_ID']);
					$seriesResult = SeriesTable::add(['REMINDER_ID' => $reminderId] + $series);
					if (!$seriesResult->isSuccess())
					{
						throw new SqlQueryException($seriesResult->getError()?->getMessage());
					}
				}

				$this->restoreExceptions($reminderId, $exceptions);
			}
		});
	}

	/**
	 * A snapshot holds RRULE decoded (an empty array for NULL) or, when it was taken by the old API,
	 * as the raw column value. The array field encodes any value it gets, so an empty rule must not
	 * reach it, otherwise the column stops being NULL.
	 */
	private function prepareRruleForRestore(array $aggregate): array
	{
		$rrule = $aggregate['RRULE'] ?? null;
		unset($aggregate['RRULE']);
		if (is_string($rrule) && $rrule !== '')
		{
			try
			{
				$rrule = Json::decode($rrule);
			}
			catch (ArgumentException)
			{
				$rrule = null;
			}
		}

		if (is_array($rrule) && !empty($rrule))
		{
			$aggregate['RRULE'] = $rrule;
		}
		elseif (($aggregate['TYPE'] ?? null) === ReminderTable::TYPE_RECURRING)
		{
			// the old API restored such a reminder as a one-time one, and without a rule it cannot recur
			$aggregate['TYPE'] = ReminderTable::TYPE_COMMON;
		}

		return $aggregate;
	}

	private function prepareSeriesForRestore(
		array $aggregate,
		array $series,
		array $exceptions,
		int $restoredAt,
		?int $taskDeadlineTs,
	): ?array
	{
		$pauseReason = $series['PAUSE_REASON'] ?? null;
		if ($pauseReason === SeriesTable::PAUSE_REASON_COMPLETED)
		{
			return [$aggregate, $series, $exceptions];
		}

		$rule = RecurrenceRule::fromSeries($series);
		$calculator = new RecurrenceCalculator();
		$exceptions = array_values(array_filter(
			$exceptions,
			function (array $exception) use ($restoredAt): bool {
				$action = (string)($exception['ACTION'] ?? '');
				$date = $action === ExceptionTable::ACTION_OVERRIDE
					? ($exception['EFFECTIVE_AT'] ?? null)
					: ($exception['ORIGINAL_SLOT_AT'] ?? null);

				return $this->timestamp($date) > $restoredAt;
			},
		));
		$nextBaseSlotAt = null;
		if ($pauseReason === null)
		{
			$nextBaseSlotAt = $calculator
				->firstOccurrenceAfter($rule, $restoredAt, $taskDeadlineTs)
				?->originalTs
			;
		}
		$nextOccurrence = $calculator->nextOccurrence($rule, $nextBaseSlotAt, $exceptions, $taskDeadlineTs);
		if ($nextOccurrence === null && $pauseReason === null)
		{
			return null;
		}

		$series['NEXT_BASE_SLOT_AT'] = $nextBaseSlotAt === null
			? null
			: DateTime::createFromTimestamp($nextBaseSlotAt);
		$series['NEXT_EXECUTION_AT'] = $nextOccurrence === null
			? null
			: DateTime::createFromTimestamp($nextOccurrence->effectiveTs);
		if ($nextOccurrence !== null)
		{
			$aggregate['REMIND_DATE'] = DateTime::createFromTimestamp($nextOccurrence->effectiveTs);
		}

		return [$aggregate, $series, $exceptions];
	}

	private function getTaskDeadlineTs(int $taskId): ?int
	{
		$row = TaskTable::query()
			->setSelect(['DEADLINE'])
			->where('ID', $taskId)
			->fetch()
		;

		return ($row['DEADLINE'] ?? null) instanceof DateTime
			? $row['DEADLINE']->getTimestamp()
			: null;
	}

	public function applyLifecycle(
		int $taskId,
		array $deleteTypes,
		array $seriesUpdates,
		array $deleteReminderIds = [],
		array $deleteExceptionIds = [],
		bool $manageTransaction = true,
	): void
	{
		$apply = function () use (
			$taskId,
			$deleteTypes,
			$seriesUpdates,
			$deleteReminderIds,
			$deleteExceptionIds,
		): void {
			$this->assertTasksExist([$taskId], $this->lockTasks([$taskId]));

			$expectedVersions = [];
			foreach ($seriesUpdates as $update)
			{
				if (array_key_exists('expectedVersion', $update))
				{
					$expectedVersions[(int)$update['id']] = (int)$update['expectedVersion'];
				}
			}

			$normalizedDeleteReminderIds = [];
			foreach ($deleteReminderIds as $deleteReminder)
			{
				if (is_array($deleteReminder))
				{
					$id = (int)($deleteReminder['id'] ?? 0);
					$expectedVersions[$id] = (int)($deleteReminder['expectedVersion'] ?? -1);
					$normalizedDeleteReminderIds[] = $id;
				}
				else
				{
					$normalizedDeleteReminderIds[] = (int)$deleteReminder;
				}
			}
			$deleteReminderIds = $normalizedDeleteReminderIds;
			$this->reserveLifecycleSeries($expectedVersions);

			if (!empty($deleteTypes))
			{
				$deleteReminderIds = array_merge(
					$deleteReminderIds,
					array_map(
						'intval',
						array_column(
							ReminderTable::query()
								->setSelect(['ID'])
								->where('TASK_ID', $taskId)
								->whereIn('TYPE', $deleteTypes)
								->fetchAll(),
							'ID',
						),
					),
				);
			}

			if (!empty($deleteExceptionIds))
			{
				ExceptionRecipientTable::deleteByFilter(['@EXCEPTION_ID' => $deleteExceptionIds]);
				ExceptionTable::deleteByFilter(['@ID' => $deleteExceptionIds]);
			}

			$this->deleteAggregates(array_values(array_unique(array_map('intval', $deleteReminderIds))));
			foreach ($seriesUpdates as $update)
			{
				$id = (int)$update['id'];
				$series = (array)$update['series'];
				unset($series['REMINDER_ID']);
				if (array_key_exists('expectedVersion', $update))
				{
					unset($series['VERSION']);
				}
				$result = SeriesTable::update($id, $series);
				if (!$result->isSuccess())
				{
					throw new SqlQueryException($result->getError()?->getMessage());
				}

				if (array_key_exists('nextRemindTs', $update) && $update['nextRemindTs'] !== null)
				{
					$result = ReminderTable::update($id, [
						'REMIND_DATE' => DateTime::createFromTimestamp((int)$update['nextRemindTs']),
					]);
					if (!$result->isSuccess())
					{
						throw new SqlQueryException($result->getError()?->getMessage());
					}
				}
			}
		};

		if ($manageTransaction)
		{
			$this->transaction($apply);

			return;
		}

		$apply();
	}

	private function reserveLifecycleSeries(array $expectedVersions): void
	{
		ksort($expectedVersions, SORT_NUMERIC);
		$connection = Application::getConnection();
		foreach ($expectedVersions as $reminderId => $expectedVersion)
		{
			$connection->queryExecute(
				'UPDATE ' . SeriesTable::getTableName()
				. ' SET VERSION = VERSION + 1'
				. ' WHERE REMINDER_ID = ' . (int)$reminderId
				. ' AND VERSION = ' . (int)$expectedVersion,
			);
			if ($connection->getAffectedRowsCount() !== 1)
			{
				throw new ReminderLifecycleStateChangedException();
			}
		}
	}

	public function mutateSeries(
		Reminder $reminder,
		?int $expectedVersion,
		?array $exception = null,
		array $deleteExceptionIds = [],
		array $clearRecipientExceptionIds = [],
		array $clearTransportExceptionIds = [],
	): void
	{
		$this->transaction(function () use (
			$reminder,
			$expectedVersion,
			$exception,
			$deleteExceptionIds,
			$clearRecipientExceptionIds,
			$clearTransportExceptionIds,
		): void {
			$this->lockReminderWrites([$reminder]);
			$this->applySeriesMutation(
				$reminder,
				$expectedVersion,
				$exception,
				$deleteExceptionIds,
				$clearRecipientExceptionIds,
				$clearTransportExceptionIds,
			);
		});
	}

	public function lockSeriesForUpdate(
		int $taskId,
		int $reminderId,
		int $expectedVersion,
	): array
	{
		$this->assertTasksExist([$taskId], $this->lockTasks([$taskId]));
		$taskDeadlineTs = $this->getTaskDeadlineTs($taskId);
		$lockedRoot = $this->lockRootForUpdate($reminderId);
		if ($lockedRoot === null)
		{
			throw ReminderException::fromReminderError(ReminderError::EDIT_CONFLICT, reason: 'deleted');
		}
		if ($lockedRoot['TASK_ID'] !== $taskId)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
		}

		$aggregate = null;
		foreach ($this->getAggregatesByTaskId($taskId) as $candidate)
		{
			if ((int)($candidate['ID'] ?? 0) === $reminderId)
			{
				$candidate['TASK_DEADLINE'] = $taskDeadlineTs;
				$aggregate = $candidate;

				break;
			}
		}
		$current = is_array($aggregate) ? $this->reminderMapper->mapToEntity($aggregate) : null;
		if ($current === null)
		{
			throw ReminderException::fromReminderError(ReminderError::EDIT_CONFLICT, reason: 'deleted');
		}
		if ((int)($current->series['version'] ?? -1) !== $expectedVersion)
		{
			throw ReminderException::fromReminderError(ReminderError::EDIT_CONFLICT, reason: 'changed');
		}

		return [$current, $aggregate];
	}

	public function applyLockedSeriesMutation(array $mutation, int $expectedVersion): void
	{
		$reminder = $mutation['reminder'] ?? null;
		if (!$reminder instanceof Reminder)
		{
			throw new SqlQueryException('Reminder series mutation is required');
		}

		try
		{
			$this->applySeriesMutation(
				$reminder,
				$expectedVersion,
				$mutation['exception'] ?? null,
				(array)($mutation['deleteExceptionIds'] ?? []),
				(array)($mutation['clearRecipientExceptionIds'] ?? []),
				(array)($mutation['clearTransportExceptionIds'] ?? []),
			);
		}
		catch (ReminderException $exception)
		{
			if ($exception->getReminderErrorCode() === ReminderError::SERIES_CHANGED)
			{
				throw ReminderException::fromReminderError(ReminderError::EDIT_CONFLICT, reason: 'changed');
			}

			throw $exception;
		}
	}

	/**
	 * A one-time reminder carries no series version, so the stored root row is the expectation instead:
	 * the promotion applies only while type and remind date are still the ones the new rule was built from,
	 * both read under the row lock. A competing promotion always retypes the root to TYPE_SERIES, so it is
	 * caught by that comparison; the series row is only looked at to refuse a row left inconsistent earlier.
	 */
	private function assertRootIsPromotable(int $reminderId, int $taskId, Reminder $expectedRoot): void
	{
		$root = $this->lockRootForUpdate($reminderId);
		if ($root === null)
		{
			throw ReminderException::fromReminderError(ReminderError::EDIT_CONFLICT, reason: 'deleted');
		}
		if ($root['TASK_ID'] !== $taskId)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
		}

		$expectedType = (string)($this->reminderMapper->mapFromEntity($expectedRoot)['TYPE'] ?? '');
		$matchesRoot = $root['TYPE'] === $expectedType
			&& $this->timestamp($root['REMIND_DATE']) === $this->timestamp($expectedRoot->nextRemindTs);
		if (!$matchesRoot || is_array(SeriesTable::getByPrimary($reminderId)->fetch()))
		{
			throw ReminderException::fromReminderError(ReminderError::EDIT_CONFLICT, reason: 'changed');
		}
	}

	/**
	 * Everything the callers compare the root row against comes back from the locking read itself: a plain
	 * read after the lock would still answer from the transaction snapshot and could miss a competitor that
	 * committed in between. REMIND_DATE arrives as a date object, the fetch applies the field converter.
	 */
	private function lockRootForUpdate(int $reminderId): ?array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$idField = $sqlHelper->quote('ID');
		$taskIdField = $sqlHelper->quote('TASK_ID');
		$typeField = $sqlHelper->quote('TYPE');
		$remindDateField = $sqlHelper->quote('REMIND_DATE');
		$table = $sqlHelper->quote(ReminderTable::getTableName());
		$row = $connection
			->query(
				"SELECT {$taskIdField}, {$typeField}, {$remindDateField} FROM {$table}"
				. " WHERE {$idField} = {$reminderId} FOR UPDATE",
			)
			->fetch()
		;
		if (!is_array($row))
		{
			return null;
		}

		return [
			'TASK_ID' => (int)$row['TASK_ID'],
			'TYPE' => (string)$row['TYPE'],
			'REMIND_DATE' => $row['REMIND_DATE'],
		];
	}

	private function applySeriesMutation(
		Reminder $reminder,
		?int $expectedVersion,
		?array $exception,
		array $deleteExceptionIds,
		array $clearRecipientExceptionIds,
		array $clearTransportExceptionIds,
	): void
	{
		$version = $this->bumpSeriesVersion($reminder->getId(), $expectedVersion);
		if ($exception !== null)
		{
			$existing = ExceptionTable::query()
				->setSelect(['ID'])
				->where('REMINDER_ID', $reminder->getId())
				->where('ORIGINAL_SLOT_AT', DateTime::createFromTimestamp((int)$exception['originalTs']))
				->fetch()
			;
			if (is_array($existing))
			{
				$deleteExceptionIds[] = (int)$existing['ID'];
			}
		}

		$this->deleteExceptions($deleteExceptionIds);
		$deleteExceptionMap = array_fill_keys(array_map('intval', $deleteExceptionIds), true);
		$clearRecipientExceptionIds = array_values(array_filter(
			array_map('intval', $clearRecipientExceptionIds),
			static fn (int $id): bool => !isset($deleteExceptionMap[$id]),
		));
		$clearTransportExceptionIds = array_values(array_filter(
			array_map('intval', $clearTransportExceptionIds),
			static fn (int $id): bool => !isset($deleteExceptionMap[$id]),
		));
		if (!empty($clearRecipientExceptionIds))
		{
			ExceptionRecipientTable::deleteByFilter(['@EXCEPTION_ID' => $clearRecipientExceptionIds]);
		}
		foreach ($clearTransportExceptionIds as $exceptionId)
		{
			$result = ExceptionTable::update($exceptionId, ['TRANSPORT' => null]);
			if (!$result->isSuccess())
			{
				throw new SqlQueryException($result->getError()?->getMessage());
			}
		}
		$this->deleteEmptyOverrideExceptions(array_values(array_unique([
			...$clearRecipientExceptionIds,
			...$clearTransportExceptionIds,
		])));
		if ($exception !== null)
		{
			$this->addException($reminder->getId(), $exception);
		}

		$this->saveInternal($reminder->cloneWith([
			'series' => array_replace($reminder->series ?? [], ['version' => $version]),
		]));
	}

	public function deleteSeries(int $reminderId, int $expectedVersion): void
	{
		$this->transaction(function () use ($reminderId, $expectedVersion): void {
			$root = $this->getReminderRootsByIds([$reminderId])[$reminderId] ?? null;
			if (is_array($root))
			{
				$this->lockTasks([(int)$root['TASK_ID']]);
			}

			$this->bumpSeriesVersion($reminderId, $expectedVersion);
			$this->deleteAggregates([$reminderId]);
		});
	}

	private function lockReminderWrites(array $reminders, array $additionalTaskIds = []): void
	{
		$taskIds = array_fill_keys($this->normalizeIds($additionalTaskIds), true);
		$expectedTaskIdByReminderId = [];
		foreach ($reminders as $reminder)
		{
			if (!$reminder instanceof Reminder)
			{
				throw new SqlQueryException('Reminder entity is required');
			}

			$taskId = (int)$reminder->taskId;
			if ($taskId <= 0)
			{
				throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
			}
			$taskIds[$taskId] = true;

			$reminderId = $reminder->getId();
			if ($reminderId > 0)
			{
				$expectedTaskIdByReminderId[$reminderId] = $taskId;
			}
		}

		$existingRoots = $this->getReminderRootsByIds(array_keys($expectedTaskIdByReminderId));
		foreach ($existingRoots as $root)
		{
			$taskIds[(int)$root['TASK_ID']] = true;
		}

		$taskIds = array_map('intval', array_keys($taskIds));
		$this->assertTasksExist($taskIds, $this->lockTasks($taskIds));

		if (empty($expectedTaskIdByReminderId))
		{
			return;
		}

		$currentRoots = $this->getReminderRootsByIds(array_keys($expectedTaskIdByReminderId));
		foreach ($expectedTaskIdByReminderId as $reminderId => $expectedTaskId)
		{
			$currentRoot = $currentRoots[$reminderId] ?? null;
			if (!is_array($currentRoot))
			{
				throw new SqlQueryException('Reminder aggregate no longer exists');
			}
			if ((int)$currentRoot['TASK_ID'] !== $expectedTaskId)
			{
				throw new SqlQueryException('Reminder task cannot be changed');
			}
		}
	}

	/**
	 * Runs under the task lock taken by lockReminderWrites, so the stored set cannot change in between.
	 * A reminder keeping its stored interval is skipped: rows saved for other reasons and duplicates
	 * inherited from the previous behaviour must stay editable.
	 */
	private function assertUniqueDeadlineIntervals(array $reminders): void
	{
		$storedIntervals = [];
		$claimedIntervals = [];
		foreach ($reminders as $reminder)
		{
			if (!$this->hasExplicitDeadlineInterval($reminder))
			{
				continue;
			}

			$taskId = (int)$reminder->taskId;
			$userId = (int)$reminder->userId;
			if ($userId <= 0)
			{
				continue;
			}

			$storedIntervals[$taskId][$userId] ??= $this->getStoredDeadlineIntervals($taskId, $userId);
			$stored = $storedIntervals[$taskId][$userId];
			if (($stored[(int)$reminder->getId()] ?? null) === $reminder->before)
			{
				continue;
			}

			if (ReminderStoredIntervalValidator::hasStoredInterval($stored, $reminder))
			{
				throw ReminderException::fromReminderError(
					ReminderError::INTERVAL_ALREADY_EXISTS,
					'reminder.before',
				);
			}

			if (in_array($reminder->before, $claimedIntervals[$taskId][$userId] ?? [], true))
			{
				throw ReminderException::fromReminderError(
					ReminderError::DUPLICATE_INTERVAL,
					'reminder.before',
				);
			}

			$claimedIntervals[$taskId][$userId][] = $reminder->before;
		}
	}

	private function hasExplicitDeadlineInterval(Reminder $reminder): bool
	{
		return $reminder->remindBy === RemindBy::Deadline
			&& $reminder->before !== null
			&& $reminder->recurrence === null;
	}

	private function getStoredDeadlineIntervals(int $taskId, int $userId): array
	{
		$rows = ReminderTable::query()
			->setSelect(['ID', 'BEFORE_DEADLINE'])
			->where('TASK_ID', $taskId)
			->where('USER_ID', $userId)
			->where('TYPE', ReminderTable::TYPE_DEADLINE)
			->whereNotNull('BEFORE_DEADLINE')
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'BEFORE_DEADLINE', 'ID'));
	}

	private function lockTasks(array $taskIds): array
	{
		$taskIds = $this->normalizeIds($taskIds);
		sort($taskIds, SORT_NUMERIC);
		if (empty($taskIds))
		{
			return [];
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$idField = $sqlHelper->quote('ID');
		$taskTable = $sqlHelper->quote(TaskTable::getTableName());
		$idList = implode(', ', $taskIds);
		// the primary key scan takes the locks in the ordered id sequence, so writers cannot deadlock each other
		$rows = $connection
			->query(
				"SELECT {$idField} FROM {$taskTable} WHERE {$idField} IN ({$idList})"
				. " ORDER BY {$idField} FOR UPDATE",
			)
			->fetchAll()
		;

		return array_fill_keys(array_map('intval', array_column($rows, 'ID')), true);
	}

	private function assertTasksExist(array $taskIds, array $lockedTaskIds): void
	{
		foreach ($this->normalizeIds($taskIds) as $taskId)
		{
			if (!isset($lockedTaskIds[$taskId]))
			{
				throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
			}
		}
	}

	private function getReminderRootsByIds(array $reminderIds): array
	{
		$reminderIds = $this->normalizeIds($reminderIds);
		if (empty($reminderIds))
		{
			return [];
		}

		$rows = ReminderTable::query()
			->setSelect(['ID', 'TASK_ID'])
			->whereIn('ID', $reminderIds)
			->fetchAll()
		;

		return array_column($rows, null, 'ID');
	}

	private function getTaskIdsByReminderFilter(array $filter): array
	{
		return $this->normalizeIds(array_column(
			$this->getReminderRowsByFilter($filter, ['TASK_ID']),
			'TASK_ID',
		));
	}

	private function getReminderRowsByFilter(array $filter, array $select): array
	{
		return ReminderTable::query()
			->setSelect($select)
			->setFilter($filter)
			->fetchAll()
		;
	}

	private function normalizeIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
	}

	private function saveInternal(Reminder $reminder): int
	{
		$recipients = $reminder->recipients === null ? null : $this->normalizeRecipients($reminder->recipients);
		if ($recipients !== null)
		{
			if (empty($recipients))
			{
				throw new SqlQueryException('Reminder recipients are required');
			}

			$reminder = $reminder->cloneWith(['recipient' => $recipients[0]]);
		}

		$id = $reminder->getId() > 0 ? $this->update($reminder) : $this->add($reminder);
		if ($recipients !== null)
		{
			$this->replaceAdditionalRecipients($id, array_slice($recipients, 1));
		}

		$this->saveSeries($id, $reminder);

		return $id;
	}

	private function saveSeries(int $id, Reminder $reminder): void
	{
		if ($reminder->recurrence === null)
		{
			SeriesTable::deleteByFilter(['=REMINDER_ID' => $id]);

			return;
		}

		$rule = RecurrenceRule::fromArray(
			$reminder->recurrence,
			(string)($reminder->recurrence['startDate'] ?? ''),
			(string)($reminder->recurrence['timeZoneId'] ?? 'UTC'),
			(int)($reminder->series['consumedCount'] ?? 0),
		);
		$series = $rule->toSeries(
			reminderId: $id,
			nextBaseSlotAt: $reminder->seriesState['nextBaseSlotAt'] ?? $reminder->nextRemindTs,
			nextExecutionAt: $reminder->seriesState['nextExecutionAt'] ?? $reminder->nextRemindTs,
			pauseReason: RecurrencePauseReason::tryFrom((string)($reminder->series['pauseReason'] ?? '')),
			version: (int)($reminder->series['version'] ?? 0),
		);

		$current = SeriesTable::getByPrimary($id)->fetch();
		$result = is_array($current)
			? SeriesTable::update($id, array_diff_key($series, ['REMINDER_ID' => true]))
			: SeriesTable::add($series);
		if (!$result->isSuccess())
		{
			throw new SqlQueryException($result->getError()?->getMessage());
		}
	}

	private function add(Reminder $reminder): int
	{
		$result = ReminderTable::add($this->reminderMapper->mapFromEntity($reminder));
		if (!$result->isSuccess())
		{
			throw new SqlQueryException($result->getError()?->getMessage());
		}

		return (int)$result->getId();
	}

	private function update(Reminder $reminder): int
	{
		$data = $this->reminderMapper->mapFromEntity($reminder);
		unset($data['ID']);
		if ($reminder->recurrence !== null)
		{
			// mapFromEntity writes only non-empty values, so a series drops an inherited interval explicitly
			$data['BEFORE_DEADLINE'] = null;
		}

		$result = ReminderTable::update($reminder->getId(), $data);
		if (!$result->isSuccess())
		{
			throw new SqlQueryException($result->getError()?->getMessage());
		}
		$currentRoot = $this->getReminderRootsByIds([$reminder->getId()])[$reminder->getId()] ?? null;
		if (!is_array($currentRoot))
		{
			throw new SqlQueryException('Reminder aggregate no longer exists');
		}
		if ((int)$currentRoot['TASK_ID'] !== (int)$reminder->taskId)
		{
			throw new SqlQueryException('Reminder task cannot be changed');
		}

		return (int)$result->getId();
	}

	private function normalizeRecipients(array $recipients): array
	{
		$normalized = [];
		foreach ($recipients as $recipient)
		{
			$recipient = $recipient instanceof Recipient ? $recipient : Recipient::tryFrom((string)$recipient);
			if ($recipient !== null)
			{
				$normalized[$recipient->value] = $recipient;
			}
		}

		$order = array_flip(self::RECIPIENT_ORDER);
		uasort(
			$normalized,
			static fn (Recipient $left, Recipient $right): int => $order[$left->value] <=> $order[$right->value],
		);

		return array_values($normalized);
	}

	private function replaceAdditionalRecipients(int $reminderId, array $recipients): void
	{
		AdditionalRecipientTable::deleteByFilter(['=REMINDER_ID' => $reminderId]);
		$this->addAdditionalRecipients($reminderId, $recipients);
	}

	private function addAdditionalRecipients(int $reminderId, array $recipients): void
	{
		$rows = [];
		foreach ($recipients as $recipient)
		{
			$role = $recipient instanceof Recipient
				? $this->recipientMapper->mapFromEnum($recipient)
				: (string)$recipient;
			$rows[] = [
				'REMINDER_ID' => $reminderId,
				'ROLE' => $role,
			];
		}

		if (!empty($rows))
		{
			$result = AdditionalRecipientTable::addMulti($rows, true);
			if (!$result->isSuccess())
			{
				throw new SqlQueryException($result->getError()?->getMessage());
			}
		}
	}

	private function deleteAggregates(array $ids): void
	{
		if (empty($ids))
		{
			return;
		}

		$exceptionIds = array_map(
			'intval',
			array_column(
				ExceptionTable::query()
					->setSelect(['ID'])
					->whereIn('REMINDER_ID', $ids)
					->fetchAll(),
				'ID',
			),
		);

		if (!empty($exceptionIds))
		{
			ExceptionRecipientTable::deleteByFilter(['@EXCEPTION_ID' => $exceptionIds]);
		}
		ExceptionTable::deleteByFilter(['@REMINDER_ID' => $ids]);
		SeriesTable::deleteByFilter(['@REMINDER_ID' => $ids]);
		AdditionalRecipientTable::deleteByFilter(['@REMINDER_ID' => $ids]);
		ReminderTable::deleteByFilter(['@ID' => $ids]);
	}

	private function bumpSeriesVersion(int $reminderId, ?int $expectedVersion): int
	{
		$connection = Application::getConnection();
		$condition = 'REMINDER_ID = ' . $reminderId;
		if ($expectedVersion !== null)
		{
			$condition .= ' AND VERSION = ' . $expectedVersion;
		}
		$connection->queryExecute(
			'UPDATE ' . SeriesTable::getTableName() . ' SET VERSION = VERSION + 1 WHERE ' . $condition,
		);
		if ($connection->getAffectedRowsCount() !== 1)
		{
			throw ReminderException::fromReminderError(ReminderError::SERIES_CHANGED, 'expectedSeriesVersion');
		}

		return (int)(SeriesTable::getByPrimary($reminderId)->fetch()['VERSION'] ?? 0);
	}

	private function deleteExceptions(array $ids): void
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (empty($ids))
		{
			return;
		}

		ExceptionRecipientTable::deleteByFilter(['@EXCEPTION_ID' => $ids]);
		ExceptionTable::deleteByFilter(['@ID' => $ids]);
	}

	private function deleteEmptyOverrideExceptions(array $ids): void
	{
		if (empty($ids))
		{
			return;
		}

		$rows = ExceptionTable::query()
			->setSelect(['ID', 'ORIGINAL_SLOT_AT', 'EFFECTIVE_AT', 'ACTION', 'TRANSPORT'])
			->whereIn('ID', $ids)
			->fetchAll()
		;
		$candidateIds = [];
		foreach ($rows as $row)
		{
			if (
				$row['ACTION'] === ExceptionTable::ACTION_OVERRIDE
				&& $row['TRANSPORT'] === null
				&& $this->timestamp($row['ORIGINAL_SLOT_AT']) === $this->timestamp($row['EFFECTIVE_AT'])
			)
			{
				$candidateIds[] = (int)$row['ID'];
			}
		}
		if (empty($candidateIds))
		{
			return;
		}

		$withRecipients = array_fill_keys(
			array_map(
				'intval',
				array_column(
					ExceptionRecipientTable::query()
						->setSelect(['EXCEPTION_ID'])
						->whereIn('EXCEPTION_ID', $candidateIds)
						->fetchAll(),
					'EXCEPTION_ID',
				),
			),
			true,
		);

		$this->deleteExceptions(array_values(array_filter(
			$candidateIds,
			static fn (int $id): bool => !isset($withRecipients[$id]),
		)));
	}

	private function addException(int $reminderId, array $exception): void
	{
		$remindVia = $exception['remindVia'] ?? null;
		$result = ExceptionTable::add([
			'REMINDER_ID' => $reminderId,
			'ORIGINAL_SLOT_AT' => DateTime::createFromTimestamp((int)$exception['originalTs']),
			'EFFECTIVE_AT' => DateTime::createFromTimestamp((int)$exception['effectiveTs']),
			'ACTION' => (string)$exception['action'],
			'TRANSPORT' => $remindVia === null ? null : $this->remindViaMapper->mapFromEnum($remindVia),
		]);
		if (!$result->isSuccess())
		{
			throw new SqlQueryException($result->getError()?->getMessage());
		}

		$rows = [];
		foreach ((array)($exception['recipients'] ?? []) as $recipient)
		{
			$rows[] = [
				'EXCEPTION_ID' => (int)$result->getId(),
				'ROLE' => $this->recipientMapper->mapFromEnum($recipient),
			];
		}
		if (!empty($rows))
		{
			$recipientResult = ExceptionRecipientTable::addMulti($rows, true);
			if (!$recipientResult->isSuccess())
			{
				throw new SqlQueryException($recipientResult->getError()?->getMessage());
			}
		}
	}

	private function getAdditionalRecipients(array $ids): array
	{
		$map = [];
		$rows = AdditionalRecipientTable::query()
			->setSelect(['REMINDER_ID', 'ROLE'])
			->whereIn('REMINDER_ID', $ids)
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$map[(int)$row['REMINDER_ID']][] = $row['ROLE'];
		}

		return $map;
	}

	private function getSeries(array $ids): array
	{
		$map = [];
		$rows = SeriesTable::query()
			->setSelect(['*'])
			->whereIn('REMINDER_ID', $ids)
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$map[(int)$row['REMINDER_ID']] = $row;
		}

		return $map;
	}

	private function getExceptions(array $ids): array
	{
		$map = [];
		$rows = ExceptionTable::query()
			->setSelect(['*'])
			->whereIn('REMINDER_ID', $ids)
			->setOrder(['REMINDER_ID' => 'ASC', 'ORIGINAL_SLOT_AT' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;
		$exceptionIds = array_map('intval', array_column($rows, 'ID'));
		$recipientMap = [];
		if (!empty($exceptionIds))
		{
			$recipientRows = ExceptionRecipientTable::query()
				->setSelect(['EXCEPTION_ID', 'ROLE'])
				->whereIn('EXCEPTION_ID', $exceptionIds)
				->fetchAll()
			;
			foreach ($recipientRows as $recipientRow)
			{
				$recipientMap[(int)$recipientRow['EXCEPTION_ID']][] = $recipientRow['ROLE'];
			}
		}

		foreach ($rows as $row)
		{
			$row['RECIPIENTS'] = $recipientMap[(int)$row['ID']] ?? [];
			$map[(int)$row['REMINDER_ID']][] = $row;
		}

		return $map;
	}

	private function restoreExceptions(int $reminderId, array $exceptions): void
	{
		foreach ($exceptions as $exception)
		{
			$recipients = (array)($exception['RECIPIENTS'] ?? []);
			unset($exception['ID'], $exception['REMINDER_ID'], $exception['RECIPIENTS']);
			$result = ExceptionTable::add(['REMINDER_ID' => $reminderId] + $exception);
			if (!$result->isSuccess())
			{
				throw new SqlQueryException($result->getError()?->getMessage());
			}

			$rows = array_map(
				static fn (string $role): array => [
					'EXCEPTION_ID' => (int)$result->getId(),
					'ROLE' => $role,
				],
				$recipients,
			);
			if (!empty($rows))
			{
				$recipientResult = ExceptionRecipientTable::addMulti($rows, true);
				if (!$recipientResult->isSuccess())
				{
					throw new SqlQueryException($recipientResult->getError()?->getMessage());
				}
			}
		}
	}
}
