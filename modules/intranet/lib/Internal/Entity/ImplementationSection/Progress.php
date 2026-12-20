<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection;

use Bitrix\Main\Type\Contract\Arrayable;

final class Progress implements Arrayable
{
	public function __construct(
		public readonly int $completed,
		public readonly int $total,
	)
	{
	}

	public function getPercent(): int
	{
		return $this->total > 0 ? (int)round($this->completed * 100 / $this->total) : 0;
	}

	public function toArray(): array
	{
		return ['completed' => $this->completed, 'total' => $this->total, 'percent' => $this->getPercent()];
	}

	/** @param iterable<self> $items */
	public static function sum(iterable $items): self
	{
		$completed = 0;
		$total = 0;

		foreach ($items as $item)
		{
			$completed += $item->completed;
			$total += $item->total;
		}

		return new self($completed, $total);
	}
}
