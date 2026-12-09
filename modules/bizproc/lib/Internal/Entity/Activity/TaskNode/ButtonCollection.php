<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Bizproc\Internal\Entity\AbstractCollection;
use Bitrix\Main\Type\Contract\Arrayable;

/**
 * @extends AbstractCollection<Button>
 */
final class ButtonCollection extends AbstractCollection implements Arrayable
{
	protected function isValidItem(mixed $item): bool
	{
		return $item instanceof Button;
	}

	public function findById(string $id): ?Button
	{
		foreach ($this->items as $button)
		{
			if ($button->id === $id)
			{
				return $button;
			}
		}

		return null;
	}

	public function findBySlot(int $slot): ?Button
	{
		foreach ($this->items as $button)
		{
			if ($button->slot === $slot)
			{
				return $button;
			}
		}

		return null;
	}

	/**
	 * The buttons in the order the author put them in: the order of the executor form and the priority of
	 * a draw alike (AC-011). Equal Sort is decided by the slot, so the order never depends on the storage.
	 *
	 * @return list<Button>
	 */
	public function inDisplayOrder(): array
	{
		$buttons = $this->items;
		usort($buttons, static fn(Button $left, Button $right) =>
			[$left->sort, $left->slot] <=> [$right->sort, $right->slot]
		);

		return $buttons;
	}

	public function toArray(): array
	{
		return array_map(static fn(Button $item) => $item->toArray(), $this->items);
	}
}
