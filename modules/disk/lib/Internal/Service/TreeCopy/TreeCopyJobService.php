<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\TreeCopy;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Dto\TreeCopy\TreeCopyStepResult;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyCleanupPhase;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyCopyFate;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobPhase;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobStatus;
use Bitrix\Disk\Internal\Repository\TreeCopyJobRepository;
use Bitrix\Disk\Internal\Service\Audit\AuditOperationContext;
use Bitrix\Disk\Internal\Service\Audit\AuditOperationContextStack;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionException;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionResult;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Security\FakeSecurityContext;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Psr\Log\LoggerInterface;

/**
 * Copies a big folder tree in the background, a bounded portion a step, by the rules of Folder::copyTo().
 *
 * A job counts the tree first, then copies it, then walks it once more and copies what the first walk could
 * not meet: an object moved or added behind its cursor. What slips past the catch-up walk is not chased.
 *
 * Every object handled is written to the copy accounting of the job in the transaction of its portion,
 * so a portion taken back by a failure is read again by the next step, and an object met a second time
 * (moved inside the tree to a place not passed yet) is not copied twice. The tree is read the way the
 * one copying is: by the fake security context of the actor, as the activity copying it does.
 *
 * The copy is written to while its root lies right in the target folder: a step checks it ahead of its work
 * and once more in the transaction of a portion, under a lock of the row of the root, so a move of the root
 * waits for the portion. A copy moved out of the target stops the job and is left where it lies.
 *
 * A job that fails or is cancelled cleans its partial copy up before it ends: it stays cleaning, step after
 * step, until the copy is in the trash the way Folder::markDeleted() sends a tree there, so the target is left
 * the way a refused copyTo() leaves it. A copy holding an object the job has not made is left in the target:
 * the trash would take that object along.
 *
 * A portion is tried at most MAX_PORTION_ATTEMPTS times at one cursor: the attempt is counted ahead of
 * its transaction, so a portion that takes the hit down with it fails the job instead of being repeated
 * by every wake-up forever.
 */
final class TreeCopyJobService
{
	/**
	 * Objects handed to the folder at once. The time limit of the step is hard on object boundaries:
	 * it is checked before each next object, and a step stops ahead of the first object out of time with
	 * the cursor at the last object handled. The copy of one object (its format check included) is not
	 * interrupted, so a step goes over the limit by the time of that copy plus the writing of the accounting
	 * and the cursor and the commit; the first object of a step is always handled.
	 */
	public const SUB_BATCH_SIZE = 20;
	public const MAX_PORTION_ATTEMPTS = 3;
	/**
	 * Portions a step goes through at most: the count and the cleanup go on to the next portion while the step
	 * has time, so does the end of a walk; a portion of copies ends the step.
	 */
	public const MAX_PORTIONS_PER_STEP = 20;
	/** Rows of the copy looked over at once for objects the job has not made. */
	public const CHECK_PORTION_SIZE = 500;

	private readonly TreeCopyJobRepository $repository;
	private readonly \Closure $clock;
	private readonly LoggerInterface $logger;

	/**
	 * @param (\Closure(): float)|null $clock Seconds, as microtime(true) gives them.
	 */
	public function __construct(
		private readonly int $portionSize = 200,
		private readonly float $stepTimeLimit = 5.0,
		?\Closure $clock = null,
		?LoggerInterface $logger = null,
	)
	{
		$this->repository = new TreeCopyJobRepository();
		$this->logger = $logger ?? LoggerFactory::create('treeCopy', feature: 'job service');
		$this->clock = $clock ?? static fn(): float => microtime(true);
	}

	/**
	 * Whether the tree is too big to be copied at once: more objects to copy than a portion.
	 * A copy into the source itself is left to Folder::copyTo(), which answers it without copying.
	 */
	public function needsJob(Folder $source, ?Folder $target = null): bool
	{
		if ($target !== null && (int)$target->getId() === (int)$source->getId())
		{
			return false;
		}

		return $this->repository->hasMoreDescendantsToCopy((int)$source->getId(), $this->portionSize);
	}

