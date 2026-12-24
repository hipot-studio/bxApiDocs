<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\BaseType\Value;

/**
 * A walk over the chain of employees: the position of the walk, the steps given out are kept by the value.
 */
final class UserIteratorCursor implements IterableValueCursor
{
	private UserIterator $value;
	private int $position;

	public function __construct(UserIterator $value, int $position = 0)
	{
		$this->value = $value;
		$this->position = $position;
	}

	public function next(): ?UserIteratorStep
	{
		$step = $this->value->issue($this->position);
		if ($step !== null)
		{
			$this->position++;
		}

		return $step;
	}

	public function __serialize(): array
	{
		return [
			'value' => $this->value,
			'position' => $this->position,
		];
	}

	public function __unserialize(array $data): void
	{
		$value = $data['value'] ?? null;
		$this->value = $value instanceof UserIterator ? $value : new UserIterator('', [], exhausted: true);

		$position = $data['position'] ?? null;
		$this->position = is_int($position) && $position >= 0 ? $position : 0;
	}
}
