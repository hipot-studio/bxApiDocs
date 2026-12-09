<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Stage;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Tasks\Control\Group\SetStage;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Control\Group\Selection\StageSelectionPage;
use Bitrix\Tasks\Control\Group\Selection\StageSelectionResolverRegistry;
use Bitrix\Tasks\Control\Group\Selection\TaskSelection;
use Bitrix\Tasks\Control\Group\Selection\TaskSelectionValidator;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Kanban\StageDeletionService;
use Bitrix\Tasks\Kanban\StageMutationLock;
use Bitrix\Tasks\Kanban\StageMutationLockException;
use Bitrix\Tasks\Kanban\StagesTable;
use Throwable;

class MoveAndDeleteStage
{
	public const STATUS_DELETED = 'deleted';
	public const STATUS_NOT_EMPTY = 'notEmpty';
	public const STATUS_CHANGED = 'changed';
	public const STATUS_SOURCE_UNAVAILABLE = 'sourceUnavailable';
	public const STATUS_TARGET_UNAVAILABLE = 'targetUnavailable';

	public const ERROR_INVALID_STAGE = 'TASKS_KANBAN_MOVE_AND_DELETE_INVALID_STAGE';
	public const ERROR_ACCESS_DENIED = 'TASKS_KANBAN_MOVE_AND_DELETE_ACCESS_DENIED';
	public const ERROR_SOURCE_UNAVAILABLE = 'TASKS_KANBAN_MOVE_AND_DELETE_SOURCE_UNAVAILABLE';
	public const ERROR_TARGET_UNAVAILABLE = 'TASKS_KANBAN_MOVE_AND_DELETE_TARGET_UNAVAILABLE';
	public const ERROR_SELECTION_UNAVAILABLE = 'TASKS_KANBAN_MOVE_AND_DELETE_SELECTION_UNAVAILABLE';
	public const ERROR_LOCK_FAILED = 'TASKS_KANBAN_MOVE_AND_DELETE_LOCK_FAILED';
	public const ERROR_DELETE_FAILED = 'TASKS_KANBAN_MOVE_AND_DELETE_DELETE_FAILED';
	public const ERROR_MOVE_FAILED = 'TASKS_KANBAN_MOVE_AND_DELETE_MOVE_FAILED';

	private const API_STATUS_COMPLETED = 'COMPLETED';
	private const API_STATUS_PROGRESS = 'PROGRESS';
	private const API_STATUS_ERROR = 'ERROR';

	public function __construct(
		private readonly TaskSelectionValidator $selectionValidator = new TaskSelectionValidator(),
		private readonly StageSelectionResolverRegistry $resolverRegistry = new StageSelectionResolverRegistry(),
		private readonly SetStage $setStage = new SetStage(),
		private readonly StageManagementAccessChecker $accessChecker = new StageManagementAccessChecker(),
		private readonly StageMutationLock $stageMutationLock = new StageMutationLock(),
		private readonly StageDeletionService $stageDeletionService = new StageDeletionService(),
	)
	{
	}

