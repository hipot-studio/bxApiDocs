<?php

namespace Bitrix\UI\DataGrid;

final class CurrencyOption
{
	public function __construct(
		public readonly string $id,
		public readonly string $title,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'title' => $this->title,
		];
	}
}
