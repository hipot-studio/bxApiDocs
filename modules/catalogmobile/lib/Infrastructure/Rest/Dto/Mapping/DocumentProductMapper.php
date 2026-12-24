<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping;

use Bitrix\CatalogMobile\Dto\Measure;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\DocumentProductDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\FileDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\MeasureDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\MoneyDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\PriceDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\StoreDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\VatDto;
use Bitrix\CatalogMobile\InventoryControl\Dto\DocumentProductRecord;
use Bitrix\CatalogMobile\InventoryControl\Dto\Store;
use Bitrix\Mobile\UI\File;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Maps a domain document product row onto its transport shape.
 *
 * The rule by which a level picks the fields it builds belongs to {@see AbstractSelectiveMapper}.
 */
final class DocumentProductMapper extends AbstractSelectiveMapper
{
	/**
	 * @param DocumentProductRecord[] $items
	 */
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(DocumentProductDto::class);
		foreach ($items as $item)
		{
			$collection->add($this->mapRecord($item, $fields));
		}

		return $collection;
	}

	private function mapRecord(DocumentProductRecord $record, array $fields): DocumentProductDto
	{
		$dto = new DocumentProductDto();

		$this->assign($dto, 'id', $fields, static fn(): string => (string)$record->id);
		$this->assign($dto, 'type', $fields, static fn(): ?int => self::toNullableInt($record->type));
		$this->assign($dto, 'documentId', $fields, static fn(): ?int => self::toNullableInt($record->documentId));
		$this->assign($dto, 'documentType', $fields, static fn(): ?string => self::toNullableString($record->documentType));
		$this->assign($dto, 'basketCode', $fields, static fn(): ?string => self::toNullableString($record->basketCode));
		$this->assign($dto, 'productId', $fields, static fn(): int => (int)$record->productId);
		$this->assign($dto, 'name', $fields, static fn(): ?string => self::toNullableString($record->name));
		$this->assign($dto, 'desktopUrl', $fields, static fn(): ?string => self::toNullableString($record->desktopUrl));
		$this->assign($dto, 'gallery', $fields, static fn(): array => self::mapGallery($record->gallery));
		$this->assign($dto, 'galleryInfo', $fields, fn(): array => $this->mapGalleryInfo($record->galleryInfo));
		$this->assign($dto, 'properties', $fields, static fn(): array => self::mapProperties($record->properties));
		$this->assign($dto, 'sections', $fields, static fn(): array => self::mapSections($record->sections));
		$this->assign($dto, 'barcode', $fields, static fn(): ?string => self::toNullableString($record->barcode));
		$this->assign($dto, 'oldBarcode', $fields, static fn(): ?string => self::toNullableString($record->oldBarcode));
		$this->assign($dto, 'amount', $fields, static fn(): float => (float)$record->amount);
		$this->assign($dto, 'price', $fields, fn(): ?PriceDto => $this->mapPrice($record->price, $this->nestedFields('price', $fields)));
		$this->assign($dto, 'measure', $fields, fn(): ?MeasureDto => $this->mapMeasure($record->measure, $this->nestedFields('measure', $fields)));
		$this->assign($dto, 'storeFrom', $fields, fn(): ?StoreDto => $this->mapStore($record->storeFrom, $this->nestedFields('storeFrom', $fields)));
		$this->assign($dto, 'storeTo', $fields, fn(): ?StoreDto => $this->mapStore($record->storeTo, $this->nestedFields('storeTo', $fields)));
		$this->assign($dto, 'storeFromId', $fields, static fn(): ?int => self::toNullableInt($record->storeFromId));
		$this->assign($dto, 'storeToId', $fields, static fn(): ?int => self::toNullableInt($record->storeToId));
		$this->assign($dto, 'storeFromAmount', $fields, static fn(): float => (float)$record->storeFromAmount);
		$this->assign($dto, 'storeToAmount', $fields, static fn(): float => (float)$record->storeToAmount);
		$this->assign($dto, 'storeFromAvailableAmount', $fields, static fn(): float => (float)$record->storeFromAvailableAmount);
		$this->assign($dto, 'storeToAvailableAmount', $fields, static fn(): float => (float)$record->storeToAvailableAmount);
		$this->assign($dto, 'hasStoreFromAccess', $fields, static fn(): bool => (bool)$record->hasStoreFromAccess);
		$this->assign($dto, 'hasStoreToAccess', $fields, static fn(): bool => (bool)$record->hasStoreToAccess);
		$this->assign($dto, 'skuTree', $fields, static fn(): array => (array)$record->skuTree);

		return $dto;
	}

	private function mapPrice(mixed $price, array $fields): ?PriceDto
	{
		if (!is_array($price))
		{
			return null;
		}

		$dto = new PriceDto();

		$this->assign($dto, 'purchase', $fields, fn(): ?MoneyDto => $this->mapMoney(
			$price['purchase'] ?? null,
			$this->nestedFields('purchase', $fields),
		));
		$this->assign($dto, 'sell', $fields, fn(): ?MoneyDto => $this->mapMoney(
			$price['sell'] ?? null,
			$this->nestedFields('sell', $fields),
		));
		$this->assign($dto, 'vat', $fields, fn(): ?VatDto => $this->mapVat(
			$price['vat'] ?? null,
			$this->nestedFields('vat', $fields),
		));

		return $dto;
	}

	private function mapMoney(mixed $money, array $fields): ?MoneyDto
	{
		if (!is_array($money))
		{
			return null;
		}

		$dto = new MoneyDto();

		$this->assign($dto, 'amount', $fields, static fn(): float => (float)($money['amount'] ?? 0));
		$this->assign($dto, 'currency', $fields, static fn(): ?string => self::toNullableString($money['currency'] ?? null));

		return $dto;
	}

	private function mapVat(mixed $vat, array $fields): ?VatDto
	{
		if (!is_array($vat))
		{
			return null;
		}

		$dto = new VatDto();

		$this->assign($dto, 'priceWithVat', $fields, static fn(): float => (float)($vat['priceWithVat'] ?? 0));
		// The rate stays a fraction, the way the domain reports it: 0.2 means 20%.
		$this->assign($dto, 'vatRate', $fields, static fn(): ?float => isset($vat['vatRate']) ? (float)$vat['vatRate'] : null);
		$this->assign($dto, 'vatIncluded', $fields, static fn(): bool => self::toBool($vat['vatIncluded'] ?? null));
		$this->assign($dto, 'vatValue', $fields, static fn(): float => (float)($vat['vatValue'] ?? 0));

		return $dto;
	}

	private function mapMeasure(mixed $measure, array $fields): ?MeasureDto
	{
		if (!$measure instanceof Measure)
		{
			return null;
		}

		$dto = new MeasureDto();

		$this->assign($dto, 'id', $fields, static fn(): ?int => self::toNullableInt($measure->id));
		$this->assign($dto, 'code', $fields, static fn(): ?string => self::toNullableString($measure->code));
		$this->assign($dto, 'name', $fields, static fn(): ?string => self::toNullableString($measure->name));
		$this->assign($dto, 'isDefault', $fields, static fn(): bool => (bool)$measure->isDefault);

		return $dto;
	}

	private function mapStore(mixed $store, array $fields): ?StoreDto
	{
		if (!$store instanceof Store)
		{
			return null;
		}

		$dto = new StoreDto();

		$this->assign($dto, 'id', $fields, static fn(): ?int => self::toNullableInt($store->id));
		$this->assign($dto, 'title', $fields, static fn(): ?string => self::toNullableString($store->title));

		return $dto;
	}

	/**
	 * @return int[]
	 */
	private static function mapGallery(mixed $gallery): array
	{
		if (!is_array($gallery))
		{
			return [];
		}

		return array_values(array_map(static fn($fileId): int => (int)$fileId, $gallery));
	}

	/**
	 * Keyed by file id, so the caller can look a file of the gallery up without walking a list.
	 * A key with no file behind it keeps its place: the gallery of the product still lists that image.
	 *
	 * @return array<int, array|null>
	 */
	private function mapGalleryInfo(mixed $galleryInfo): array
	{
		if (!is_array($galleryInfo))
		{
			return [];
		}

		$result = [];
		foreach ($galleryInfo as $fileId => $file)
		{
			$info = self::toFileInfo($file);
			$result[(int)$fileId] = $info === null ? null : self::mapFile($info)->toArray();
		}

		return $result;
	}

	/**
	 * A file of the gallery reaches the mapper in one of two shapes: the object of a row just assembled, and
	 * the array of a row the caller sends back to have its currency converted - the record restores objects
	 * for the stores and the unit of measure alone. Both go through the same transport shape below, so the
	 * answer does not depend on where the row came from. Anything else is no file at all.
	 */
	private static function toFileInfo(mixed $file): ?array
	{
		if ($file instanceof File)
		{
			return $file->getInfo();
		}

		return is_array($file) ? $file : null;
	}

	/**
	 * Keys the caller sent that belong to no file are dropped: the shape of the answer is this one.
	 */
	private static function mapFile(array $info): FileDto
	{
		$dto = new FileDto();

		$dto->id = self::toNullableInt($info['id'] ?? null);
		$dto->name = self::toNullableString($info['name'] ?? null);
		$dto->type = self::toNullableString($info['type'] ?? null);
		$dto->url = self::toNullableString($info['url'] ?? null);
		$dto->width = self::toNullableInt($info['width'] ?? null);
		$dto->height = self::toNullableInt($info['height'] ?? null);
		$dto->previewUrl = self::toNullableString($info['previewUrl'] ?? null);
		$dto->previewWidth = self::toNullableInt($info['previewWidth'] ?? null);
		$dto->previewHeight = self::toNullableInt($info['previewHeight'] ?? null);

		return $dto;
	}

	/**
	 * @return array<int, array{name: ?string, value: ?string}>
	 */
	private static function mapProperties(mixed $properties): array
	{
		if (!is_array($properties))
		{
			return [];
		}

		$result = [];
		foreach ($properties as $property)
		{
			if (!is_array($property))
			{
				continue;
			}

			$result[] = [
				'name' => self::toNullableString($property['name'] ?? null),
				'value' => self::toNullableString($property['value'] ?? null),
			];
		}

		return $result;
	}

	/**
	 * @return array<int, array{id: int, name: ?string}>
	 */
	private static function mapSections(mixed $sections): array
	{
		if (!is_array($sections))
		{
			return [];
		}

		$result = [];
		foreach ($sections as $section)
		{
			if (!is_array($section))
			{
				continue;
			}

			$result[] = [
				'id' => (int)($section['id'] ?? 0),
				'name' => self::toNullableString($section['name'] ?? null),
			];
		}

		return $result;
	}

	/**
	 * The domain keeps the flag the way the database stores it, so the conversion happens on the boundary.
	 */
	private static function toBool(mixed $value): bool
	{
		if (is_string($value))
		{
			return $value === 'Y';
		}

		return (bool)$value;
	}
}
