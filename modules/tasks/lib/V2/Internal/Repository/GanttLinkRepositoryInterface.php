<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Tasks\V2\Internal\Entity\Task\GanttLink;
use Bitrix\Tasks\V2\Internal\Entity\Task\GanttLinkCollection;

interface GanttLinkRepositoryInterface
{
	public function getLinkTypes(int $taskId, array $dependentIds): array;
	public function getTaskLinks(int $taskId, ?int $limit = null, ?int $offset = null): GanttLinkCollection;
	public function getLinksByTaskIds(array $taskIds): GanttLinkCollection;

	/**
	 * Returns the subset of the given task ids that have a direct gantt link in any role.
	 *
	 * @param int[] $taskIds
	 * @return int[]
	 */
	public function filterTaskIdsWithLinks(array $taskIds): array;

	public function update(GanttLink $ganttLink): void;

	/**
	 * Includes derived transitive rows (DIRECT = 0), unlike getTaskLinks() and filterTaskIdsWithLinks().
	 * The task is looked up as the dependent side only.
	 */
	public function containsLinks(int $taskId): bool;
}
