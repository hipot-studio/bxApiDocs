<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\FileDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\SkuDto;
use Bitrix\Mobile\UI\File;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Maps a trade offer the listing assembled onto its transport shape.
 *
 * An item expects the row as {@see \Bitrix\CatalogMobile\Infrastructure\Rest\Service\SkuCollectionService}
 * leaves it: ID, NAME and GALLERY, the last one holding the files of the offer already read for the whole
 * page at once. A key missing from the row gives an empty value rather than a missing field: the set of
 * fields of the answer is a matter of the request alone.
 *
 * The rule by which a level picks the fields it builds belongs to {@see AbstractSelectiveMapper}.
 */
final class SkuMapper extends AbstractSelectiveMapper
{
	private const PREVIEW_WIDTH = 120;

	private const PREVIEW_HEIGHT = 120;

	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(SkuDto::class);
		foreach ($items as $item)
		{
			$collection->add($this->mapSku(is_array($item) ? $item : [], $fields));
		}

		return $collection;
	}

	private function mapSku(array $row, array $fields): SkuDto
	{
		$dto = new SkuDto();

		$this->assign($dto, 'id', $fields, static fn(): int => (int)($row['ID'] ?? 0));
		$this->assign($dto, 'name', $fields, static fn(): ?string => self::toNullableString($row['NAME'] ?? null));
		$this->assign(
			$dto,
			'gallery',
			$fields,
			fn(): DtoCollection => $this->mapGallery($row['GALLERY'] ?? null, $this->nestedFields('gallery', $fields)),
		);

		return $dto;
	}

	/**
	 * An image whose file is gone never reaches the mapper: the listing leaves it out of the row rather
	 * than giving it a place in the gallery as an empty value.
	 */
	private function mapGallery(mixed $files, array $fields): DtoCollection
	{
		$gallery = new DtoCollection(FileDto::class);
		if (!is_array($files))
		{
			return $gallery;
		}

		foreach ($files as $file)
		{
			if ($file instanceof File)
			{
				$gallery->add($this->mapFile($file, $fields));
			}
		}

		return $gallery;
	}

	/**
	 * The preview is a picture generated from the file, so it is built only when a field of it was asked
	 * for - and once for the three of them.
	 */
	private function mapFile(File $file, array $fields): FileDto
	{
		$dto = new FileDto();

		$this->assign($dto, 'id', $fields, static fn(): ?int => $file->getId());
		$this->assign($dto, 'name', $fields, static fn(): ?string => $file->getName());
		$this->assign($dto, 'type', $fields, static fn(): ?string => $file->getType());
		$this->assign($dto, 'url', $fields, static fn(): ?string => $file->getUrl());
		$this->assign($dto, 'width', $fields, static fn(): ?int => $file->getWidth());
		$this->assign($dto, 'height', $fields, static fn(): ?int => $file->getHeight());

		$wantsPreview =
			$this->isRequested('previewUrl', $fields)
			|| $this->isRequested('previewWidth', $fields)
			|| $this->isRequested('previewHeight', $fields)
		;
		$preview = $wantsPreview ? $file->getPreview(self::PREVIEW_WIDTH, self::PREVIEW_HEIGHT) : null;

		$this->assign($dto, 'previewUrl', $fields, static fn(): ?string => $preview?->getUrl());
		$this->assign($dto, 'previewWidth', $fields, static fn(): ?int => $preview?->getWidth());
		$this->assign($dto, 'previewHeight', $fields, static fn(): ?int => $preview?->getHeight());

		return $dto;
	}
}
