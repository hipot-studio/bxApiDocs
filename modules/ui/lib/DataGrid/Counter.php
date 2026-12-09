<?php

namespace Bitrix\UI\DataGrid;

/**
 * A counter shown in a cell next to its value, whatever the type of the cell is.
 */
final class Counter
{
	public function __construct(
		public readonly int $value,
		public readonly CounterStyle $style = CounterStyle::FilledNoAccent,
		public readonly bool $alignLeft = false,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'value' => $this->value,
			'style' => $this->style->value,
			'align' => $this->alignLeft ? 'left' : 'right',
		];
	}
}
