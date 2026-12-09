<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Kanban;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\TaskTable;
use Throwable;

class StageDeletionService
{
	public const ERROR_INVALID_STAGE = 'TASKS_KANBAN_STAGE_DELETE_INVALID_STAGE';
	public const ERROR_NOT_FOUND = 'TASKS_KANBAN_STAGE_DELETE_NOT_FOUND';
	public const ERROR_ACCESS_DENIED = 'TASKS_KANBAN_STAGE_DELETE_ACCESS_DENIED';
	public const ERROR_NOT_EMPTY = 'TASKS_KANBAN_STAGE_DELETE_NOT_EMPTY';
	public const ERROR_LOCK_FAILED = 'TASKS_KANBAN_STAGE_DELETE_LOCK_FAILED';
	public const ERROR_DELETE_FAILED = 'TASKS_KANBAN_STAGE_DELETE_FAILED';

	public function __construct(
		private readonly StageMutationLock $stageMutationLock = new StageMutationLock(),
	)
	{
	}

	/**
	 * Deletes an empty stage after repeating identity and access checks under its mutation lock.
	 *
	 * @param callable(array): bool $canDelete
	 */
	public function deleteIfEmpty(
		int $stageId,
		int $entityId,
		string $entityType,
		callable $canDelete,
	): Result
	{
		if ($stageId <= 0 || $entityId <= 0 || !StagesTable::checkWorkMode($entityType))
		{
			return $this->createError('Stage is invalid.', self::ERROR_INVALID_STAGE);
		}

		try
		{
			return $this->stageMutationLock->run(
				[$stageId],
				function () use ($stageId, $entityId, $entityType, $canDelete): Result {
					$stage = $this->readStage($stageId, $entityId, $entityType);
					if ($stage === null)
					{
						return $this->createError('Stage was not found.', self::ERROR_NOT_FOUND);
					}

					if ($canDelete($stage) !== true)
					{
						return $this->createError('Stage management is not allowed.', self::ERROR_ACCESS_DENIED);
					}

					if ($this->hasRelations($stageId, $entityType))
					{
						return $this->createError('Stage has tasks.', self::ERROR_NOT_EMPTY);
					}

					return $this->deleteStage($stageId, $entityId, $entityType);
				},
			);
		}
		catch (StageMutationLockException)
		{
			return $this->createError('Stage delete lock could not be acquired.', self::ERROR_LOCK_FAILED);
		}
		catch (Throwable $throwable)
		{
			LogFacade::logThrowable($throwable, 'TASKS_KANBAN_STAGE_DELETE');

			return $this->createError('Stage could not be deleted.', self::ERROR_DELETE_FAILED);
		}
	}

	protected function readStage(int $stageId, int $entityId, string $entityType): ?array
	{
		$stage = StagesTable::query()
			->setSelect(['ID', 'ENTITY_ID', 'ENTITY_TYPE', 'SYSTEM_TYPE'])
			->where('ID', $stageId)
			->where('ENTITY_ID', $entityId)
			->where('ENTITY_TYPE', $entityType)
			->setLimit(1)
			->fetch()
		;

		return is_array($stage) ? $stage : null;
	}

	protected function hasRelations(int $stageId, string $entityType): bool
	{
		if ($entityType === StagesTable::WORK_MODE_GROUP)
		{
			return (bool)TaskTable::query()
				->setSelect(['ID'])
				->where('STAGE_ID', $stageId)
				->setLimit(1)
				->fetch()
			;
		}

		if (
			$entityType === StagesTable::WORK_MODE_USER
			|| $entityType === StagesTable::WORK_MODE_ACTIVE_SPRINT
		)
		{
			return (bool)TaskStageTable::query()
				->setSelect(['ID'])
				->where('STAGE_ID', $stageId)
				->setLimit(1)
				->fetch()
			;
		}

		return true;
	}

	protected function deleteStage(int $stageId, int $entityId, string $entityType): Result
	{
		$previousWorkMode = StagesTable::getWorkMode();
		try
		{
			StagesTable::setWorkMode($entityType);
			$deleteResult = StagesTable::delete($stageId, $entityId);
		}
		finally
		{
			StagesTable::setWorkMode($previousWorkMode);
		}

		if ($deleteResult instanceof Result)
		{
			return $deleteResult;
		}

		if ($deleteResult !== true)
		{
			return $this->createError('Stage could not be deleted.', self::ERROR_DELETE_FAILED);
		}

		$result = new Result();
		$result->setData(['deleted' => true]);

		return $result;
	}

	private function createError(string $message, string $code): Result
	{
		$result = new Result();
		$result->addError(new Error($message, $code));

		return $result;
	}
}
