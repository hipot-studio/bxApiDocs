<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Catalog\Config\CatalogSettings;
use Bitrix\Catalog\Config\State;
use Bitrix\Catalog\Controller\ProductSelector;
use Bitrix\Catalog\StoreBarcodeTable;
use Bitrix\Catalog\v2\IoC\ServiceContainer;
use Bitrix\Catalog\v2\Sku\BaseSku;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\InventoryControlDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\MeasureDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\StoreDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\VatRateDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\WizardConfigDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\WizardPermissionsDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\WizardTaxesDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\WizardType;
use Bitrix\CatalogMobile\ProductWizard\SaveProductCommand;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;

Loc::loadMessages(__FILE__);

/**
 * The product wizard of the V3 layer: the dictionaries its steps are drawn with, the products they save,
 * and the rights asked on the way in.
 *
 * The wizard has no domain of its own - a product is saved by the controller of the catalog, called as a
 * plain object - so what is written here is the boundary: the rights are asked before anything is touched,
 * and the shape of the answer belongs to this layer rather than to the wizard of the mobile application.
 *
 * Calling the catalog as an object leaves its own gate unrun, and the old layer added nothing of its own,
 * so a product could be saved without the right to read the catalog it lives in. The checks below stand
 * over the ones the catalog makes inside its actions; not one of those is loosened.
 */
final class ProductWizardService
{
	/**
	 * A dictionary is cut short at this many items, the way the old layer cut it: a portal with more
	 * stores than a list can carry gets a shorter list rather than a slower answer.
	 */
	private const MAX_DICTIONARY_ITEMS = 500;

	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * Dictionaries of the wizard for one of its modes.
	 *
	 * The mode of the CRM is the only one the data of the CRM is read for: the old layer required the
	 * module of the CRM for both modes and answered its absence with a fatal error.
	 *
	 * @param string $wizardType one of {@see WizardType}, checked at the boundary of the request.
	 * @throws AccessDeniedException
	 * @throws RequestValidationException
	 */
	public function getConfig(string $wizardType): WizardConfigDto
	{
		$this->accessSupport->assertCatalogRead();

		$config = new WizardConfigDto();

		if ($wizardType === WizardType::STORE)
		{
			$config->stores = $this->listStores();
			$config->measures = self::listMeasures();
		}
		elseif ($wizardType === WizardType::CRM)
		{
			$config->measures = self::listMeasures();
			$config->taxes = self::getTaxes();
			$config->inventoryControl = self::getInventoryControl();
		}
		else
		{
			// The request already checks the mode against the same list, so this branch stands as a guard
			// for callers of the service rather than as a gate - and it refuses the way the layer does,
			// instead of falling out of the envelope as an internal error.
			throw new RequestValidationException([
				new Error(
					(string)Loc::getMessage(
						'CATALOGMOBILE_INFRASTRUCTURE_REST_SERVICE_PRODUCT_WIZARD_ERROR_UNKNOWN_TYPE',
					),
					'wizardType',
				),
			]);
		}

		$config->permissions = $this->getPermissions();

		return $config;
	}

	/**
	 * Creates a product out of the fields the wizard has collected.
	 *
	 * The saving itself belongs to the catalog and is left there whole, down to its own quirks: a price
	 * arrives as the pair `PRICE` and `CURRENCY` and is dropped without the right to edit prices, an empty
	 * code is made out of the name, a duplicate barcode stops the creation, and a unit of measure is
	 * substituted when none was named. What is added here is the right asked on the way in and the photos:
	 * the old layer never stored them on creation, because by the step of the photos the product already
	 * existed. Photos carry rights of their own, and a creation that names them is refused by those rights
	 * before it writes anything - see {@see assertPhotoSaveAllowed()}.
	 *
	 * @param array $fields fields as the wizard names them: upper case with underscores.
	 * @return BaseSku|int the saved trade offer, or its id alone when the offer could not be read back.
	 * @throws AccessDeniedException
	 * @throws RequestValidationException
	 */
	public function addProduct(array $fields): BaseSku|int
	{
		$this->accessSupport->assertCatalogRead();
		$this->accessSupport->assertProductAdd();

		$iblockId = (int)($fields['IBLOCK_ID'] ?? 0);
		if ($iblockId <= 0)
		{
			throw new RequiredFieldInRequestException('IBLOCK_ID');
		}

		$morePhoto = self::extractMorePhoto($fields);
		if ($morePhoto !== null)
		{
			$this->assertPhotoSaveAllowed($iblockId);
		}

		if (!empty($fields['BARCODE']))
		{
			self::assertBarcodeAvailable($fields['BARCODE']);
		}

		return self::finishSave(self::save(new SaveProductCommand($fields)), $iblockId, $morePhoto);
	}