	public function run(
		int $userId,
		int $sourceStageId,
		int $targetStageId,
		StageBoardContext $context,
		int $totalItems = 0,
		int $processedItems = 0,
		int $lastTaskId = 0,
		int $hiddenTaskCount = 0,
	): Result
	{
		$result = new Result();
		$data = $this->createResponseData($totalItems, $processedItems, $lastTaskId, $hiddenTaskCount);
		if (!$this->accessChecker->canManage($userId, $context))
		{
			return $this->fail(
				$result,
				$data,
				self::STATUS_SOURCE_UNAVAILABLE,
				new Error('Stage management is not allowed.', self::ERROR_ACCESS_DENIED),
			);
		}

		if (
			$userId <= 0
			|| $sourceStageId <= 0
			|| $targetStageId <= 0
			|| $sourceStageId === $targetStageId
			|| !$context->isValidForStageSelection()
		)
		{
			return $this->fail(
				$result,
				$data,
				self::STATUS_CHANGED,
				new Error('Source and target stages must be different.', self::ERROR_INVALID_STAGE),
			);
		}

		$targetSelection = TaskSelection::createStage(
			$context,
			$targetStageId,
			TaskSelection::PURPOSE_DELETE_STAGE,
		);
		$validationResult = $this->selectionValidator->validate($userId, $targetSelection);
		if (!$validationResult->isSuccess())
		{
			return $this->failWithErrors(
				$result,
				$data,
				self::STATUS_TARGET_UNAVAILABLE,
				$validationResult->getErrors(),
			);
		}

		$targetStage = $this->readStage($targetStageId, $context);
		if ($targetStage === null)
		{
			return $this->fail(
				$result,
				$data,
				self::STATUS_TARGET_UNAVAILABLE,
				new Error('Target stage is unavailable.', self::ERROR_TARGET_UNAVAILABLE),
			);
		}

		$sourceStage = $this->readStage($sourceStageId, $context);
		if ($sourceStage === null)
		{
			$data['stageStatus'] = self::STATUS_DELETED;
			$data['stageDeleted'] = true;
			$result->setData($data);

			return $result;
		}

		$selection = TaskSelection::createStage(
			$context,
			$sourceStageId,
			TaskSelection::PURPOSE_DELETE_STAGE,
		);
		$validationResult = $this->selectionValidator->validate($userId, $selection);
		if (!$validationResult->isSuccess())
		{
			return $this->failWithErrors(
				$result,
				$data,
				self::STATUS_SOURCE_UNAVAILABLE,
				$validationResult->getErrors(),
			);
		}

		$resolver = $this->resolverRegistry->get($context->boardMode);
		if ($resolver === null)
		{
			return $this->fail(
				$result,
				$data,
				self::STATUS_SOURCE_UNAVAILABLE,
				new Error('Stage task selection is unavailable.', self::ERROR_SELECTION_UNAVAILABLE),
			);
		}

		$retainedOffset = $lastTaskId;
		$mustKeepSource = $retainedOffset > 0 || $hiddenTaskCount > 0;
		$remainingTaskIds = [];
		$page = $resolver->resolvePage(
			$userId,
			$selection,
			$retainedOffset,
			SetStage::SELECTION_LIMIT,
		);
		if (!$this->isValidPage($page, $retainedOffset))
		{
			return $this->fail(
				$result,
				$data,
				self::STATUS_CHANGED,
				new Error('Stage task selection changed.', self::ERROR_SELECTION_UNAVAILABLE),
			);
		}

		$minimumTotal
			= $processedItems
			+ $hiddenTaskCount
			+ count($page->taskIds)
			+ $page->hiddenTaskCount;
		if ($page->nextTaskId !== null)
		{
			$minimumTotal++;
		}
		$data['TOTAL_ITEMS'] = max($totalItems, $minimumTotal);
		$data['hiddenTaskCount'] = $hiddenTaskCount + $page->hiddenTaskCount;
		if ($page->hiddenTaskCount > 0)
		{
			$mustKeepSource = true;
		}

		$batch = $page->taskIds === []
			? []
			: $this->setStage->runBatch(
				$userId,
				$page->taskIds,
				$targetStageId,
				$context,
			);
		$data['PROCESSED_ITEMS'] = $processedItems + count($page->taskIds);
		$batchByTaskId = $this->indexBatchByTaskId($batch);
		foreach ($page->taskIds as $taskId)
		{
			$moveResult = $batchByTaskId[$taskId] ?? null;
			if ($moveResult === null || !$moveResult->isSuccess())
			{
				$mustKeepSource = true;
				$messages = $moveResult?->getErrorMessages() ?: ['A task could not be moved.'];
				$this->logMoveErrors($taskId, $messages);
				$remainingTaskIds[] = $taskId;
			}
		}

		$retainedOffset += $page->hiddenTaskCount + count($remainingTaskIds);
		$data['LAST_PROCESSED_ID'] = $retainedOffset;
		if ($page->nextTaskId !== null)
		{
			$data['STATUS'] = self::API_STATUS_PROGRESS;
		}

		$data['remainingTaskIds'] = $remainingTaskIds;
		if ($remainingTaskIds !== [])
		{
			$data['ERROR_CODE'] = self::ERROR_MOVE_FAILED;
		}
		if ($page->nextTaskId !== null || $mustKeepSource)
		{
			$data['stageStatus'] = self::STATUS_NOT_EMPTY;
			$result->setData($data);

			return $result;
		}

		try
		{
			return $this->runWithStageLock(
				$sourceStageId,
				function () use (
					$userId,
					$sourceStageId,
					$targetStageId,
					$context,
					$sourceStage,
					$targetStage,
					$resolver,
					$selection,
					$result,
					$data,
				): Result {
					$lockedSourceStage = $this->readStage($sourceStageId, $context);
					if ($lockedSourceStage === null)
					{
						$data['stageStatus'] = self::STATUS_DELETED;
						$data['stageDeleted'] = true;
						$result->setData($data);

						return $result;
					}

					$lockedTargetStage = $this->readStage($targetStageId, $context);
					if ($lockedTargetStage === null)
					{
						$data['stageStatus'] = self::STATUS_TARGET_UNAVAILABLE;
						$result->setData($data);

						return $result;
					}

					if ($lockedSourceStage !== $sourceStage || $lockedTargetStage !== $targetStage)
					{
						$data['stageStatus'] = self::STATUS_CHANGED;
						$result->setData($data);

						return $result;
					}

					$page = $resolver->resolvePage(
						$userId,
						$selection,
						0,
						SetStage::SELECTION_LIMIT,
					);
					$isValidPage = $this->isValidPage($page);
					if (
						!$isValidPage
						|| $page->taskIds !== []
						|| $page->hiddenTaskCount > 0
						|| $page->nextTaskId !== null
					)
					{
						if ($isValidPage)
						{
							$data['remainingTaskIds'] = $page->taskIds;
						}
						$data['stageStatus'] = self::STATUS_NOT_EMPTY;
						$result->setData($data);

						return $result;
					}

					if (!$this->accessChecker->canManage($userId, $context))
					{
						return $this->fail(
							$result,
							$data,
							self::STATUS_SOURCE_UNAVAILABLE,
							new Error('Stage management is not allowed.', self::ERROR_ACCESS_DENIED),
						);
					}

					$deleteResult = $this->deleteStage($userId, $sourceStageId, $context);
					if (!$deleteResult->isSuccess())
					{
						return $this->failWithErrors(
							$result,
							$data,
							self::STATUS_CHANGED,
							$deleteResult->getErrors(),
						);
					}

					$data['stageStatus'] = self::STATUS_DELETED;
					$data['stageDeleted'] = true;
					$result->setData($data);

					return $result;
				},
			);
		}
		catch (StageMutationLockException)
		{
			return $this->fail(
				$result,
				$data,
				self::STATUS_CHANGED,
				new Error('Stage delete lock could not be acquired.', self::ERROR_LOCK_FAILED),
			);
		}
		catch (Throwable $throwable)
		{
			$this->logThrowable($throwable);

			return $this->fail(
				$result,
				$data,
				self::STATUS_CHANGED,
				new Error('Stage could not be deleted.', self::ERROR_DELETE_FAILED),
			);
		}
	}

