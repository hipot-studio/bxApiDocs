<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Update;

use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Trait\ConfigTrait;

class UpdateRelatedTasks
{
	use ConfigTrait;

	private const LOG_MARKER = 'TASKS_RELATED_TASKS_ACCESS_SKIPPED';

	/**
	 * Only the difference is written: rebuilding the whole set would delete the rows that stay
	 * in it and store them again the other way round, and REST V1 and the mobile app read the
	 * stored direction.
	 *
	 * A link is dropped on the side of the saved task alone. REST V1, the mobile app and business
	 * processes build the set they send from that side of the stored rows, so a link entered in the
	 * other card is missing from it and a two-sided delete would take that link off without anyone
	 * asking. Adding stays undirected: a stored reverse row already is the link asked for. Dropping
	 * a link from either side belongs to RelatedTaskService, the path of the task card, which shows
	 * the user the whole undirected set.
	 *
	 * Both sides of the difference are filtered by read access: a link to a task the user cannot
	 * read is not created, because it would show up on that task too, and a stored one is not
	 * deleted, because the user was never shown it. The task card cannot drop a link this way: its
	 * set comes from what the user was shown. REST and business processes send the set knowingly,
	 * so a link they ask for and do not get goes to the log.
	 */
	public function __invoke(array $fields, array $fullTaskData): void
	{
		if (!is_array($fields['DEPENDS_ON'] ?? null))
		{
			return;
		}

		$taskId = (int)$fields['ID'];

		$target = $fields['DEPENDS_ON'];
		Collection::normalizeArrayValuesByInt($target, false);
		$target = array_values(array_diff($target, [$taskId]));

		$repository = Container::getInstance()->getRelatedTaskRepository();

		$current = $repository->getRelatedTaskIds($taskId);
		$owned = $repository->getOwnedRelatedTaskIds($taskId);

		$removable = array_values(array_diff($owned, $target));
		$addable = array_values(array_diff($target, $current));
		$changeable = array_merge($removable, $addable);

		$readable = Container::getInstance()
			->get(TaskRightService::class)
			->filterReadable($this->config->getUserId(), $changeable)
		;

		$this->logSkippedTaskIds($taskId, array_values(array_diff($addable, $readable)));

		$repository->deleteOwnedRelatedTaskIds($taskId, array_values(array_intersect($removable, $readable)));
		$repository->save($taskId, array_values(array_intersect($addable, $readable)));
	}

	/**
	 * @param int[] $skippedTaskIds
	 */
	private function logSkippedTaskIds(int $taskId, array $skippedTaskIds): void
	{
		if ($skippedTaskIds === [])
		{
			return;
		}

		Container::getInstance()->getLogger()->logWarning(
			[
				'taskId' => $taskId,
				'userId' => $this->config->getUserId(),
				'skippedTaskIds' => $skippedTaskIds,
			],
			self::LOG_MARKER,
		);
	}
}
