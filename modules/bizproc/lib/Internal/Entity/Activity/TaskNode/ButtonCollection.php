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
	/** C-LIMIT: the most buttons a task node takes. */
	public const MAX_BUTTONS = 10;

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

	/**
	 * The button an answer given by a status alone (the inline answer of the task list, the mobile
	 * application) means: found only while it is the one button of its colour, otherwise the answer
	 * cannot tell which of them was pressed.
	 */
	public function findSingleByDecision(ButtonDecision $decision): ?Button
	{
		$found = null;
		foreach ($this->items as $button)
		{
			if ($button->decision() !== $decision)
			{
				continue;
			}

			if ($found !== null)
			{
				return null;
			}

			$found = $button;
		}

		return $found;
	}

	/**
	 * The buttons in the order the author put them in: the order of the executor form and the priority of
	 * a draw alike (AC-011). Equal Sort is decided by the position in the list, so the order never depends
	 * on the sorting algorithm.
	 *
	 * @return list<Button>
	 */
	public function inDisplayOrder(): array
	{
		$positions = array_keys($this->items);
		usort(
			$positions,
			fn(int $left, int $right) => [$this->items[$left]->sort, $left] <=> [$this->items[$right]->sort, $right],
		);

		return array_map(fn(int $position) => $this->items[$position], $positions);
	}

	public function toArray(): array
	{
		return array_map(static fn(Button $item) => $item->toArray(), $this->items);
	}
}
