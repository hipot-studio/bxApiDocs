<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * One activity for the read only view: the list item together with the fields only the view shows.
 */
final readonly class ActivityView implements Arrayable
{
	/**
	 * @param array{id: int, name: string, avatarUrl: string}|null $responsible
	 * @param array<array{id: int, name: string, size: int, url: string}> $files
	 */
	public function __construct(
		public ActivityListItem $item,
		public ?int $startTime,
		public ?int $endTime,
		public string $location,
		public string $description,
		public ?array $responsible,
		public bool $canComplete,
		public array $files,
	)
	{
	}

	/**
	 * The fields of the list item and then the fields of the view, in one flat array.
	 */
	public function toArray(): array
	{
		return $this->item->toArray() + [
			'startTime' => $this->startTime,
			'endTime' => $this->endTime,
			'location' => $this->location,
			'description' => $this->description,
			'responsible' => $this->responsible,
			'canComplete' => $this->canComplete,
			'files' => $this->files,
		];
	}
}
