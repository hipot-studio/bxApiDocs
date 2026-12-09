<?php

namespace Bitrix\StaffTrack\Item;

use Bitrix\Main\Type\Contract\Arrayable;

final class UnassignedEmployee implements Arrayable
{
	public function __construct(
		public int $id,
		public string $name,
		public string $avatar,
		public string $workPosition,
	) {}

	/**
	 * @return array{id: int, name: string, avatar: string, workPosition: string}
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'name' => $this->name,
			'avatar' => $this->avatar,
			'workPosition' => $this->workPosition,
		];
	}
}
