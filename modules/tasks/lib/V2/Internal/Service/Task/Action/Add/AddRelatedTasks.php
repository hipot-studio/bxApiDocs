<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Add;

use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Trait\ConfigTrait;

class AddRelatedTasks
{
	use ConfigTrait;

	private const LOG_MARKER = 'TASKS_RELATED_TASKS_ACCESS_SKIPPED';

	public function __invoke(array $fields): void
	{
		if (!is_array($fields['DEPENDS_ON'] ?? null))
		{
			return;
		}

		$taskId = (int)$fields['ID'];

		$requested = $fields['DEPENDS_ON'];
		Collection::normalizeArrayValuesByInt($requested, false);

		$readable = $this->getReadableTaskIds($requested);

		$this->logSkippedTaskIds($taskId, array_values(array_diff($requested, $readable)));

		$repository = Container::getInstance()->getRelatedTaskRepository();

		$repository->save($taskId, $readable);
	}

	/**
	 * A link to a task the user cannot read is not created: the link is undirected, so it would show
	 * up on that task too. The task card never sends such a task, while REST and business processes
	 * can, so the skipped ids go to the log.
	 *
	 * @param int[] $taskIds
	 * @return int[]
	 */
	private function getReadableTaskIds(array $taskIds): array
	{
		return Container::getInstance()
			->get(TaskRightService::class)
			->filterReadable($this->config->getUserId(), $taskIds)
		;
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
