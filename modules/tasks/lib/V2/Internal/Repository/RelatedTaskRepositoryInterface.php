<?php

namespace Bitrix\Tasks\V2\Internal\Repository;

interface RelatedTaskRepositoryInterface
{
	public function getRelatedTaskIds(int $taskId): array;

	/**
	 * Only the ids the task stores itself, without the links entered on the other end.
	 */
	public function getOwnedRelatedTaskIds(int $taskId): array;

	public function containsRelatedTasks(int $taskId): bool;

	/**
	 * @param array|null $currentRelatedTaskIds the links of the task, when the caller already holds them
	 */
	public function save(int $taskId, array $relatedTaskIds, ?array $currentRelatedTaskIds = null): void;

	/**
	 * Drops every link of the task, matched on either side of the stored row.
	 * No production caller is left: the update path writes the difference instead.
	 */
	public function deleteByTaskId(int $taskId): void;

	public function deleteByRelatedTaskIds(int $taskId, array $relatedTaskIds): void;

	/**
	 * Drops the rows of the task itself and leaves the links stored by the other end alone.
	 */
	public function deleteOwnedRelatedTaskIds(int $taskId, array $relatedTaskIds): void;
}
