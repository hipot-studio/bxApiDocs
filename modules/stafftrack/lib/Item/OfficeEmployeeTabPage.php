<?php

namespace Bitrix\StaffTrack\Item;

use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\StaffTrack\Item\Collection\OfficeEmployeeCollection;

class OfficeEmployeeTabPage implements Arrayable
{
	public function __construct(
		public int $departmentId,
		public OfficeEmployeeCollection $employees,
		public int $nextAfterUserId,
		public bool $hasMore,
	) {}

	public function toArray(): array
	{
		return [
			'departmentId' => $this->departmentId,
			'employees' => $this->employees->toArray(),
			'nextAfterUserId' => $this->nextAfterUserId,
			'hasMore' => $this->hasMore,
		];
	}
}
