<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\CheckList;

use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\V2\Internal\Entity\AbstractEntity;
use Bitrix\Tasks\V2\Internal\Entity\Trait\MapTypeTrait;

class TaskLink extends AbstractEntity
{
	use MapTypeTrait;

	public function __construct(
		public readonly ?int $id = null,
		#[PositiveNumber]
		public readonly ?int $itemId = null,
		#[PositiveNumber]
		public readonly ?int $taskId = null,
		#[PositiveNumber]
		public readonly ?int $sourceTaskId = null,
		#[PositiveNumber]
		public readonly ?int $createdBy = null,
		public readonly ?int $createdAtTs = null,
	)
	{

	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public static function mapFromArray(array $props): static
	{
		return new static(
			id: static::mapInteger($props, 'id'),
			itemId: static::mapInteger($props, 'itemId'),
			taskId: static::mapInteger($props, 'taskId'),
			sourceTaskId: static::mapInteger($props, 'sourceTaskId'),
			createdBy: static::mapInteger($props, 'createdBy'),
			createdAtTs: static::mapInteger($props, 'createdAtTs'),
		);
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'itemId' => $this->itemId,
			'taskId' => $this->taskId,
			'sourceTaskId' => $this->sourceTaskId,
			'createdBy' => $this->createdBy,
			'createdAtTs' => $this->createdAtTs,
		];
	}
}
