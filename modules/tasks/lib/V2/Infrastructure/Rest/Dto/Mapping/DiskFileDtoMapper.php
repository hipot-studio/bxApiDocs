<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\DiskFileDto;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Entity\DiskFile;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Entity\DiskFileCollection;

class DiskFileDtoMapper
{
	public function mapToDtoCollection(DiskFileCollection $collection, ?Request $request = null): DtoCollection
	{
		$result = new DtoCollection(DiskFileDto::class);

		foreach ($collection as $file)
		{
			$result->add($this->mapToDto($file, $request));
		}

		return $result;
	}

	public function mapToDto(DiskFile $file, ?Request $request = null): DiskFileDto
	{
		$dto = new DiskFileDto();
		$selected = $request?->select?->getList(true) ?? [];

		$this->fill($dto, $selected, 'id', is_numeric($file->id) ? (int)$file->id : null);
		$this->fill($dto, $selected, 'objectId', $file->getDiskObjectId());
		$this->fill($dto, $selected, 'name', $file->name);
		$this->fill($dto, $selected, 'type', $file->type);
		$this->fill($dto, $selected, 'size', $file->size);
		$this->fill($dto, $selected, 'width', $file->width);
		$this->fill($dto, $selected, 'height', $file->height);
		$this->fill($dto, $selected, 'isImage', $file->isImage);
		$this->fill($dto, $selected, 'isVideo', $file->isVideo);
		$this->fill($dto, $selected, 'downloadUrl', $file->downloadUrl);
		$this->fill($dto, $selected, 'previewUrl', $file->serverPreviewUrl);
		$this->fill($dto, $selected, 'ownerId', $file->owner?->getId());

		return $dto;
	}

	private function fill(DiskFileDto $dto, array $selected, string $field, mixed $value): void
	{
		if ($selected === [] || in_array($field, $selected, true))
		{
			$dto->{$field} = $value;
		}
	}
}