	protected function readStage(int $stageId, StageBoardContext $context): ?array
	{
		$stage = StagesTable::query()
			->setSelect(['*'])
			->where('ID', $stageId)
			->where('ENTITY_ID', $context->stagesEntityId)
			->where('ENTITY_TYPE', $context->getStagesWorkMode())
			->setLimit(1)
			->fetch()
		;

		return is_array($stage) ? $stage : null;
	}

	protected function runWithStageLock(int $stageId, callable $operation): mixed
	{
		return $this->stageMutationLock->run([$stageId], $operation);
	}

	protected function deleteStage(int $userId, int $stageId, StageBoardContext $context): Result
	{
		return $this->stageDeletionService->deleteIfEmpty(
			$stageId,
			$context->stagesEntityId,
			$context->getStagesWorkMode(),
			fn (): bool => $this->accessChecker->canManage($userId, $context),
		);
	}

	protected function logThrowable(Throwable $throwable): void
	{
		LogFacade::logThrowable($throwable, 'TASKS_KANBAN_MOVE_AND_DELETE_STAGE');
	}

	protected function logMoveErrors(int $taskId, array $messages): void
	{
		LogFacade::log(
			['taskId' => $taskId, 'errors' => array_values($messages)],
			'TASKS_KANBAN_MOVE_AND_DELETE_STAGE',
		);
	}

