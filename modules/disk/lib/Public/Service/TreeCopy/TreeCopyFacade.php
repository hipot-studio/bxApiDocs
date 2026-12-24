<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Service\TreeCopy;

use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobStatus;
use Bitrix\Disk\Public\Dto\TreeCopy\TreeCopyProgress;
use Bitrix\Disk\Internal\Service\TreeCopy\TreeCopyJobService;
use Bitrix\Main\Result;

/**
 * The point the copy activity of a business process copies a big folder tree through, in portions
 * of a background job (@see TreeCopyJobService).
 */
class TreeCopyFacade
{
	private readonly TreeCopyJobService $service;

	public function __construct(?TreeCopyJobService $service = null)
	{
		$this->service = $service ?? new TreeCopyJobService();
	}

	/**
	 * @param Folder|null $target Folder the copy goes to: a copy into the source itself takes no job.
	 */
	public function needsJob(Folder $source, ?Folder $target = null): bool
	{
		return $this->service->needsJob($source, $target);
	}

	/**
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
		return $this->service->start(
			$source,
			$target,
			$actorId,
			$generateUniqueName,
			$rootName,
			$ownerWorkflowId,
			$ownerActivity,
		);
	}

	public function step(int $jobId): TreeCopyProgress
	{
		$result = $this->service->step($jobId);

		return new TreeCopyProgress(
			isFinished: $result->status->isFinal(),
			isDone: $result->status === TreeCopyJobStatus::Done,
			isCancelled: $result->status === TreeCopyJobStatus::Cancelled,
			copiedCount: $result->copiedCount,
			totalCount: $result->totalCount,
			skippedCount: $result->skippedCount,
			copyRootId: $result->copyRootId,
			error: $result->error,
			copyLeftInTarget: $result->copyLeftInTarget,
			isProgressKnown: $result->isProgressKnown,
			copyMovedOut: $result->copyMovedOut,
			isTotalKnown: $result->isTotalKnown,
		);
	}

	public function cancel(int $jobId): void
	{
		$this->service->cancel($jobId);
	}

	/**
	 * The owner waits for the job no more: it has taken the result of the finished job, or has stopped the job.
	 * A finished job nobody acknowledges has its owner woken again by the agent of the jobs.
	 */
	public function acknowledge(int $jobId): void
	{
		$this->service->acknowledge($jobId);
	}
}