	/**
	 * Changes a product the wizard has already saved.
	 *
	 * The price arrives here as `PRICES` by group rather than as a flat pair, a unit of measure is not
	 * substituted, the section is moved on the parent product, and an empty barcode erases the one that
	 * was there. All of that is the catalog, and none of it is rewritten.
	 *
	 * @param int $variationId id of the trade offer, not of the parent product.
	 * @return BaseSku|int the saved trade offer, or its id alone when the offer could not be read back.
	 * @throws AccessDeniedException
	 * @throws EntityNotFoundException
	 * @throws RequestValidationException
	 */
	public function updateProduct(int $variationId, array $fields): BaseSku|int
	{
		$this->accessSupport->assertCatalogRead();
		$this->accessSupport->assertProductEdit();

		// One read answers two questions at once - that the offer is there at all, and which product its
		// photos belong to. Saving never moves an offer to another product, so the parent read here still
		// holds after the save.
		$variation = self::loadVariation($variationId);
		if ($variation === null || !$this->canEditVariation($variation))
		{
			// An offer the caller may not change is answered as an offer that is not there. The catalog
			// refuses it too, but only once it has read the offer out, and its refusal reads differently
			// from a missing offer - by that difference alone a caller holding the right to change products
			// anywhere would walk the numbers of the products it may not touch.
			throw new EntityNotFoundException($variationId);
		}

		if (array_key_exists('BARCODE', $fields))
		{
			self::assertBarcodeAvailable($fields['BARCODE'], $variationId);
		}

		$morePhoto = self::extractMorePhoto($fields);

		// The block is taken from the offer rather than from the caller. The catalog cuts the block out of
		// the fields of a change but keeps saving the photos into the one it was handed, so a block named
		// on the way in would send the fields to one place and the photos to another - and the second save
		// fails after the first one has already been written. A change moves no offer anywhere, so the
		// block it already lives in is the only one its photos can belong to.
		$iblockId = self::getPhotoIblockId($variation);

		if ($morePhoto !== null && $iblockId <= 0)
		{
			// Refused before the save rather than after it: the photos are a save of their own, so a block
			// missing at that point would leave the fields written and the photos not.
			throw new RequiredFieldInRequestException('IBLOCK_ID');
		}

		$fields['IBLOCK_ID'] = $iblockId;

		return self::finishSave(
			self::saveChange(new SaveProductCommand($fields, $variationId), $variationId),
			$iblockId,
			$morePhoto,
			$variation->getParent()?->getId() ?? $variationId,
		);
	}

	/**
	 * Runs the saving command unless the preparation has left it nothing to write.
	 *
	 * The catalog turns a change of nothing down without a word, and the answer it gives then names no offer
	 * at all - which is how a change carrying only photos, or only an empty barcode on an offer that wore
	 * none, used to read as a save that failed. Nothing is written in either case, so the offer the request
	 * named is the one the photos are stored against and the one the answer is read back from.
	 *
	 * @throws RequestValidationException
	 */
	private static function saveChange(SaveProductCommand $command, int $variationId): int
	{
		return $command->hasFieldsToSave() ? self::save($command) : $variationId;
	}

	/**
	 * The photos are a save of their own and ask for more than the creation does: the right to change a
	 * product, and the right to change an element of the information block they are stored into. Both are
	 * asked before the product is written - a refusal after it would leave the product created while the
	 * request is answered as a failure.
	 *
	 * The right to the element is asked of the information block rather than of the element itself: the
	 * element the photos belong to does not exist yet. That is the level the catalog gates the creation by
	 * for the same reason, and a product of the wizard is created outside any section, so the element it
	 * becomes inherits exactly the rights asked about here.
	 *
	 * @throws AccessDeniedException
	 */
	private function assertPhotoSaveAllowed(int $iblockId): void
	{
		$this->accessSupport->assertProductEdit();

		if (!\CIBlockSectionRights::UserHasRightTo($iblockId, 0, 'element_edit'))
		{
			throw new AccessDeniedException();
		}
	}

	/**
	 * Runs the shared saving command and names the offer it stored.
	 *
	 * @throws RequestValidationException
	 */
	private static function save(SaveProductCommand $command): int
	{
		$result = $command->execute();
		if (!$result->isSuccess())
		{
			throw new RequestValidationException($result->getErrors());
		}

		$variationId = (int)($result->getData()['id'] ?? 0);
		if ($variationId <= 0)
		{
			// The catalog turns down some of its work without a word - a change of nothing, a repository
			// that did not start - and the old layer answered that with a success carrying no product.
			throw new RequestValidationException([
				new Error(
					(string)Loc::getMessage(
						'CATALOGMOBILE_INFRASTRUCTURE_REST_SERVICE_PRODUCT_WIZARD_ERROR_SAVE_FAILED',
					),
				),
			]);
		}

		return $variationId;
	}

