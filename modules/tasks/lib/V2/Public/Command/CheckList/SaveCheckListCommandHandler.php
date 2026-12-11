<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\CheckList;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Validation\ValidationException;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListConflictException;
use Bitrix\Tasks\V2\Internal\Repository\CheckListRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListService;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopyException;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopyPreparation;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopySource;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopyStepService;
use Bitrix\Tasks\V2\Internal\Service\CheckList\SaveCheckListResult;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Throwable;

class SaveCheckListCommandHandler
{
	public function __construct(
		private readonly CheckListService $checkListService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly CopyStepService $copyStepService,
		private readonly CheckListRepositoryInterface $checkListRepository,
	)
	{
	}

	public function __invoke(SaveCheckListCommand $command): SaveCheckListResult
	{
		$taskId = (int)$command->task->getId();

		return $this->save($command, $taskId);
	}

	/**
	 * @throws CheckListConflictException
	 * @throws AccessDeniedException
	 * @throws ValidationException
	 * @throws CopyException
	 */
	private function save(SaveCheckListCommand $command, int $taskId): SaveCheckListResult
	{
		$checklists = (array)$command->task->checklist;
		$preparation = null;

		if ($command->copySource !== null)
		{
			$preparation = $this->prepareCopy($command, $command->copySource, $taskId);
			$checklists = $preparation->items;
		}

		try
		{
			return $this->write($command, $taskId, $checklists);
		}
		catch (CheckListConflictException|AccessDeniedException|ValidationException $exception)
		{
			$this->discardClones($preparation, $command->updatedBy);

			throw $exception;
		}
		catch (Throwable $exception)
		{
			$this->discardClones($preparation, $command->updatedBy);

			throw $preparation === null ? $exception : CopyException::copyFailed($exception);
		}
	}

	/**
	 * @throws CopyException
	 */
	private function prepareCopy(SaveCheckListCommand $command, CopySource $source, int $taskId): CopyPreparation
	{
		return $this->copyStepService->prepare(
			items: (array)$command->task->checklist,
			source: $source,
			targetType: Entity\CheckList\Type::Task,
			existingTree: $this->checkListRepository->getByEntity($taskId, Entity\CheckList\Type::Task),
			userId: $command->updatedBy,
		);
	}

	private function discardClones(?CopyPreparation $preparation, int $userId): void
	{
		if ($preparation === null)
		{
			return;
		}

		$this->copyStepService->discardClones($preparation->clones, $userId);
	}

	private function write(SaveCheckListCommand $command, int $taskId, array $checklists): SaveCheckListResult
	{
		if ($command->useConsistency)
		{
			return $this->consistencyResolver->resolve('task.checklist.save')->wrap(
				fn (): SaveCheckListResult => $this->checkListService->save(
					checklists: $checklists,
					taskId: $taskId,
					userId: $command->updatedBy,
					skipNotification: $command->skipNotification,
					baseRevision: $command->baseRevision,
					fromAi: $command->fromAi,
					strictV2: $command->strictV2,
				)
			);
		}

		return $this->checkListService->save(
			checklists: $checklists,
			taskId: $taskId,
			userId: $command->updatedBy,
			skipNotification: $command->skipNotification,
			baseRevision: $command->baseRevision,
			fromAi: $command->fromAi,
			strictV2: $command->strictV2,
		);
	}
}
