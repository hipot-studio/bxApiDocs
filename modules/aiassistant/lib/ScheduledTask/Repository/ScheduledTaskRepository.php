<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Repository;

use Bitrix\AiAssistant\ScheduledTask\Enum\DeliveryMode;
use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\AiAssistant\ScheduledTask\Enum\TaskStatus;
use Bitrix\AiAssistant\ScheduledTask\Model\ScheduledTaskRunTable;
use Bitrix\AiAssistant\ScheduledTask\Model\ScheduledTaskTable;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

class ScheduledTaskRepository
{
	public const DEFAULT_BATCH_SIZE = 100;

	private ConditionalUpdater $conditionalUpdater;

	public function __construct(?ConditionalUpdater $conditionalUpdater = null)
	{
		$this->conditionalUpdater = $conditionalUpdater ?? new ConditionalUpdater();
	}

	public function create(array $fields): AddResult
	{
		return ScheduledTaskTable::add($fields);
	}

	public function hasAny(): bool
	{
		return ScheduledTaskTable::query()
			->setSelect(['ID'])
			->setLimit(1)
			->fetch() !== false
		;
	}

	/**
	 * Every column except STATE: dispatcher, queue and callback paths read the task every
	 * 60 seconds without cache and never need the state, see findStateById().
	 */
	public function findById(int $taskId): ?array
	{
		$row = ScheduledTaskTable::query()
			->setSelect([
				'ID',
				'USER_ID',
				'TITLE',
				'PROMPT',
				'SCHEDULE_TYPE',
				'SCHEDULE_DATA',
				'TIMEZONE',
				'NEXT_EXEC_AT',
				'DELIVERY_MODE',
				'DELIVERY_CHAT_ID',
				'STATUS',
				'VERSION',
				'CREATED_AT',
				'UPDATED_AT',
				'LAST_SUCCESS_AT',
				'LAST_SUCCESS_RUN_STARTED_AT',
			])
			->where('ID', $taskId)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	public function findStateById(int $taskId): ?array
	{
		$row = ScheduledTaskTable::query()
			->setSelect(['STATE', 'LAST_SUCCESS_AT'])
			->where('ID', $taskId)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	public function findByIdForUser(int $taskId, int $userId): ?array
	{
		if ($taskId < 1 || $userId < 1)
		{
			return null;
		}

		$row = ScheduledTaskTable::query()
			->setSelect(['*'])
			->where('ID', $taskId)
			->where('USER_ID', $userId)
			->whereNot('STATUS', TaskStatus::Cancelled->value)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	public function findForUser(int $userId, int $limit = self::DEFAULT_BATCH_SIZE, int $offset = 0): array
	{
		if ($userId < 1 || $limit < 1 || $offset < 0)
		{
			return [];
		}

		return ScheduledTaskTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->whereNot('STATUS', TaskStatus::Cancelled->value)
			->setOrder([
				'UPDATED_AT' => 'DESC',
				'ID' => 'DESC',
			])
			->setLimit($limit)
			->setOffset($offset)
			->fetchAll()
		;
	}

	public function countUnfinishedForUser(int $userId): int
	{
		if ($userId < 1)
		{
			return 0;
		}

		return (int)ScheduledTaskTable::query()
			->where('USER_ID', $userId)
			->whereIn('STATUS', [
				TaskStatus::Active->value,
				TaskStatus::Running->value,
				TaskStatus::Paused->value,
				TaskStatus::Failed->value,
			])
			->queryCountTotal()
		;
	}

	public function findDue(DateTime $dueAt, int $limit = self::DEFAULT_BATCH_SIZE): array
	{
		if ($limit < 1)
		{
			return [];
		}

		return ScheduledTaskTable::query()
			->setSelect([
				'ID',
				'SCHEDULE_TYPE',
				'SCHEDULE_DATA',
				'TIMEZONE',
				'NEXT_EXEC_AT',
				'STATUS',
				'VERSION',
			])
			->where('STATUS', TaskStatus::Active->value)
			->whereNotNull('NEXT_EXEC_AT')
			->where('NEXT_EXEC_AT', '<=', $dueAt)
			->setOrder([
				'NEXT_EXEC_AT' => 'ASC',
				'ID' => 'ASC',
			])
			->setLimit($limit)
			->fetchAll()
		;
	}

	public function updateIfVersion(int $taskId, int $expectedVersion, array $fields): bool
	{
		$allowedFields = array_intersect_key(
			$fields,
			array_fill_keys([
				'TITLE',
				'PROMPT',
				'SCHEDULE_TYPE',
				'SCHEDULE_DATA',
				'TIMEZONE',
				'NEXT_EXEC_AT',
				'DELIVERY_MODE',
				'DELIVERY_CHAT_ID',
				'STATUS',
				'VERSION',
				'UPDATED_AT',
			], true),
		);

		return $this->conditionalUpdater->update(
			ScheduledTaskTable::class,
			Query::filter()
				->where('ID', $taskId)
				->where('VERSION', $expectedVersion),
			$allowedFields,
		);
	}

	/**
	 * @param TaskStatus[] $allowedStatuses
	 */
	public function updateForUserIfVersionAndStatus(
		int $taskId,
		int $userId,
		int $expectedVersion,
		array $allowedStatuses,
		array $fields,
	): bool
	{
		$statuses = array_map(
			static fn(TaskStatus $status): string => $status->value,
			$allowedStatuses,
		);
		if ($taskId < 1 || $userId < 1 || $expectedVersion < 1 || $statuses === [])
		{
			return false;
		}

		$allowedFields = array_intersect_key(
			$fields,
			array_fill_keys([
				'TITLE',
				'PROMPT',
				'SCHEDULE_TYPE',
				'SCHEDULE_DATA',
				'TIMEZONE',
				'NEXT_EXEC_AT',
				'DELIVERY_MODE',
				'DELIVERY_CHAT_ID',
				'STATUS',
				'VERSION',
				'UPDATED_AT',
			], true),
		);

		return $this->conditionalUpdater->update(
			ScheduledTaskTable::class,
			Query::filter()
				->where('ID', $taskId)
				->where('USER_ID', $userId)
				->where('VERSION', $expectedVersion)
				->whereIn('STATUS', $statuses),
			$allowedFields,
		);
	}

	/**
	 * Stores the chat materialized for the "new" delivery mode. VERSION and UPDATED_AT stay
	 * untouched: bumping them would skip already queued runs and shift the cleanup window,
	 * and the version/mode conditions keep concurrent owner changes out of reach.
	 */
	public function updateDeliveryChat(int $taskId, int $expectedVersion, int $chatId): bool
	{
		if ($taskId < 1 || $expectedVersion < 1 || $chatId < 1)
		{
			return false;
		}

		return $this->conditionalUpdater->update(
			ScheduledTaskTable::class,
			Query::filter()
				->where('ID', $taskId)
				->where('VERSION', $expectedVersion)
				->where('DELIVERY_MODE', DeliveryMode::New->value),
			['DELIVERY_CHAT_ID' => $chatId],
		);
	}

	/**
	 * Stores the outcome of a succeeded run; a null state keeps the previous one. VERSION and
	 * UPDATED_AT stay untouched: bumping them would skip already queued runs and shift the cleanup
	 * window. No version condition: the state must survive the owner's edits of the task.
	 *
	 * Of overlapping runs the later started one wins whatever order they are finalized in: the write
	 * happens only when the stored success belongs to a run started strictly earlier, and it stores
	 * the start of this run in LAST_SUCCESS_RUN_STARTED_AT. A run without a start time cannot prove
	 * it is newer and stores only the first success.
	 */
	public function updateSuccessState(
		int $taskId,
		?string $state,
		DateTime $succeededAt,
		?DateTime $runStartedAt,
	): bool
	{
		if ($taskId < 1)
		{
			return false;
		}

		$fields = ['LAST_SUCCESS_AT' => $succeededAt];
		if ($state !== null)
		{
			$fields['STATE'] = $state;
		}

		if ($runStartedAt === null)
		{
			$notOutdated = Query::filter()->whereNull('LAST_SUCCESS_AT');
		}
		else
		{
			$fields['LAST_SUCCESS_RUN_STARTED_AT'] = $runStartedAt;
			$notOutdated = Query::filter()
				->logic('or')
				->whereNull('LAST_SUCCESS_RUN_STARTED_AT')
				->where('LAST_SUCCESS_RUN_STARTED_AT', '<', $runStartedAt)
			;
		}

		return $this->conditionalUpdater->update(
			ScheduledTaskTable::class,
			Query::filter()
				->where('ID', $taskId)
				->where($notOutdated),
			$fields,
		);
	}

	public function transitionStatus(int $taskId, TaskStatus $from, TaskStatus $to): bool
	{
		return $this->conditionalUpdater->update(
			ScheduledTaskTable::class,
			Query::filter()
				->where('ID', $taskId)
				->where('STATUS', $from->value),
			[
				'STATUS' => $to->value,
				'UPDATED_AT' => new DateTime(),
			],
		);
	}

	public function transitionStatusIfVersion(
		int $taskId,
		int $expectedVersion,
		TaskStatus $from,
		TaskStatus $to,
	): bool
	{
		return $this->conditionalUpdater->update(
			ScheduledTaskTable::class,
			Query::filter()
				->where('ID', $taskId)
				->where('VERSION', $expectedVersion)
				->where('STATUS', $from->value),
			[
				'STATUS' => $to->value,
				'UPDATED_AT' => new DateTime(),
			],
		);
	}

	public function findTerminalForCleanup(
		DateTime $updatedBefore,
		int $limit = self::DEFAULT_BATCH_SIZE,
	): array
	{
		if ($limit < 1)
		{
			return [];
		}

		return ScheduledTaskTable::query()
			->setSelect(['ID'])
			->where($this->terminalForCleanupFilter())
			->where('UPDATED_AT', '<=', $updatedBefore)
			->setOrder(['UPDATED_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;
	}

	public function deleteTerminalForCleanup(array $taskIds, DateTime $updatedBefore): int
	{
		$taskIds = array_values(array_unique(array_filter(
			array_map('intval', $taskIds),
			static fn(int $taskId): bool => $taskId > 0,
		)));
		if ($taskIds === [])
		{
			return 0;
		}

		$runQuery = ScheduledTaskRunTable::query()
			->setSelect(['ID'])
			->where(
				'TASK_ID',
				new SqlExpression('?#.?#', ScheduledTaskTable::getTableName(), 'ID'),
			)
		;
		$filter = Query::filter()
			->whereIn('ID', $taskIds)
			->where($this->terminalForCleanupFilter())
			->where('UPDATED_AT', '<=', $updatedBefore)
			->whereNotExists($runQuery)
		;
		ScheduledTaskTable::deleteByFilter($filter);

		return (int)ScheduledTaskTable::getEntity()->getConnection()->getAffectedRowsCount();
	}

	private function terminalForCleanupFilter(): ConditionTree
	{
		return Query::filter()
			->logic('or')
			->where(
				Query::filter()
					->logic('and')
					->where('SCHEDULE_TYPE', ScheduleType::Once->value)
					->whereIn('STATUS', [
						TaskStatus::Completed->value,
						TaskStatus::Failed->value,
						TaskStatus::Cancelled->value,
					]),
			)
			->where(
				Query::filter()
					->logic('and')
					->whereIn('SCHEDULE_TYPE', [
						ScheduleType::Daily->value,
						ScheduleType::Weekly->value,
						ScheduleType::Monthly->value,
					])
					->where('STATUS', TaskStatus::Cancelled->value),
			)
		;
	}
}
