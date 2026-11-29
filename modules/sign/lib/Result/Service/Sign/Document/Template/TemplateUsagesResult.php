<?php

namespace Bitrix\Sign\Result\Service\Sign\Document\Template;

use Bitrix\Sign\Item\Document\Template\UsagePlaceCollection;
use Bitrix\Sign\Result\SuccessResult;

/**
 * Answer of the "where the template is occupied" action: the folder holding the template and the
 * places in processes. The url of the folder is not served - the client opens the folder itself.
 */
class TemplateUsagesResult extends SuccessResult
{
	private function __construct(
		public readonly ?array $folder,
		public readonly array $places,
		public readonly bool $placesChecked,
		public readonly bool $placesComplete,
	)
	{
	}

	public static function create(
		?int $folderId,
		?string $folderTitle,
		UsagePlaceCollection $places,
		bool $placesChecked,
		bool $placesComplete,
	): self
	{
		return new self(
			folder: $folderId === null ? null : ['id' => $folderId, 'title' => (string)$folderTitle],
			places: $places->toArrayList(),
			placesChecked: $placesChecked,
			placesComplete: $placesComplete,
		);
	}
}
