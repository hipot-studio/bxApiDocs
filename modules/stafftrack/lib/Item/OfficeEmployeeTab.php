<?php

namespace Bitrix\StaffTrack\Item;

use Bitrix\Main\Type\Contract\Arrayable;

class OfficeEmployeeTab implements Arrayable
{
	public function __construct(
		public int $departmentId,
		public string $title,
	) {}

	public function toArray(): array
	{
		return [
			'departmentId' => $this->departmentId,
			'title' => $this->title,
		];
	}
}
