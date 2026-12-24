<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto;

use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\StaffTrack\Item\OfficePhoto;

final class OfficePhotoDto extends Dto
{
	public int $id;
	public string $url;
	public string $previewUrl;

	public static function fromPhoto(OfficePhoto $photo): self
	{
		$dto = new self();
		$dto->id = $photo->id;
		$dto->url = $photo->url;
		$dto->previewUrl = $photo->previewUrl;

		return $dto;
	}
}
