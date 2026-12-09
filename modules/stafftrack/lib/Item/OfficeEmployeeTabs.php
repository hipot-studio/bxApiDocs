<?php

namespace Bitrix\StaffTrack\Item;

use Bitrix\Main\Type\Contract\Arrayable;

class OfficeEmployeeTabs implements Arrayable
{
	/**
	 * @param OfficeEmployeeTab[] $items
	 */
	public function __construct(
		public array $items,
		public OfficeEmployeeTabPage $firstPage,
	) {}

	public function toArray(): array
	{
		return [
			'items' => array_values(
				array_map(static fn (OfficeEmployeeTab $item): array => $item->toArray(), $this->items),
			),
			'firstPage' => $this->firstPage->toArray(),
		];
	}
}
