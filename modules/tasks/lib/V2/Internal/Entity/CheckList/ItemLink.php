<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\CheckList;

use Bitrix\Tasks\V2\Internal\Entity\Task\Status;
use Bitrix\Tasks\V2\Internal\Entity\Trait\MapTypeTrait;
use Bitrix\Tasks\V2\Internal\Entity\ValueObjectInterface;

/**
 * What an item of a checklist tells the client about its derived task.
 *
 * The object itself is the whole sign of a live link, and a live link always names its task: the identifier is
 * given to everyone who sees the checklist, so the way to the derived task is the same from the chip as it is from
 * the message in the chat, and the task itself answers for the right to open it. Status and deadline are the
 * reader's part alone.
 *
 * There is no separate field of permission: an empty status on a live link is what says the reader may not read
 * the derived task, and nothing else may empty it.
 */
class ItemLink implements ValueObjectInterface
{
	use MapTypeTrait;

	public function __construct(
		public readonly ?int $taskId = null,
		public readonly ?Status $status = null,
		public readonly ?int $deadlineTs = null,
	)
	{
	}

	public static function mapFromArray(array $props): static
	{
		return new static(
			taskId: static::mapInteger($props, 'taskId'),
			status: static::mapBackedEnum($props, 'status', Status::class),
			deadlineTs: static::mapInteger($props, 'deadlineTs'),
		);
	}

	public function toArray(): array
	{
		return [
			'taskId' => $this->taskId,
			'status' => $this->status?->value,
			'deadlineTs' => $this->deadlineTs,
		];
	}
}
