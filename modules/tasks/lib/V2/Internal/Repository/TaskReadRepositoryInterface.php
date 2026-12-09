<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Repository\Task\Filter;
use Bitrix\Tasks\V2\Internal\Repository\Task\ListSelect;
use Bitrix\Tasks\V2\Internal\Repository\Task\Order;
use Bitrix\Tasks\V2\Internal\Repository\Task\Select;

interface TaskReadRepositoryInterface
{
	public function getById(int $id, ?Select $select = null): ?Entity\Task;

	public function getAttachmentIds(int $taskId): array;

	public function getList(
		?Pagination $pagination = null,
		?ListSelect $select = null,
		?Order $order = null,
		?Filter $filter = null,
	): Entity\TaskCollection;

	/**
	 * Statuses and deadlines of many tasks in one read, for a read model that shows the state of a task it does not
	 * carry itself. A task in the graveyard is absent from the answer, just as one that never was.
	 *
	 * @param int[] $taskIds
	 *
	 * @return array<int, Entity\Task> taskId => task holding its status and deadline and nothing else
	 */
	public function findStatusAndDeadlineByTaskIds(array $taskIds): array;

	public function getCount(?Filter $filter = null): int;
}