	/**
	 * Creates the root of the copy in the target and the job copying the tree under it. The quota is asked
	 * about the whole tree first; the root, its name and the job are written together or not at all.
	 *
	 * @param string|null $rootName Name the root of the copy gets instead of the name of the source.
	 * @return Result Data: ['jobId' => int].
	 */
	public function start(
		Folder $source,
		Folder $target,
		int $actorId,
		bool $generateUniqueName,
		?string $rootName,
		string $ownerWorkflowId,
		string $ownerActivity,
	): Result
	{
		if (AuditOperationContextStack::current() === null)
		{
			return AuditOperationContextStack::runWithContext(
				$this->createOperationContext($source),
				fn(): Result => $this->start(
					$source,
					$target,
					$actorId,
					$generateUniqueName,
					$rootName,
					$ownerWorkflowId,
					$ownerActivity,
				),
			);
		}

		$result = new Result();
		if ((int)$target->getId() === (int)$source->getId())
		{
			return $result->addError(new Error((string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_COPY_FAILED')));
		}

		$refusal = $source->findCopyRefusalOfTree($target, new FakeSecurityContext($actorId));
		if ($refusal)
		{
			return $result->addError($refusal);
		}

		$errors = [];
		$transactionResult = (new AuditTransaction(Application::getConnection()))->execute(
			function (AuditTransaction $transaction) use (
				$source,
				$target,
				$actorId,
				$generateUniqueName,
				$rootName,
				$ownerWorkflowId,
				$ownerActivity,
				&$errors,
			): AuditTransactionOutcome {
				$copyRoot = $source->createCopyRootInsideAuditTransaction(
					$target,
					$actorId,
					$generateUniqueName,
					$transaction,
				);
				if (!$copyRoot)
				{
					$errors = [...$target->getErrors(), ...$source->getErrors()];

					return AuditTransactionOutcome::failure();
				}

				// the same unique rename the activity makes of a copied link
				if ($rootName !== null && $rootName !== '' && !$copyRoot->rename($rootName, true))
				{
					$errors = $copyRoot->getErrors();

					return AuditTransactionOutcome::failure();
				}

				$jobId = $this->repository->addJob([
					'SOURCE_ID' => (int)$source->getId(),
					'TARGET_FOLDER_ID' => (int)$target->getId(),
					'COPY_ROOT_ID' => (int)$copyRoot->getId(),
					'ACTOR_ID' => $actorId,
					'GENERATE_UNIQUE_NAME' => $generateUniqueName,
					'STATUS' => TreeCopyJobStatus::Running->value,
					// the tree is counted by the first steps, in the background
					'PHASE' => TreeCopyJobPhase::Count->value,
					'OWNER_WORKFLOW_ID' => $ownerWorkflowId,
					'OWNER_ACTIVITY' => $ownerActivity,
				]);
				$this->repository->addObjects($jobId, [[
					'SOURCE_OBJECT_ID' => (int)$source->getId(),
					'TARGET_OBJECT_ID' => (int)$copyRoot->getId(),
					'IS_FOLDER' => true,
				]]);

				return AuditTransactionOutcome::success($jobId);
			},
		);

		$jobId = $this->unwrap($transactionResult);
		if (!$jobId)
		{
			return $result->addErrors(
				$errors ?: [new Error((string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_COPY_FAILED'))]
			);
		}

		return $result->setData(['jobId' => (int)$jobId]);
	}

	/**
	 * Takes the job on as far as a step goes: counts the tree, copies the next portion of it or cleans the copy
	 * of a stopped job up. The last portion of the catch-up walk publishes the audit event of the copied root
	 * and ends the job.
	 *
	 * A refusal or an error of the copy stops the job and starts the cleanup of its copy. An exception takes
	 * the portion back and reaches the caller with the job left at the same cursor, so the next step repeats
	 * the portion.
	 */
	public function step(int $jobId): TreeCopyStepResult
	{
		$startedAt = ($this->clock)();
		$job = $this->repository->getJob($jobId);
		if ($job)
		{
			$status = TreeCopyJobStatus::from((string)$job['STATUS']);
			if ($status === TreeCopyJobStatus::Running)
			{
				$this->run($job, $startedAt);
			}
			elseif ($status === TreeCopyJobStatus::Cleaning)
			{
				$this->clean($jobId, $startedAt, true);
			}

			$job = $this->repository->getJob($jobId);
		}

		if (!$job)
		{
			return new TreeCopyStepResult(
				status: TreeCopyJobStatus::Failed,
				error: (string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_NOT_FOUND'),
				isProgressKnown: false,
			);
		}

		return $this->buildStepResult($job);
	}

	/**
	 * Stops a running job on the request of its owner. The cleanup of its copy is left to the steps after it.
	 */
	public function cancel(int $jobId): void
	{
		$this->repository->startCleaning($jobId, TreeCopyJobStatus::Cancelled, null);
	}

	/**
	 * Tells the job its owner waits for it no more: the owner has taken its result or has stopped it. The agent
	 * of the jobs wakes the owner of a finished job nobody has acknowledged
	 * (@see \Bitrix\Disk\Infrastructure\Agent\TreeCopyJobAgent).
	 */
	public function acknowledge(int $jobId): void
	{
		$this->repository->acknowledge($jobId);
	}

	/**
	 * Stops a running job nobody waits for anymore, the same way a cancel does.
	 */
	public function abandon(int $jobId): void
	{
		$this->cancel($jobId);
	}

	/**
	 * Portions of a running job while the step has time; the first portion of the step is always taken.
	 */
	private function run(array $job, float $startedAt): void
	{
		$hasWorked = false;
		for ($round = 0; $round < self::MAX_PORTIONS_PER_STEP; $round++)
		{
			if ($hasWorked && $this->isOutOfTime($startedAt))
			{
				return;
			}

			[$source, $copyRoot, $target] = $this->loadObjectsOfJob($job);
			if ($this->isCopyMovedOut($job, $copyRoot, $target))
			{
				$this->stopMovedOut($job);

				return;
			}
			if (!$source || !$copyRoot || !$target)
			{
				$this->fail($job, (string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_OBJECT_GONE'), $startedAt);

				return;
			}
			if ((int)$job['ATTEMPTS'] >= self::MAX_PORTION_ATTEMPTS)
			{
				$this->fail($job, (string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_TOO_MANY_ATTEMPTS'), $startedAt);

				return;
			}

			$this->repository->countAttempt($job);
			// a copy inside the source would be met by the walk: the subtree of the copy is left out of it
			$excludedTreeId = $this->repository->isInTree((int)$copyRoot->getId(), (int)$source->getId())
				? (int)$copyRoot->getId()
				: null
			;
			$phase = TreeCopyJobPhase::from((string)$job['PHASE']);
			if ($phase === TreeCopyJobPhase::Count)
			{
				$this->countPortion($job, $excludedTreeId);
				$goesOn = true;
			}
			else
			{
				$mustMove = !$hasWorked;
				$state = AuditOperationContextStack::runWithContext(
					$this->createOperationContext($source),
					fn(): array => $this->copyPortion(
						$job,
						$source,
						$copyRoot,
						$target,
						$excludedTreeId,
						$startedAt,
						$mustMove,
					),
				);
				if ($state['isMovedOut'])
				{
					$this->stopMovedOut($job);

					return;
				}
				if ($state['error'] !== null)
				{
					$this->fail($job, $state['error'], $startedAt);

					return;
				}

				// the end of the first walk goes on to the catch-up, so does a run of rows of the catch-up handled
				// before; a portion of copies ends the step
				$goesOn = $state['isWalkEnd'] || ($state['isPassedOnly'] && $phase->isCatchUp());
			}
			$hasWorked = true;

			$job = $goesOn ? $this->repository->getJob((int)$job['ID']) : null;
			if (!$job || $job['STATUS'] !== TreeCopyJobStatus::Running->value)
			{
				return;
			}
		}
	}

	/**
	 * Counts one portion of the path of the tree; the end of the count starts the copy from the beginning.
	 */
	private function countPortion(array $job, ?int $excludedTreeId): void
	{
		$count = $this->repository->countPortion(
			(int)$job['SOURCE_ID'],
			(int)$job['CURSOR_DEPTH'],
			(int)$job['CURSOR_OBJECT_ID'],
			$excludedTreeId,
		);
		$fields = ['TOTAL_COUNT' => (int)$job['TOTAL_COUNT'] + $count['count']];
		if ($count['isTreeEnd'])
		{
			$fields['PHASE'] = TreeCopyJobPhase::Copy->value;
			$fields['CURSOR_DEPTH'] = 0;
			$fields['CURSOR_OBJECT_ID'] = 0;
		}
		else
		{
			$fields['CURSOR_DEPTH'] = $count['depth'];
			$fields['CURSOR_OBJECT_ID'] = $count['objectId'];
		}

		$this->repository->advance($job, $fields);
	}

	/**
	 * @param bool $mustMove Whether the portion is the first work of the step: its first object is always handled.
	 * @return array{error: ?string, isMovedOut: bool, isWalkEnd: bool, isPassedOnly: bool, copiedCount: int}
	 */
	private function copyPortion(
		array $job,
		Folder $source,
		Folder $copyRoot,
		Folder $target,
		?int $excludedTreeId,
		float $startedAt,
		bool $mustMove,
	): array
	{
		$jobId = (int)$job['ID'];
		$actorId = (int)$job['ACTOR_ID'];
		$phase = TreeCopyJobPhase::from((string)$job['PHASE']);
		$objectsAsked = 0;
		// the first object of the step is never stopped: every step moves the copy on
		$shouldStop = function () use ($startedAt, $mustMove, &$objectsAsked): bool {
			return ($objectsAsked++ > 0 || !$mustMove) && $this->isOutOfTime($startedAt);
		};
		$errors = [];
		$isMovedOut = false;
		$isGone = false;
		$isWalkEnd = false;
		$isPassedOnly = false;
		$copiedCount = 0;

		$transactionResult = (new AuditTransaction(Application::getConnection()))->execute(
			function (AuditTransaction $transaction) use (
				$job,
				$jobId,
				$actorId,
				$phase,
				$source,
				$copyRoot,
				$target,
				$excludedTreeId,
				$startedAt,
				$shouldStop,
				&$errors,
				&$isMovedOut,
				&$isGone,
				&$isWalkEnd,
				&$isPassedOnly,
				&$copiedCount,
			): AuditTransactionOutcome {
				// a second step taking the same portion waits here and finds the cursor moved on
				if (!$this->repository->lockAsRead($job))
				{
					return AuditTransactionOutcome::failure();
				}

				// ahead of any write: a move of the root waits for the commit, a root moved before is not written to
				$copyRootRow = $this->repository->lockCopyRoot((int)$copyRoot->getId());
				if (!$copyRootRow || $copyRootRow['DELETED_TYPE'] !== ObjectTable::DELETED_TYPE_NONE)
				{
					$isGone = true;

					return AuditTransactionOutcome::failure();
				}
				if (!$this->isInTarget($job, $copyRootRow['PARENT_ID'], $copyRootRow['STORAGE_ID'], $target))
				{
					$isMovedOut = true;

					return AuditTransactionOutcome::failure();
				}

				$cursorDepth = (int)$job['CURSOR_DEPTH'];
				$cursorObjectId = (int)$job['CURSOR_OBJECT_ID'];
				$walk = $this->repository->readPortion(
					(int)$source->getId(),
					$cursorDepth,
					$cursorObjectId,
					$this->portionSize,
					$excludedTreeId,
					// the catch-up reads what the job has not handled alone: a tree copied whole is passed fast
					$phase->isCatchUp() ? $jobId : null,
				);
				$portion = $walk->entries;

				if (!$portion && !$walk->isTreeEnd)
				{
					// a long run of rows left out of the walk: the step passes a bounded part of it and copies nothing
					$isPassedOnly = $this->repository->advance($job, [
						'CURSOR_DEPTH' => (int)$walk->scannedDepth,
						'CURSOR_OBJECT_ID' => (int)$walk->scannedObjectId,
					]);

					return $isPassedOnly ? AuditTransactionOutcome::success(true) : AuditTransactionOutcome::failure();
				}

				if (!$portion && $phase === TreeCopyJobPhase::Copy)
				{
					// the orphans of the first walk are met again by the catch-up, and counted by it alone
					$isWalkEnd = $this->repository->advance($job, [
						'PHASE' => TreeCopyJobPhase::CatchUp->value,
						'CURSOR_DEPTH' => 0,
						'CURSOR_OBJECT_ID' => 0,
						'SKIPPED_COUNT' => 0,
					]);

					return $isWalkEnd ? AuditTransactionOutcome::success(true) : AuditTransactionOutcome::failure();
				}

				$doneFields = ['STATUS' => TreeCopyJobStatus::Done->value];
				// an object moved behind the cursor of the catch-up while it walked is missed by it as well:
				// one statement looks for the objects of the source the job has not handled before the job is done
				if (
					!$portion
					&& $this->repository->hasObjectsNotHandledByJob($jobId, (int)$source->getId(), $excludedTreeId)
				)
				{
					$nextPhase = $phase->nextCatchUp();
					if ($nextPhase !== null)
					{
						$isWalkEnd = $this->repository->advance($job, [
							'PHASE' => $nextPhase->value,
							'CURSOR_DEPTH' => 0,
							'CURSOR_OBJECT_ID' => 0,
							'SKIPPED_COUNT' => 0,
						]);

						return $isWalkEnd ? AuditTransactionOutcome::success(true) : AuditTransactionOutcome::failure();
					}

					// what the catch-up walks have missed is not chased further: it is told of as skipped
					$doneFields['SKIPPED_COUNT'] = $this->repository->countObjectsNotHandledByJob(
						$jobId,
						(int)$source->getId(),
						$excludedTreeId,
					);
				}

				if (!$portion)
				{
					if (!$source->publishCopiedTreeInsideAuditTransaction($copyRoot, $actorId))
					{
						$errors = $source->getErrors();

						return AuditTransactionOutcome::failure();
					}

					$isWalkEnd = $this->repository->advance($job, $doneFields);

					return $isWalkEnd ? AuditTransactionOutcome::success(true) : AuditTransactionOutcome::failure();
				}

				$known = $this->repository->findTargets($jobId, [
					...array_map(static fn(array $entry): int => (int)$entry['object']->getId(), $portion),
					...array_map(static fn(array $entry): int => (int)$entry['object']->getParentId(), $portion),
				]);
				// a folder of the copy moved out of it is not written to: a move deletes the path rows locked here,
				// so it waits for the commit, and the objects of a folder moved before are orphans of the walk
				$inCopy = array_flip(
					$this->repository->lockFoldersInCopy((int)$copyRoot->getId(), array_filter($known)),
				);
				$mapParentToNewParent = array_filter(
					$known,
					static fn(int $target): bool => $target > 0 && isset($inCopy[$target]),
				);
				$closedObjectIds = array_keys(array_filter($known, static fn(int $target): bool => $target === 0));

				$rows = [];
				$orphansSkipped = 0;
				$last = null;
				foreach (array_chunk($portion, self::SUB_BATCH_SIZE) as $index => $batch)
				{
					// spares the folder the parents it would load for a batch it stops at once
					if ($index > 0 && $this->isOutOfTime($startedAt))
					{
						break;
					}

					$items = [];
					$isFolder = [];
					foreach ($batch as $entry)
					{
						/** @var BaseObject $object */
						$object = $entry['object'];
						$isFolder[(int)$object->getId()] = $object instanceof Folder;
						if (!isset($known[(int)$object->getId()]))
						{
							$items[] = $object;
						}
					}
					if (!$items)
					{
						$last = end($batch);

						continue;
					}

					$copied = $source->copyDescendantsPortionInsideAuditTransaction(
						$items,
						$mapParentToNewParent,
						$closedObjectIds,
						$actorId,
						(bool)$job['GENERATE_UNIQUE_NAME'],
						$transaction,
						new FakeSecurityContext($actorId),
						$shouldStop,
					);
					if (!$copied)
					{
						$errors = $source->getErrors();

						return AuditTransactionOutcome::failure();
					}

					$last = $this->findLastPassedEntry($batch, $copied->stoppedBeforeId) ?? $last;

					foreach ($copied->copied as $sourceObjectId => $targetObjectId)
					{
						$rows[] = $this->buildObjectRow($sourceObjectId, $targetObjectId, $isFolder[$sourceObjectId]);
						if ($isFolder[$sourceObjectId])
						{
							$mapParentToNewParent[$sourceObjectId] = $targetObjectId;
						}
					}
					foreach ($copied->leftBehind as $sourceObjectId)
					{
						$rows[] = $this->buildObjectRow($sourceObjectId, 0, $isFolder[$sourceObjectId]);
						$closedObjectIds[] = $sourceObjectId;
					}
					$copiedCount += count($copied->copied);
					$orphansSkipped += $copied->orphansSkipped;
					if ($copied->stoppedBeforeId !== null)
					{
						break;
					}
				}

				if ($last === null)
				{
					// stopped ahead of its first object: a portion taken after other work of the step, out of time
					return AuditTransactionOutcome::success(true);
				}

				// the whole portion passed: the rows left out after its last object are not read again
				$isWholePassed = (int)$last['object']->getId() === (int)end($portion)['object']->getId();
				$this->repository->addObjects($jobId, $rows);
				$isAdvanced = $this->repository->advance($job, [
					'CURSOR_DEPTH' => $isWholePassed ? (int)$walk->scannedDepth : $last['depth'],
					'CURSOR_OBJECT_ID' => $isWholePassed ? (int)$walk->scannedObjectId : (int)$last['object']->getId(),
					'COPIED_COUNT' => (int)$job['COPIED_COUNT'] + $copiedCount,
					// objects added to the tree after the count are copied too: the total is never below the copied
					'TOTAL_COUNT' => max((int)$job['TOTAL_COUNT'], (int)$job['COPIED_COUNT'] + $copiedCount),
					'SKIPPED_COUNT' => (int)$job['SKIPPED_COUNT'] + $orphansSkipped,
				]);

				// another step has taken this portion since the job was read: its copies are not kept twice
				return $isAdvanced ? AuditTransactionOutcome::success(true) : AuditTransactionOutcome::failure();
			},
		);

		$isWritten = (bool)$this->unwrap($transactionResult);
		$error = null;
		if ($isGone)
		{
			$error = (string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_OBJECT_GONE');
		}
		elseif (!$isWritten && $errors)
		{
			$error = $this->joinErrors($errors);
		}

		return [
			'error' => $error,
			'isMovedOut' => $isMovedOut,
			'isWalkEnd' => $isWritten && $isWalkEnd,
			'isPassedOnly' => $isWritten && $isPassedOnly,
			'copiedCount' => $isWritten ? $copiedCount : 0,
		];
	}

	/**
	 * Cleanup portions of a stopped job while the step has time. The copy is looked over for objects the job has
	 * not made first, then its root goes to the trash, then its descendants, parents ahead of children. A copy
	 * found holding an object of somebody else or restored from the trash meanwhile is taken back out of it.
	 *
	 * @param bool $mustMove Whether the cleanup is the first work of the step: its first portion is always taken.
	 */
	private function clean(int $jobId, float $startedAt, bool $mustMove): void
	{
		$hasWorked = !$mustMove;
		for ($round = 0; $round < self::MAX_PORTIONS_PER_STEP; $round++)
		{
			if ($hasWorked && $this->isOutOfTime($startedAt))
			{
				return;
			}

			$job = $this->repository->getJob($jobId);
			if (!$job || $job['STATUS'] !== TreeCopyJobStatus::Cleaning->value)
			{
				return;
			}

			$phase = TreeCopyCleanupPhase::from((string)$job['CLEANUP_PHASE']);
			if ((int)$job['ATTEMPTS'] >= self::MAX_PORTION_ATTEMPTS)
			{
				$this->passPoisonPortion($job, $phase);
				$hasWorked = true;

				continue;
			}

			$this->repository->countAttempt($job);
			match ($phase)
			{
				TreeCopyCleanupPhase::Check => $this->checkPortion($job),
				TreeCopyCleanupPhase::TrashRoot => $this->trashRoot($job),
				TreeCopyCleanupPhase::Trash => $this->trashPortion($job, $startedAt, !$hasWorked),
				TreeCopyCleanupPhase::Restore => $this->restorePortion($job),
			};
			$hasWorked = true;
		}
	}

	/**
	 * A portion that takes the hit down with it is not repeated forever. Nothing is in the trash yet before the
	 * root is: the copy stays in the target. An object the trash of the descendants fails on would be left living
	 * under the root in the trash, out of sight: the copy is taken back out of the trash instead. On the way back
	 * out, the cursor stands right ahead of the object restored, so the object passed is the one failing alone.
	 */
	private function passPoisonPortion(array $job, TreeCopyCleanupPhase $phase): void
	{
		$jobId = (int)$job['ID'];
		if ($phase === TreeCopyCleanupPhase::Check || $phase === TreeCopyCleanupPhase::TrashRoot)
		{
			$this->repository->finishCleaning($jobId, $this->findFateOfCopy($job) ?? TreeCopyCopyFate::LeftInTarget);

			return;
		}

		if ($phase === TreeCopyCleanupPhase::Trash)
		{
			$this->logger->warning('Tree copy job {jobId} takes its copy back out of the trash it fails on', [
				'jobId' => $jobId,
			]);
			$this->startRestore($job);

			return;
		}

		$copyRootId = (int)$job['COPY_ROOT_ID'];
		$copyRoot = $this->repository->loadObjects([$copyRootId])[$copyRootId] ?? null;
		if (!$copyRoot || (int)$copyRoot->getDeletedType() !== ObjectTable::DELETED_TYPE_NONE)
		{
			// the restore of the root itself fails: its descendants are not walked one by one under it
			$this->finishRestoreOfRootInTrash($job);

			return;
		}

		$rows = $this->repository->readTreeRows(
			$copyRootId,
			(int)$job['CURSOR_DEPTH'],
			(int)$job['CURSOR_OBJECT_ID'],
			1,
		);
		if (!$rows)
		{
			$this->endPhaseOfTreeWalk($job, $phase);

			return;
		}

		[$objectId, $depth] = $rows[0];
		$this->logger->warning('Tree copy job {jobId} passes object {objectId} its cleanup fails on', [
			'jobId' => $jobId,
			'objectId' => $objectId,
			'phase' => $phase->value,
		]);
		$this->repository->advance($job, ['CURSOR_DEPTH' => $depth, 'CURSOR_OBJECT_ID' => $objectId]);
	}

	/**
	 * Looks a portion of the copy over for objects the job has not made: one found leaves the copy in the target.
	 */
	private function checkPortion(array $job): void
	{
		$jobId = (int)$job['ID'];
		$fate = $this->findFateOfCopy($job);
		if ($fate !== null)
		{
			$this->repository->finishCleaning($jobId, $fate);

			return;
		}

		$rows = $this->repository->readTreeRows(
			(int)$job['COPY_ROOT_ID'],
			(int)$job['CURSOR_DEPTH'],
			(int)$job['CURSOR_OBJECT_ID'],
			self::CHECK_PORTION_SIZE,
		);
		if ($rows && $this->repository->findObjectsNotCopiedByJob($jobId, array_column($rows, 0)))
		{
			$this->repository->finishCleaning($jobId, TreeCopyCopyFate::LeftInTarget);

			return;
		}

		if (count($rows) < self::CHECK_PORTION_SIZE)
		{
			$this->repository->advance($job, [
				'CLEANUP_PHASE' => TreeCopyCleanupPhase::TrashRoot->value,
				'CURSOR_DEPTH' => 0,
				'CURSOR_OBJECT_ID' => 0,
			]);

			return;
		}

		[$objectId, $depth] = end($rows);
		$this->repository->advance($job, ['CURSOR_DEPTH' => $depth, 'CURSOR_OBJECT_ID' => $objectId]);
	}

	/**
	 * Sends the root of the copy to the trash, in the transaction that locks the row of the job and of the root:
	 * a second step of the same job waits and finds the phase moved on, a root moved out of the target since
	 * is left where it lies.
	 */
	private function trashRoot(array $job): void
	{
		$fate = null;
		$transactionResult = (new AuditTransaction(Application::getConnection()))->execute(
			function (AuditTransaction $transaction) use ($job, &$fate): AuditTransactionOutcome {
				if (!$this->repository->lockAsRead($job))
				{
					return AuditTransactionOutcome::failure();
				}

				$copyRootRow = $this->repository->lockCopyRoot((int)$job['COPY_ROOT_ID']);
				$isRootInTrash = $copyRootRow
					&& $copyRootRow['DELETED_TYPE'] === ObjectTable::DELETED_TYPE_ROOT
					&& $this->isInTarget($job, $copyRootRow['PARENT_ID'], $copyRootRow['STORAGE_ID'], null)
				;
				if (!$isRootInTrash)
				{
					$fate = $this->findFateOfCopyRow($job, $copyRootRow, null);
					$copyRoot = $fate === null ? Folder::loadById((int)$job['COPY_ROOT_ID']) : null;
					if (!$copyRoot)
					{
						$fate ??= TreeCopyCopyFate::Trashed;

						return AuditTransactionOutcome::failure();
					}

					if (!$copyRoot->markDeletedAsCascadeRootInsideAuditTransaction((int)$job['ACTOR_ID'], $transaction))
					{
						// the trash refused the copy: it stays in the target, the error of the job keeps the cause
						$fate = TreeCopyCopyFate::LeftInTarget;

						return AuditTransactionOutcome::failure();
					}
				}
				// a root in the trash as a root of its own goes on to its descendants: they are marked with it

				$isAdvanced = $this->repository->advance($job, [
					'CLEANUP_PHASE' => TreeCopyCleanupPhase::Trash->value,
					'CURSOR_DEPTH' => 0,
					'CURSOR_OBJECT_ID' => 0,
				]);

				return $isAdvanced ? AuditTransactionOutcome::success(true) : AuditTransactionOutcome::failure();
			},
		);

		if (!$this->unwrap($transactionResult) && $fate !== null)
		{
			$this->repository->finishCleaning((int)$job['ID'], $fate);
		}
	}

	/**
	 * Marks a portion of the descendants of the root in the trash deleted, the way the cascade of the trash does,
	 * a batch a transaction. Each batch locks the row of the job and of the root and checks the root is still
	 * in the trash: a restore of the root waits for the batch, and a root restored meanwhile stops the marking.
	 *
	 * The portion is looked over for objects the job has not made before any of it is marked. An object of
	 * somebody else, or a root restored from the trash, takes the copy back out of the trash: the objects
	 * marked so far would be invisible under a living parent, and the object of somebody else would go
	 * to the trash with its parent.
	 */
	private function trashPortion(array $job, float $startedAt, bool $mustMove): void
	{
		$jobId = (int)$job['ID'];
		$copyRootId = (int)$job['COPY_ROOT_ID'];
		$rows = $this->repository->readTreeRows(
			$copyRootId,
			(int)$job['CURSOR_DEPTH'],
			(int)$job['CURSOR_OBJECT_ID'],
			$this->portionSize,
		);
		if (!$rows)
		{
			$copyRoot = $this->repository->loadObjects([$copyRootId])[$copyRootId] ?? null;
			$this->endTrash($job, $copyRoot ? (int)$copyRoot->getDeletedType() : null);

			return;
		}
		if ($this->repository->findObjectsNotCopiedByJob($jobId, array_column($rows, 0)))
		{
			$this->startRestore($job);

			return;
		}

		$objects = $this->repository->loadObjects(array_column($rows, 0));
		$copyRoot = Folder::loadById($copyRootId);
		$rootDeletedType = ObjectTable::DELETED_TYPE_ROOT;
		$isRefused = false;
		$last = null;
		foreach (array_chunk($rows, self::SUB_BATCH_SIZE) as $index => $batch)
		{
			if (($index > 0 || !$mustMove) && $this->isOutOfTime($startedAt))
			{
				break;
			}

			$items = [];
			foreach ($batch as [$objectId])
			{
				// an object in the trash already is left as it is: marked before, or trashed as a root of its own
				if (isset($objects[$objectId]) && !$objects[$objectId]->isDeleted())
				{
					$items[] = $objects[$objectId];
				}
			}

			$batchLast = end($batch);
			$transactionResult = (new AuditTransaction(Application::getConnection()))->execute(
				function (AuditTransaction $transaction) use (
					$job,
					$copyRoot,
					$items,
					$batchLast,
					&$rootDeletedType,
					&$isRefused,
				): AuditTransactionOutcome {
					if (!$this->repository->lockAsRead($job))
					{
						return AuditTransactionOutcome::failure();
					}

					$rootRow = $this->repository->lockCopyRoot((int)$job['COPY_ROOT_ID']);
					$rootDeletedType = $rootRow ? $rootRow['DELETED_TYPE'] : null;
					if (!$copyRoot || $rootDeletedType !== ObjectTable::DELETED_TYPE_ROOT)
					{
						return AuditTransactionOutcome::failure();
					}

					$isMarked = !$items
						|| $copyRoot->markDeletedDescendantsOfCascade($items, (int)$job['ACTOR_ID'], $transaction)
					;
					if (!$isMarked)
					{
						// the trash refuses an object: it would stay living under the root in the trash, out of sight
						$isRefused = true;

						return AuditTransactionOutcome::failure();
					}

					$isAdvanced = $this->repository->advance($job, [
						'CURSOR_DEPTH' => $batchLast[1],
						'CURSOR_OBJECT_ID' => $batchLast[0],
					]);

					return $isAdvanced ? AuditTransactionOutcome::success(true) : AuditTransactionOutcome::failure();
				},
			);
			if ($rootDeletedType !== ObjectTable::DELETED_TYPE_ROOT)
			{
				$this->endTrash($job, $rootDeletedType);

				return;
			}
			if ($isRefused)
			{
				$this->startRestore($job);

				return;
			}
			if (!$this->unwrap($transactionResult))
			{
				return;
			}

			$job['CURSOR_DEPTH'] = $batchLast[1];
			$job['CURSOR_OBJECT_ID'] = $batchLast[0];
			$last = $batchLast;
		}

		if ($last === end($rows) && count($rows) < $this->portionSize)
		{
			$this->endTrash($job, ObjectTable::DELETED_TYPE_ROOT);
		}
	}

	/**
	 * The trash of the descendants ends by where the root is: in the trash, the copy is there whole; restored
	 * from it, the descendants marked are taken back out; taken by the trash of a folder above or gone for good,
	 * the copy went with it.
	 */
	private function endTrash(array $job, ?int $rootDeletedType): void
	{
		if ($rootDeletedType === ObjectTable::DELETED_TYPE_NONE)
		{
			$this->startRestore($job);

			return;
		}

		$this->repository->finishCleaning((int)$job['ID'], TreeCopyCopyFate::Trashed);
	}

	/**
	 * Takes the copy back out of the trash from its root on: it is left in the target as it was.
	 */
	private function startRestore(array $job): void
	{
		$this->repository->advance($job, [
			'CLEANUP_PHASE' => TreeCopyCleanupPhase::Restore->value,
			'CURSOR_DEPTH' => 0,
			'CURSOR_OBJECT_ID' => 0,
		]);
	}

	/**
	 * Takes a portion of the copy back out of the trash: the root first, then each descendant the cascade
	 * marked under a parent that lives, parents ahead of children. What somebody trashed on its own inside
	 * the copy stays in the trash. The copy ends in the target.
	 */
	private function restorePortion(array $job): void
	{
		$copyRootId = (int)$job['COPY_ROOT_ID'];
		$actorId = (int)$job['ACTOR_ID'];
		$copyRoot = $this->repository->loadObjects([$copyRootId])[$copyRootId] ?? null;
		if (!$copyRoot || (int)$copyRoot->getDeletedType() === ObjectTable::DELETED_TYPE_CHILD)
		{
			// gone for good, or taken by the trash of a folder above it along with all it holds
			$this->repository->finishCleaning((int)$job['ID'], TreeCopyCopyFate::Trashed);

			return;
		}

		$context = AuditOperationContext::create(
			actionKind: AuditOperationContext::ACTION_CASCADE_OPERATION,
			cascadeRootTargetId: (string)$copyRootId,
		);
		AuditOperationContextStack::runWithContext($context, function () use ($job, $copyRoot, $actorId): void {
			if (
				(int)$copyRoot->getDeletedType() === ObjectTable::DELETED_TYPE_ROOT
				&& !$copyRoot->restoreInternal($actorId)
			)
			{
				$this->finishRestoreOfRootInTrash($job);

				return;
			}

			$rows = $this->repository->readTreeRows(
				(int)$copyRoot->getId(),
				(int)$job['CURSOR_DEPTH'],
				(int)$job['CURSOR_OBJECT_ID'],
				$this->portionSize,
			);
			$objects = $this->repository->loadObjects(array_column($rows, 0));
			$deletedTypes = array_map(static fn(BaseObject $object): int => (int)$object->getDeletedType(), $objects);
			$parentIds = array_diff(
				array_map(static fn(BaseObject $object): int => (int)$object->getParentId(), $objects),
				array_keys($objects),
			);
			foreach ($this->repository->loadObjects($parentIds) as $parentId => $parent)
			{
				$deletedTypes[$parentId] = (int)$parent->getDeletedType();
			}

			// the cursor stands right ahead of each object restored and moves past it once it is back:
			// an object whose restore takes the hit down is the one passed after the attempts, and nothing else
			$previous = [(int)$job['CURSOR_OBJECT_ID'], (int)$job['CURSOR_DEPTH']];
			foreach ($rows as $row)
			{
				[$objectId] = $row;
				$object = $objects[$objectId] ?? null;
				$parentDeletedType = $object ? ($deletedTypes[(int)$object->getParentId()] ?? null) : null;
				if (
					$object
					&& $deletedTypes[$objectId] === ObjectTable::DELETED_TYPE_CHILD
					&& $parentDeletedType === ObjectTable::DELETED_TYPE_NONE
				)
				{
					if (!$this->moveCursor($job, $previous))
					{
						return;
					}
					if ($object->restoreInternal($actorId))
					{
						$deletedTypes[$objectId] = ObjectTable::DELETED_TYPE_NONE;
					}
					else
					{
						$this->logger->warning('Tree copy job {jobId} cannot take object {objectId} out of the trash', [
							'jobId' => (int)$job['ID'],
							'objectId' => $objectId,
						]);
					}
					if (!$this->moveCursor($job, $row))
					{
						return;
					}
				}
				$previous = $row;
			}

			if (count($rows) < $this->portionSize)
			{
				$this->repository->finishCleaning((int)$job['ID'], TreeCopyCopyFate::LeftInTarget);

				return;
			}

			$this->moveCursor($job, $previous);
		});
	}

	/**
	 * The root of the copy does not come out of the trash: the copy stays under it there, and the cleanup ends
	 * by where the root is. It is not always one entry with the root: after a failed trash the descendants
	 * the trash had not reached are not marked with the root and stay as they are under it.
	 */
	private function finishRestoreOfRootInTrash(array $job): void
	{
		$this->logger->warning('Tree copy job {jobId} cannot take the root of its copy out of the trash', [
			'jobId' => (int)$job['ID'],
		]);
		$this->repository->finishCleaning(
			(int)$job['ID'],
			$this->findFateOfCopy($job) ?? TreeCopyCopyFate::LeftInTarget,
		);
	}

	/**
	 * Moves the cursor of the job read to the row given, unless it stands there already; the job read follows.
	 *
	 * @param array{int, int} $row [OBJECT_ID, DEPTH_LEVEL].
	 * @return bool False when another step has moved the job on.
	 */
	private function moveCursor(array &$job, array $row): bool
	{
		[$objectId, $depth] = $row;
		if ((int)$job['CURSOR_OBJECT_ID'] === $objectId && (int)$job['CURSOR_DEPTH'] === $depth)
		{
			return true;
		}

		if (!$this->repository->advance($job, ['CURSOR_DEPTH' => $depth, 'CURSOR_OBJECT_ID' => $objectId]))
		{
			return false;
		}
		$job['CURSOR_DEPTH'] = $depth;
		$job['CURSOR_OBJECT_ID'] = $objectId;

		return true;
	}

	/**
	 * The end of a walk of the copy by the cleanup.
	 */
	private function endPhaseOfTreeWalk(array $job, TreeCopyCleanupPhase $phase): void
	{
		if ($phase === TreeCopyCleanupPhase::Restore)
		{
			$this->repository->finishCleaning((int)$job['ID'], TreeCopyCopyFate::LeftInTarget);

			return;
		}

		$copyRootId = (int)$job['COPY_ROOT_ID'];
		$copyRoot = $this->repository->loadObjects([$copyRootId])[$copyRootId] ?? null;
		$this->endTrash($job, $copyRoot ? (int)$copyRoot->getDeletedType() : null);
	}

	/**
	 * @return TreeCopyCopyFate|null Where the copy is, null when it is right in the target and not in the trash.
	 */
	private function findFateOfCopy(array $job): ?TreeCopyCopyFate
	{
		$copyRoot = Folder::loadById((int)$job['COPY_ROOT_ID']);
		$row = $copyRoot
			? [
				'PARENT_ID' => (int)$copyRoot->getParentId(),
				'STORAGE_ID' => (int)$copyRoot->getStorageId(),
				'DELETED_TYPE' => (int)$copyRoot->getDeletedType(),
			]
			: null
		;

		return $this->findFateOfCopyRow($job, $row, Folder::loadById((int)$job['TARGET_FOLDER_ID']));
	}

	/**
	 * @param array{PARENT_ID: int, STORAGE_ID: int, DELETED_TYPE: int}|null $copyRootRow
	 */
	private function findFateOfCopyRow(array $job, ?array $copyRootRow, ?Folder $target): ?TreeCopyCopyFate
	{
		if (!$copyRootRow || $copyRootRow['DELETED_TYPE'] !== ObjectTable::DELETED_TYPE_NONE)
		{
			return TreeCopyCopyFate::Trashed;
		}

		$target ??= Folder::loadById((int)$job['TARGET_FOLDER_ID']);
		if (!$this->isInTarget($job, $copyRootRow['PARENT_ID'], $copyRootRow['STORAGE_ID'], $target))
		{
			return TreeCopyCopyFate::MovedOut;
		}

		return null;
	}

	/**
	 * Whether the root of the copy lies right in the target folder of the job.
	 */
	private function isInTarget(array $job, int $parentId, int $storageId, ?Folder $target): bool
	{
		return $parentId === (int)$job['TARGET_FOLDER_ID']
			&& ($target === null || $storageId === (int)$target->getStorageId())
		;
	}

	private function isCopyMovedOut(array $job, ?Folder $copyRoot, ?Folder $target): bool
	{
		return $copyRoot !== null
			&& !$copyRoot->isDeleted()
			&& !$this->isInTarget($job, (int)$copyRoot->getParentId(), (int)$copyRoot->getStorageId(), $target)
		;
	}

	private function isOutOfTime(float $startedAt): bool
	{
		return ($this->clock)() - $startedAt >= $this->stepTimeLimit;
	}

	/**
	 * The entry the cursor moves to: the last of the batch, or the one ahead of the object the folder
	 * stopped at; null when the folder stopped at the first entry of the batch.
	 *
	 * @param array<array{object: BaseObject, depth: int}> $batch
	 */
	private function findLastPassedEntry(array $batch, ?int $stoppedBeforeId): ?array
	{
		if ($stoppedBeforeId === null)
		{
			return end($batch) ?: null;
		}

		$last = null;
		foreach ($batch as $entry)
		{
			if ((int)$entry['object']->getId() === $stoppedBeforeId)
			{
				return $last;
			}
			$last = $entry;
		}

		return $last;
	}

	private function buildObjectRow(int $sourceObjectId, int $targetObjectId, bool $isFolder): array
	{
		return [
			'SOURCE_OBJECT_ID' => $sourceObjectId,
			'TARGET_OBJECT_ID' => $targetObjectId,
			'IS_FOLDER' => $isFolder,
		];
	}

	/**
	 * @return array{?Folder, ?Folder, ?Folder} The source, the copy root and the target, each null when it is gone.
	 */
	private function loadObjectsOfJob(array $job): array
	{
		$ids = [(int)$job['SOURCE_ID'], (int)$job['COPY_ROOT_ID'], (int)$job['TARGET_FOLDER_ID']];
		$folders = [];
		foreach (Folder::getModelList(['filter' => ['@ID' => array_unique($ids)]]) as $folder)
		{
			$folders[(int)$folder->getId()] = $folder;
		}

		return array_map(
			static fn(int $id): ?Folder => isset($folders[$id])
				&& $folders[$id] instanceof Folder
				&& !$folders[$id]->isDeleted()
					? $folders[$id]
					: null
			,
			$ids,
		);
	}

	/**
	 * Stops the job and cleans its copy up as far as the step has time left.
	 */
	private function fail(array $job, string $error, float $startedAt): void
	{
		$isStopped = $this->repository->startCleaning((int)$job['ID'], TreeCopyJobStatus::Failed, $error);
		if ($isStopped && !$this->isOutOfTime($startedAt))
		{
			$this->clean((int)$job['ID'], $startedAt, false);
		}
	}

	/**
	 * The copy moved out of the target is not cleaned up: it is not where the job made it.
	 */
	private function stopMovedOut(array $job): void
	{
		$this->repository->stop(
			(int)$job['ID'],
			TreeCopyJobStatus::Failed,
			(string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_COPY_MOVED_OUT'),
			TreeCopyCopyFate::MovedOut,
		);
	}

	private function buildStepResult(array $job): TreeCopyStepResult
	{
		$copyRootId = (int)$job['COPY_ROOT_ID'];
		$status = TreeCopyJobStatus::from((string)$job['STATUS']);
		$isStopped = $status === TreeCopyJobStatus::Failed || $status === TreeCopyJobStatus::Cancelled;
		$fate = TreeCopyCopyFate::tryFrom((string)$job['COPY_FATE']);
		$error = $job['ERROR'] !== null && $job['ERROR'] !== '' ? (string)$job['ERROR'] : null;
		if ($status === TreeCopyJobStatus::Done && !Folder::loadById($copyRootId))
		{
			// the copy is gone for good after the job was done: there is no result to give
			$copyRootId = 0;
			$error = (string)Loc::getMessage('DISK_TREE_COPY_JOB_ERROR_OBJECT_GONE');
		}
		elseif ($isStopped && $copyRootId > 0 && !Folder::loadById($copyRootId))
		{
			// a copy that is gone for good is neither in the trash nor anywhere else
			$copyRootId = 0;
		}

		return new TreeCopyStepResult(
			status: $status,
			copiedCount: (int)$job['COPIED_COUNT'],
			totalCount: (int)$job['TOTAL_COUNT'],
			skippedCount: (int)$job['SKIPPED_COUNT'],
			copyRootId: $copyRootId > 0 ? $copyRootId : null,
			error: $error,
			copyLeftInTarget: $isStopped && $copyRootId > 0 && $fate === TreeCopyCopyFate::LeftInTarget,
			copyMovedOut: $isStopped && $copyRootId > 0 && $fate === TreeCopyCopyFate::MovedOut,
			isTotalKnown: $job['PHASE'] !== TreeCopyJobPhase::Count->value,
		);
	}

	private function createOperationContext(Folder $source): AuditOperationContext
	{
		return AuditOperationContext::create(
			actionKind: AuditOperationContext::ACTION_EXPLICIT_COPY,
			selectedTargetIds: [(string)$source->getId()],
		);
	}

	/**
	 * @param \Bitrix\Main\Error[] $errors
	 */
	private function joinErrors(array $errors): string
	{
		return implode(' ', array_map(static fn(\Bitrix\Main\Error $error): string => $error->getMessage(), $errors));
	}

	/**
	 * The value of the callback, the way Folder::copyTo() takes it: a single exception of the callback
	 * is thrown again once the transaction is taken back.
	 */
	private function unwrap(AuditTransactionResult $result): mixed
	{
		$callbackException = $result->getCallbackException();
		if (
			$callbackException !== null
			&& $result->isRollbackConfirmed()
			&& count($result->getCallbackExceptions()) === 1
			&& $result->getCompensationExceptions() === []
		)
		{
			throw $callbackException;
		}

		if (
			$result->isSuccess()
			|| (
				$result->isRollbackConfirmed()
				&& $result->getCallbackExceptions() === []
				&& $result->getCompensationExceptions() === []
			)
		)
		{
			return $result->getOutcome()->getValue();
		}

		throw new AuditTransactionException($result);
	}
}
