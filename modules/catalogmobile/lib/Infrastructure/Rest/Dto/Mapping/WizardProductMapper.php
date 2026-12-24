<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\Component\ImageInput;
use Bitrix\Catalog\v2\Image\MorePhotoImage;
use Bitrix\Catalog\v2\Sku\BaseSku;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\WizardProductDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\WizardProductPhotoDto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;

/**
 * Maps a saved trade offer onto the answer of the product wizard.
 *
 * An item is the offer itself, or its id alone when the offer could not be read back after the save.
 * The answer therefore always names the product that was stored, and only the list of photos is lost
 * with the offer - the old layer answered such a save with an empty body instead.
 *
 * The whole answer is two fields, so nothing here is filtered by the requested set: both methods of the
 * wizard answer with all of it.
 */
final class WizardProductMapper extends Mapper
{
	/**
	 * @param array<BaseSku|int> $items
	 */
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(WizardProductDto::class);
		foreach ($items as $item)
		{
			$collection->add(self::mapProduct($item));
		}

		return $collection;
	}

	private static function mapProduct(BaseSku|int $item): WizardProductDto
	{
		$dto = new WizardProductDto();

		$dto->id = $item instanceof BaseSku ? (int)$item->getId() : $item;
		$dto->morePhoto = $item instanceof BaseSku
			? self::mapPhotos($item)
			: new DtoCollection(WizardProductPhotoDto::class)
		;

		return $dto;
	}

	private static function mapPhotos(BaseSku $variation): DtoCollection
	{
		$collection = new DtoCollection(WizardProductPhotoDto::class);

		$morePhotoProperty = $variation->getPropertyCollection()->findByCodeLazy(MorePhotoImage::CODE);
		$propertyId = $morePhotoProperty ? $morePhotoProperty->getId() : '';
		$signedValues = (new ImageInput($variation))->getFormattedField()['values'] ?? [];

		foreach ($variation->getImageCollection()->getMorePhotos() as $image)
		{
			$propertyValueId = $image->getPropertyValueId();
			$valueCode = "PROPERTY_{$propertyId}_{$propertyValueId}";

			$dto = new WizardProductPhotoDto();

			$dto->iblockPropertyValue = $propertyValueId;
			$dto->fileId = $image->getId();
			$dto->valueCode = $valueCode;
			// A photo the image input did not sign leaves without a signed id rather than without a place
			// in the list: the caller still learns the photo is there.
			$dto->signedFileId = isset($signedValues[$valueCode]) ? (string)$signedValues[$valueCode] : null;

			$collection->add($dto);
		}

		return $collection;
	}
}
