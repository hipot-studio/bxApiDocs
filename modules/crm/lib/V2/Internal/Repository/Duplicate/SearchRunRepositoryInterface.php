<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Main\Type\DateTime;

interface SearchRunRepositoryInterface
{
	public function getById(int $runId): ?array;

	/** @return int[] */
	public function finishedRunIdsByUserAndType(int $userId, int $entityTypeId): array;

	public function touchPreparation(int $runId): void;

	public function takeNextForProcessing(): ?array;

	public function findStalled(int $timeoutSeconds): ?array;

	public function advanceProgress(int $runId, array $progress): void;

	public function finishCounting(int $runId, int $totalItems): void;

	public function updateFields(int $runId, array $fields): void;

	public function saveAccessFailureIfCurrent(
		int $runId,
		RunStatus $currentStatus,
		RunStatus $targetStatus,
		?DateTime $deferredSince,
	): bool;

	public function saveRetryTargetIfCurrent(
		int $runId,
		RunStatus $currentStatus,
		RunStatus $targetStatus,
		int $retryCount,
		string $errorCode,
	): bool;

	public function changeStatus(int $runId, RunStatus $status): void;

	public function startIfActive(int $runId): void;

	public function resumeIfDeferred(int $runId): bool;

	public function deferIfRunning(int $runId): bool;

	public function markStoppingIfActive(int $runId): bool;

	public function startGroupsIfRunning(int $runId, int $totalBuckets): bool;

	public function startAutoMergeIfRunning(int $runId, int $totalItems): bool;

	public function startNextIterationIfRunning(int $runId, int $currentSelectionSize): bool;

	public function finishGroup(int $runId, int $groupId): void;

	public function completeIfRunning(int $runId): bool;

	public function completeAutoMergeIfRunning(int $runId): bool;
}
