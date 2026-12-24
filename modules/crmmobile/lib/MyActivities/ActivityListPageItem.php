<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * An item of a list page: the list item together with what the row of the page shows besides it.
 */
final readonly class ActivityListPageItem implements Arrayable
{
	/**
	 * @param array{id: int, name: string, avatarUrl: string}|null $responsible
	 */
	public function __construct(
		public ActivityListItem $item,
		public string $descriptionPreview,
		public ?array $responsible,
		public bool $canComplete,
	)
	{
	}

	/**
	 * The fields of the list item and then the fields of the page, in one flat array.
	 */
	public function toArray(): array
	{
		return $this->item->toArray() + [
			'descriptionPreview' => $this->descriptionPreview,
			'responsible' => $this->responsible,
			'canComplete' => $this->canComplete,
		];
	}
}
