<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\TaskLinkException;

interface CheckListTaskLinkRepositoryInterface
{
	/**
	 * @param int[] $itemIds
	 */
	public function getByItemIds(array $itemIds): Entity\CheckList\TaskLinkCollection;

	public function getBySourceTaskId(int $sourceTaskId): Entity\CheckList\TaskLinkCollection;

	public function getByTaskId(int $taskId): ?Entity\CheckList\TaskLink;

	/**
	 * @throws TaskLinkException
	 */
	public function add(Entity\CheckList\TaskLink $link): int;

	/**
	 * @param int[] $itemIds
	 *
	 * @throws TaskLinkException
	 */
	public function deleteByItemIds(array $itemIds): void;

	/**
	 * @param int[] $taskIds
	 *
	 * @throws TaskLinkException
	 */
	public function deleteByTaskIds(array $taskIds): void;

	/**
	 * @throws TaskLinkException
	 */
	public function deleteBySourceTaskId(int $sourceTaskId): void;
}
