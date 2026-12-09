<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Pull\Push;

use Bitrix\Tasks\Integration\Pull\PushCommand;

/**
 * The links of these items of a task have changed, and that is the whole of it.
 *
 * What became of a link the card reads back through the link list of the task, where the right to see a derived
 * task is decided as well. So one and the same payload goes to every participant: it gives away nothing the read
 * model would keep from a recipient.
 */
class CheckListLinkUpdated extends AbstractPayload
{
	/**
	 * @param int[] $itemIds
	 */
	public function __construct(
		public readonly int $taskId,
		public readonly array $itemIds,
	)
	{
	}

	public function getCommand(): string
	{
		return PushCommand::CHECKLIST_LINK_UPDATED;
	}

	/** @return array{TASK_ID: int, ITEM_IDS: int[]} */
	public function toArray(): array
	{
		return [
			'TASK_ID' => $this->taskId,
			'ITEM_IDS' => $this->itemIds,
		];
	}
}
