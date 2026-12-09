<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\Task\Reminder\AdditionalRecipientTable;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionRecipientTable;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\Internals\Task\ReminderTable;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\ReminderMapper;

class ReminderReadRepository implements ReminderReadRepositoryInterface
{
	private const LEGACY_TYPES = [
		ReminderTable::TYPE_COMMON,
		ReminderTable::TYPE_DEADLINE,
		ReminderTable::TYPE_RECURRING,
	];
	private const READABLE_TYPES = [
		...self::LEGACY_TYPES,
		ReminderTable::TYPE_SERIES,
	];

	public function __construct(
		private readonly ReminderMapper $reminderMapper,
	)
	{

	}

	public function getById(int $id): ?Reminder
	{
		return $this->getByIds([$id])->getFirstEntity();
	}

	public function getByIds(array $ids): ReminderCollection
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
		if (empty($ids))
		{
			return new ReminderCollection();
		}

		$rows = ReminderTable::query()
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
			->whereIn('ID', $ids)
			->whereIn('TYPE', self::READABLE_TYPES)
			->exec()
			->fetchAll()
		;

		return $this->reminderMapper->mapToCollection($this->appendAggregateData($rows));
	}

	public function getByTaskId(int $taskId, ?int $userId = null, ?int $offset = null, ?int $limit = null): ReminderCollection
	{
		$query = $this->getVisibleRemindersQuery($taskId, $userId)
			->setSelect(['ID', 'USER_ID', 'TASK_ID', 'REMIND_DATE', 'TYPE', 'TRANSPORT', 'RECEPIENT_TYPE', 'BEFORE_DEADLINE', 'RRULE'])
			->setOrder(['REMIND_DATE' => 'DESC', 'ID' => 'DESC'])
		;

		if ($offset !== null)
		{
			$query->setOffset($offset);
		}

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		$rows = $this->appendAggregateData($query->exec()->fetchAll());

		return $this->reminderMapper->mapToCollection($rows);
	}

	public function getByDate(DateTime $reminderData, int $limit = 50): ReminderCollection
	{
		$rows = ReminderTable::query()
			->setSelect(['ID', 'USER_ID', 'TASK_ID', 'REMIND_DATE', 'TYPE', 'TRANSPORT', 'RECEPIENT_TYPE', 'BEFORE_DEADLINE', 'RRULE'])
			->where('REMIND_DATE', '<=', $reminderData)
			->whereIn('TYPE', self::LEGACY_TYPES)
			->setLimit($limit)
			->setOrder(['REMIND_DATE' => 'ASC', 'ID' => 'ASC'])
			->exec()
			->fetchAll()
		;

		return $this->reminderMapper->mapToCollection($this->appendAdditionalRecipients($rows));
	}

	public function getRecalculableDeadlineReminders(int $taskId): ReminderCollection
	{
		$rows = ReminderTable::query()
			->setSelect(['ID', 'USER_ID', 'TASK_ID', 'REMIND_DATE', 'TYPE', 'TRANSPORT', 'RECEPIENT_TYPE', 'BEFORE_DEADLINE'])
			->where('TASK_ID', '=', $taskId)
			->whereNotNull('BEFORE_DEADLINE')
			->where('TYPE', '=', ReminderTable::TYPE_DEADLINE)
			->exec()
			->fetchAll()
		;

		return $this->reminderMapper->mapToCollection($this->appendAdditionalRecipients($rows));
	}

	public function getRecurringReminders(int $taskId): ReminderCollection
	{
		$rows = ReminderTable::query()
			->setSelect(['ID', 'USER_ID', 'TASK_ID', 'REMIND_DATE', 'TYPE', 'TRANSPORT', 'RECEPIENT_TYPE', 'RRULE'])
			->where('TASK_ID', '=', $taskId)
			->whereNotNull('RRULE')
			->where('TYPE', '=', ReminderTable::TYPE_RECURRING)
			->exec()
			->fetchAll()
		;

		return $this->reminderMapper->mapToCollection($this->appendAdditionalRecipients($rows));
	}

	public function getDeadlineIntervals(int $taskId, int $userId): array
	{
		$rows = $this->getVisibleRemindersQuery($taskId, $userId)
			->setSelect(['ID', 'BEFORE_DEADLINE'])
			->where('TYPE', ReminderTable::TYPE_DEADLINE)
			->whereNotNull('BEFORE_DEADLINE')
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'BEFORE_DEADLINE', 'ID'));
	}

	public function getNumberOfReminders(int $taskId, int $userId): int
	{
		$task = TaskTable::query()
			->setSelect(['STATUS'])
			->where('ID', $taskId)
			->fetch()
		;
		if ((int)($task['STATUS'] ?? 0) === Status::COMPLETED)
		{
			return 0;
		}

		$row = $this->getVisibleRemindersQuery($taskId, $userId)
			->setSelect([new ExpressionField('CNT', 'COUNT(1)')])
			->fetch()
		;

		return (int)($row['CNT'] ?? 0);
	}

	private function getVisibleRemindersQuery(int $taskId, ?int $userId = null): Query
	{
		$query = ReminderTable::query()
			->where('TASK_ID', $taskId)
			->whereIn('TYPE', self::READABLE_TYPES)
			->where(ReminderVisibility::buildOrmFilter())
		;
		if ($userId !== null)
		{
			$query->where('USER_ID', $userId);
		}

		return $query;
	}

	private function appendAggregateData(array $rows): array
	{
		$rows = $this->appendAdditionalRecipients($rows);
		$rows = $this->appendSeries($rows);
		$rows = $this->appendExceptions($rows);

		return $this->appendTaskDeadlines($rows);
	}

	private function appendAdditionalRecipients(array $rows): array
	{
		$ids = array_map('intval', array_column($rows, 'ID'));
		if (empty($ids))
		{
			return $rows;
		}

		$recipients = [];
		$recipientRows = AdditionalRecipientTable::query()
			->setSelect(['REMINDER_ID', 'ROLE'])
			->whereIn('REMINDER_ID', $ids)
			->fetchAll()
		;
		foreach ($recipientRows as $recipientRow)
		{
			$recipients[(int)$recipientRow['REMINDER_ID']][] = $recipientRow['ROLE'];
		}

		foreach ($rows as &$row)
		{
			$row['ADDITIONAL_RECIPIENTS'] = $recipients[(int)$row['ID']] ?? [];
		}
		unset($row);

		return $rows;
	}

	private function appendSeries(array $rows): array
	{
		$ids = array_map('intval', array_column($rows, 'ID'));
		if (empty($ids))
		{
			return $rows;
		}

		$seriesByReminderId = [];
		$seriesRows = SeriesTable::query()
			->setSelect(['*'])
			->whereIn('REMINDER_ID', $ids)
			->fetchAll()
		;
		foreach ($seriesRows as $series)
		{
			$seriesByReminderId[(int)$series['REMINDER_ID']] = $series;
		}

		foreach ($rows as &$row)
		{
			$row['SERIES'] = $seriesByReminderId[(int)$row['ID']] ?? null;
		}
		unset($row);

		return $rows;
	}

	private function appendExceptions(array $rows): array
	{
		$ids = array_map('intval', array_column($rows, 'ID'));
		if (empty($ids))
		{
			return $rows;
		}

		$exceptionRows = ExceptionTable::query()
			->setSelect(['*'])
			->whereIn('REMINDER_ID', $ids)
			->setOrder(['REMINDER_ID' => 'ASC', 'ORIGINAL_SLOT_AT' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;
		$exceptionIds = array_map('intval', array_column($exceptionRows, 'ID'));
		$recipientsByExceptionId = [];
		if (!empty($exceptionIds))
		{
			$recipientRows = ExceptionRecipientTable::query()
				->setSelect(['EXCEPTION_ID', 'ROLE'])
				->whereIn('EXCEPTION_ID', $exceptionIds)
				->fetchAll()
			;
			foreach ($recipientRows as $recipientRow)
			{
				$recipientsByExceptionId[(int)$recipientRow['EXCEPTION_ID']][] = $recipientRow['ROLE'];
			}
		}

		$exceptionsByReminderId = [];
		foreach ($exceptionRows as $exception)
		{
			$exception['RECIPIENTS'] = $recipientsByExceptionId[(int)$exception['ID']] ?? [];
			$exceptionsByReminderId[(int)$exception['REMINDER_ID']][] = $exception;
		}

		foreach ($rows as &$row)
		{
			$row['EXCEPTIONS'] = $exceptionsByReminderId[(int)$row['ID']] ?? [];
		}
		unset($row);

		return $rows;
	}

	private function appendTaskDeadlines(array $rows): array
	{
		$taskIds = array_values(array_unique(array_map('intval', array_column($rows, 'TASK_ID'))));
		if (empty($taskIds))
		{
			return $rows;
		}

		$deadlinesByTaskId = [];
		$taskRows = TaskTable::query()
			->setSelect(['ID', 'DEADLINE'])
			->whereIn('ID', $taskIds)
			->fetchAll()
		;
		foreach ($taskRows as $taskRow)
		{
			$deadlinesByTaskId[(int)$taskRow['ID']] = $taskRow['DEADLINE'] ?? null;
		}

		foreach ($rows as &$row)
		{
			$row['TASK_DEADLINE'] = $deadlinesByTaskId[(int)$row['TASK_ID']] ?? null;
		}
		unset($row);

		return $rows;
	}
}
