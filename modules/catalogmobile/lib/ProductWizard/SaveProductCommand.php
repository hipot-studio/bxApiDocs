<?php

namespace Bitrix\CatalogMobile\ProductWizard;

use Bitrix\Catalog\Component\ImageInput;
use Bitrix\Catalog\Controller\ProductSelector;
use Bitrix\Catalog\v2\Barcode\Barcode;
use Bitrix\Catalog\v2\Image\MorePhotoImage;
use Bitrix\Catalog\v2\IoC\ServiceContainer;
use Bitrix\Catalog\v2\Sku\BaseSku;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Mobile\Command;

Loader::requireModule('catalog');
Loader::requireModule('iblock');

final class SaveProductCommand extends Command
{
	private array $fields;
	private ?int $variationId;
	private ProductSelector $controller;
	private int $productIblockId;
	private ?array $oldProductFields = null;

	public function __construct(array $fields, ?int $variationId = null)
	{
		$this->fields = self::withoutRecordFields($fields);
		$this->variationId = $variationId;
		$this->productIblockId = (int)$this->fields['IBLOCK_ID'];
		$this->controller = new ProductSelector();
	}

	/**
	 * The fields describe a product; they do not name the record it is written into. An `ID` among them
	 * names one: the entity of the catalog reads its own id out of the fields, so a creation carrying the
	 * id of another element is saved as a change of that element - past the rights asked for the element
	 * the caller did name, and past the information block it belongs to. Authorship goes for the same
	 * reason: it belongs to whoever saves rather than to whoever asks.
	 */
	private static function withoutRecordFields(array $fields): array
	{
		unset($fields['ID'], $fields['CREATED_BY'], $fields['MODIFIED_BY']);

		return $fields;
	}

	/**
	 * Whether the preparation leaves anything for the catalog to write.
	 *
	 * A change of nothing is turned down by the catalog without a word, so a caller that lets one through
	 * reads the refusal as a save that failed. The rules are the ones the preparation itself goes by, and
	 * they are asked about here rather than guessed at from the fields the caller sent.
	 */
	public function hasFieldsToSave(): bool
	{
		if (!$this->variationId)
		{
			return $this->fields !== [];
		}

		$oldFields = $this->getOldProductFields($this->variationId);

		return $this->prepareNewProductFields($this->fields, $oldFields) !== [];
	}

	/**
	 * The fields of the offer as it stands now, read once.
	 *
	 * Both the question of whether anything is left to save and the save itself ask for them, and both come
	 * before anything is written, so the answer cannot have gone stale between the two.
	 */
	private function getOldProductFields(int $variationId): array
	{
		return $this->oldProductFields ??= $this->prepareOldProductFields($variationId);
	}

	public function execute(): Result
	{
		$result = new Result();

		$response = $this->callCatalogController();

		if ($response === null)
		{
			$result->addErrors($this->controller->getErrors());
		}
		else
		{
			$result = $this->finalize((int)$response['id']);
		}

		return $result;
	}

	private function callCatalogController(): ?array
	{
		if ($this->variationId)
		{
			$productId = $this->getParentProductId($this->variationId);
			$oldFields = $this->getOldProductFields($this->variationId);
			$fields = $this->prepareNewProductFields($this->fields, $oldFields);

			$response = $this->controller->updateSkuAction(
				$this->variationId,
				$fields,
				$oldFields
			);
			if ($response && isset($fields['MORE_PHOTO']))
			{
				$this->controller->saveMorePhotoAction(
					$productId,
					$this->variationId,
					$this->productIblockId,
					$fields['MORE_PHOTO']
				);
			}
		}
		else
		{
			$response = $this->controller->createProductAction($this->fields);
		}

		return $response;
	}

	private function getParentProductId(int $variationId): int
	{
		$variation = $this->getVariation($variationId);
		if (!$variation)
		{
			return $variationId;
		}

		$parent = $variation->getParent();
		if (!$parent)
		{
			return $variationId;
		}

		return $parent->getId();
	}

	private function prepareOldProductFields(int $variationId): array
	{
		$variation = $this->getVariation($variationId);
		if (!$variation)
		{
			return [];
		}

		$oldFields = [];

		$barcodeCollection = $variation->getBarcodeCollection();

		/** @var Barcode $barcode */
		if ($barcode = $barcodeCollection->getFirst())
		{
			$oldFields['BARCODE'] = $barcode->getBarcode();
		}

		return $oldFields;
	}

	private function prepareNewProductFields(array $fields, array $oldFields = []): array
	{
		if (isset($fields['BARCODE']) && empty($fields['BARCODE']) && empty($oldFields['BARCODE']))
		{
			unset($fields['BARCODE']);
		}

		unset($fields['IBLOCK_ID']);

		return $fields;
	}

	private function getVariation(int $variationId): ?BaseSku
	{
		$repositoryFacade = ServiceContainer::getRepositoryFacade();
		if (!$repositoryFacade)
		{
			return null;
		}

		return $repositoryFacade->loadVariation($variationId);
	}

	private function finalize(int $variationId): Result
	{
		$result = new Result();

		$variation = $this->getVariation($variationId);
		if (!$variation)
		{
			return $result;
		}

		$parentProduct = $variation->getParent();
		if (!$parentProduct)
		{
			return $result;
		}

		$name = $this->fields['NAME'] ?? null;
		if (isset($name) && $parentProduct->getField('NAME') !== $name)
		{
			$parentProduct->setField('NAME', $name);
			$result = $parentProduct->save();
		}

		if ($result->isSuccess())
		{
			$result->setData($this->getProductData($variation));
		}

		return $result;
	}

	private function getProductData(BaseSku $variation): array
	{
		$morePhotoProperty = $variation->getPropertyCollection()->findByCodeLazy(MorePhotoImage::CODE);
		$propertyId = $morePhotoProperty ? $morePhotoProperty->getId() : '';
		$signedValues = (new ImageInput($variation))->getFormattedField()['values'];

		$morePhoto = [];
		foreach ($variation->getImageCollection()->getMorePhotos() as $morePhotoImage)
		{
			$propertyValueId = $morePhotoImage->getPropertyValueId();
			$fileId = $morePhotoImage->getId();
			$valueCode = "PROPERTY_{$propertyId}_{$propertyValueId}";

			$morePhoto[] = [
				'iblockPropertyValue' => $propertyValueId,
				'fileId' => $fileId,
				'valueCode' => $valueCode,
				'signedFileId' => $signedValues[$valueCode],
			];
		}

		return [
			'id' => $variation->getId(),
			'morePhoto' => $morePhoto,
		];
	}
}