	/**
	 * Stores the photos and reads the offer back.
	 *
	 * The photos are a save of their own, after the main one and outside any transaction - the way the old
	 * layer does it, and the way it stays: a common transaction would change the shared code the old layer
	 * runs on. Their refusal, however, is no longer swallowed.
	 *
	 * @param int|null $parentProductId parent already read by the caller, so that it is not read again
	 *
	 * @throws RequestValidationException
	 */
	private static function finishSave(
		int $variationId,
		int $iblockId,
		?array $morePhoto,
		?int $parentProductId = null,
	): BaseSku|int
	{
		if ($morePhoto !== null)
		{
			self::saveMorePhoto($variationId, $iblockId, $morePhoto, $parentProductId);
		}

		// Read back after the photos rather than before, so that the answer lists what is stored now.
		return self::loadVariation($variationId) ?? $variationId;
	}

	/**
	 * @throws RequestValidationException
	 */
	private static function saveMorePhoto(
		int $variationId,
		int $iblockId,
		array $imageValues,
		?int $parentProductId = null,
	): void
	{
		$controller = new ProductSelector();
		$controller->saveMorePhotoAction(
			$parentProductId ?? self::getParentProductId($variationId),
			$variationId,
			$iblockId,
			$imageValues,
		);

		// The action reports a refusal by an empty answer and reports a failed save by an answer of its own,
		// so the errors it collected are the only reliable sign of either.
		$errors = $controller->getErrors();
		if ($errors !== [])
		{
			throw new RequestValidationException($errors);
		}
	}

	/**
	 * Photos belong to the parent product. An offer with no parent stands for itself, the way a simple
	 * product does.
	 */
	private static function getParentProductId(int $variationId): int
	{
		return self::loadVariation($variationId)?->getParent()?->getId() ?? $variationId;
	}

	/**
	 * Photos are stored on the parent product, so the block they go to is the block of the parent. An offer
	 * standing for itself is its own parent here as well.
	 */
	private static function getPhotoIblockId(BaseSku $variation): int
	{
		return (int)($variation->getParent()?->getIblockId() ?? $variation->getIblockId());
	}

	/**
	 * A barcode is carried by one product of the catalog at a time, and the catalog stops a save that would
	 * repeat one. It says so by naming the product that already carries it - a product of any information
	 * block, read without a right over it being asked for. A caller allowed to add products to one block
	 * would then read the names of the products of every other block out of the refusals, one barcode at a
	 * time. The refusal is therefore given here, before the catalog is reached, and it names the barcode the
	 * caller sent and nothing else.
	 *
	 * @param int|null $ownVariationId offer being changed, whose own barcode is not a repeat of itself
	 *
	 * @throws RequestValidationException
	 */
	private static function assertBarcodeAvailable(mixed $barcode, ?int $ownVariationId = null): void
	{
		if (!is_scalar($barcode))
		{
			return;
		}

		$row = StoreBarcodeTable::getRow([
			'select' => ['PRODUCT_ID'],
			'filter' => ['=BARCODE' => (string)$barcode],
		]);
		if ($row === null || (int)$row['PRODUCT_ID'] === $ownVariationId)
		{
			return;
		}

		throw new RequestValidationException([
			new Error(
				(string)Loc::getMessage(
					'CATALOGMOBILE_INFRASTRUCTURE_REST_SERVICE_PRODUCT_WIZARD_ERROR_BARCODE_EXISTS',
				),
				'BARCODE',
			),
		]);
	}

	/**
	 * The right of the information block over the offer, asked of the product it belongs to - the element
	 * the catalog itself gates a change of an offer by. An offer standing for itself, the way a simple
	 * product does, is asked about directly.
	 */
	private function canEditVariation(BaseSku $variation): bool
	{
		$element = $variation->getParent() ?? $variation;

		return $this->accessSupport->canEditElement((int)$element->getIblockId(), (int)$element->getId());
	}

	/**
	 * The photos are handed over as the wizard collected them, and an absent key is not an empty one:
	 * an empty set of photos erases the photos of the product.
	 *
	 * @throws InvalidRequestFieldTypeException
	 */
	private static function extractMorePhoto(array &$fields): ?array
	{
		if (!array_key_exists('MORE_PHOTO', $fields))
		{
			return null;
		}

		$morePhoto = $fields['MORE_PHOTO'];
		unset($fields['MORE_PHOTO']);

		if (!is_array($morePhoto))
		{
			throw new InvalidRequestFieldTypeException('MORE_PHOTO', 'array');
		}

		return $morePhoto;
	}