	private function createResponseData(
		int $totalItems,
		int $processedItems,
		int $lastTaskId,
		int $hiddenTaskCount,
	): array
	{
		return [
			'TOTAL_ITEMS' => $totalItems,
			'PROCESSED_ITEMS' => $processedItems,
			'ERRORS' => '',
			'ERROR_CODE' => '',
			'WARNING_TEXT' => '',
			'STATUS' => self::API_STATUS_COMPLETED,
			'LAST_PROCESSED_ID' => $lastTaskId,
			'stageStatus' => self::STATUS_CHANGED,
			'stageDeleted' => false,
			'remainingTaskIds' => [],
			'hiddenTaskCount' => $hiddenTaskCount,
		];
	}

	private function isValidPage(StageSelectionPage $page, int $lastTaskId = 0): bool
	{
		$pageSize = count($page->taskIds) + $page->hiddenTaskCount;
		if (
			$page->hiddenTaskCount < 0
			|| $pageSize > SetStage::SELECTION_LIMIT
			|| (
				$page->nextTaskId !== null
				&& ($pageSize === 0 || $page->nextTaskId !== $lastTaskId + $pageSize)
			)
		)
		{
			return false;
		}

		$taskIds = array_values(array_unique(array_map('intval', $page->taskIds)));
		if ($taskIds !== $page->taskIds)
		{
			return false;
		}

		$previousTaskId = $lastTaskId;
		foreach ($taskIds as $taskId)
		{
			if ($taskId <= $previousTaskId)
			{
				return false;
			}

			$previousTaskId = $taskId;
		}

		return true;
	}

	private function indexBatchByTaskId(array $batch): array
	{
		$batchByTaskId = [];
		foreach ($batch as $entry)
		{
			$taskId = (int)($entry['taskId'] ?? 0);
			$moveResult = $entry[0] ?? null;
			if ($taskId > 0 && $moveResult instanceof Result)
			{
				$batchByTaskId[$taskId] = $moveResult;
			}
		}

		return $batchByTaskId;
	}

	private function fail(Result $result, array $data, string $status, Error $error): Result
	{
		$result->addError($error);
		$data['ERRORS'] = $error->getMessage();
		$data['ERROR_CODE'] = (string)$error->getCode();
		$data['STATUS'] = self::API_STATUS_ERROR;
		$data['stageStatus'] = $status;
		$result->setData($data);

		return $result;
	}

	private function failWithErrors(Result $result, array $data, string $status, array $errors): Result
	{
		if ($errors === [])
		{
			$errors = [new Error('Stage operation failed.', self::ERROR_DELETE_FAILED)];
		}
		LogFacade::log(
			array_map(
				static fn (Error $error): array => [
					'code' => (string)$error->getCode(),
					'message' => $error->getMessage(),
				],
				$errors,
			),
			'TASKS_KANBAN_MOVE_AND_DELETE_STAGE',
		);
		$errorCode = (string)($errors[0]->getCode() ?: self::ERROR_DELETE_FAILED);

		return $this->fail(
			$result,
			$data,
			$status,
			new Error('Stage operation failed.', $errorCode),
		);
	}
}