	private static function loadVariation(int $variationId): ?BaseSku
	{
		return ServiceContainer::getRepositoryFacade()?->loadVariation($variationId);
	}

	/**
	 * Stores of the dictionary are the active ones the user is allowed to see. No right to a single store
	 * is an empty dictionary rather than a refusal: the step still opens, it just has nothing to offer.
	 */
	private function listStores(): DtoCollection
	{
		$collection = new DtoCollection(StoreDto::class);

		$allowedStoreIds = $this->accessSupport->getViewableStoreIds();
		if ($allowedStoreIds === [])
		{
			return $collection;
		}

		$filter = ['ACTIVE' => 'Y'];
		if ($allowedStoreIds !== null)
		{
			$filter['=ID'] = $allowedStoreIds;
		}

		$stores = \CCatalogStore::GetList(
			['SORT' => 'ASC'],
			$filter,
			false,
			['nTopCount' => self::MAX_DICTIONARY_ITEMS],
			['ID', 'TITLE', 'ADDRESS', 'IS_DEFAULT'],
		);
		while ($store = $stores->Fetch())
		{
			$dto = new StoreDto();

			$dto->id = (int)$store['ID'];
			// A store with no title of its own is known by its address, and that is what the user picks by.
			$dto->title = ($store['TITLE'] ?? '') === '' ? ($store['ADDRESS'] ?? null) : $store['TITLE'];
			$dto->isDefault = ($store['IS_DEFAULT'] ?? null) === 'Y';

			$collection->add($dto);
		}

		return $collection;
	}

	/**
	 * The units are common to the portal: neither a filter nor a right narrows them down.
	 */
	private static function listMeasures(): DtoCollection
	{
		$collection = new DtoCollection(MeasureDto::class);

		$measures = \CCatalogMeasure::getList(
			['CODE' => 'ASC'],
			[],
			false,
			['nTopCount' => self::MAX_DICTIONARY_ITEMS],
			['ID', 'CODE', 'SYMBOL_RUS', 'SYMBOL_INTL', 'IS_DEFAULT'],
		);
		while ($measure = $measures->Fetch())
		{
			$dto = new MeasureDto();

			$dto->id = (int)$measure['ID'];
			// The code is the value a product is saved with, not the id.
			$dto->code = (string)$measure['CODE'];
			$dto->name = $measure['SYMBOL_RUS'] ?? $measure['SYMBOL_INTL'];
			$dto->isDefault = ($measure['IS_DEFAULT'] ?? null) === 'Y';

			$collection->add($dto);
		}

		return $collection;
	}

	private static function getTaxes(): WizardTaxesDto
	{
		Loader::requireModule('crm');

		$dto = new WizardTaxesDto();

		$dto->isTaxMode = Container::getInstance()->getAccounting()->isTaxMode();
		$dto->vatRates = self::listVatRates();
		$dto->vatIncluded = ((new CatalogSettings())->get()->toArray()['defaultProductVatIncluded'] ?? 'N') === 'Y';
		$dto->defaultVatId = (int)(\CCrmTax::GetDefaultVatRateInfo()['ID'] ?? 0);

		return $dto;
	}

	private static function listVatRates(): DtoCollection
	{
		$collection = new DtoCollection(VatRateDto::class);

		foreach (\CCrmTax::GetVatRateInfos() as $rate)
		{
			$dto = new VatRateDto();

			$dto->id = (int)$rate['ID'];
			$dto->name = $rate['NAME'] ?? null;
			// A rate that excludes tax has no value of its own, and zero is how the wizard reads that.
			$dto->rate = (float)$rate['VALUE'];

			$collection->add($dto);
		}

		return $collection;
	}

	private static function getInventoryControl(): InventoryControlDto
	{
		$dto = new InventoryControlDto();

		$dto->isInventoryControlEnabled = State::isUsedInventoryManagement();
		$dto->isQuantityControlEnabled = Option::get('catalog', 'default_quantity_trace', 'N') === 'Y';

		return $dto;
	}

	private function getPermissions(): WizardPermissionsDto
	{
		$dto = new WizardPermissionsDto();

		$dto->canAddProduct = $this->accessSupport->canAddProduct();
		$dto->canEditProduct = $this->accessSupport->canEditProduct();
		$dto->canEditPrice = $this->accessSupport->canEditPrice();
		$dto->canViewPurchasePrice = $this->accessSupport->canViewPurchasePrice();
		$dto->canModifyStore = $this->accessSupport->canModifyStore();

		return $dto;
	}
}
