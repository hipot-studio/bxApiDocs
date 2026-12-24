<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Fields the product wizard collects step by step.
 *
 * The wizard names them in upper case with underscores, and that contract belongs to the wizard, not to
 * this layer, so the renaming happens here, on the boundary. Keys the wizard does not know are dropped.
 */
class ProductFromWizardDto extends Dto
{
	/** Id of the variation the wizard has already saved. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $id;

	/** Id of the wizard session: the row of the document keeps the same id between the steps. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_WIZARD_UNIQID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_WIZARD_UNIQID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $wizardUniqid;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_BARCODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_BARCODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $barcode;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_AMOUNT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_AMOUNT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?float $amount;

	/** Always present, so that a row of the wizard always carries both prices. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_PURCHASING_PRICE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_PURCHASING_PRICE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public MoneyDto $purchasingPrice;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_BASE_PRICE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_BASE_PRICE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public MoneyDto $basePrice;

	/** Currency of the wizard wins over the currency of the document. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_DOCUMENT_CURRENCY_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_DOCUMENT_CURRENCY_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $documentCurrency;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_MEASURE_CODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_MEASURE_CODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $measureCode;

	/** The only section of the wizard, `{id, title}`. It is not checked against the database. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_SECTION_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_SECTION_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?array $section;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_STORE_FROM_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_STORE_FROM_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?StoreDto $storeFrom;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_STORE_TO_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_FROM_WIZARD_STORE_TO_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?StoreDto $storeTo;

	public static function fromWizardFields(array $fields): self
	{
		$converter = new Converter(
			Converter::KEYS
			| Converter::RECURSIVE
			| Converter::TO_CAMEL
			| Converter::LC_FIRST
		);
		$values = (array)$converter->process($fields);

		$dto = new self();

		$dto->id = self::toNullableInt($values['id'] ?? null);
		$dto->wizardUniqid = self::toNullableString($values['wizardUniqid'] ?? null);
		$dto->name = self::toNullableString($values['name'] ?? null);
		$dto->barcode = self::toNullableString($values['barcode'] ?? null);
		$dto->amount = isset($values['amount']) ? (float)$values['amount'] : null;
		$dto->purchasingPrice = self::toMoney($values['purchasingPrice'] ?? null);
		$dto->basePrice = self::toMoney($values['basePrice'] ?? null);
		$dto->documentCurrency = self::toNullableString($values['documentCurrency'] ?? null);
		$dto->measureCode = self::toNullableString($values['measureCode'] ?? null);
		$dto->section = self::toNullableArray($values['section'] ?? null);
		$dto->storeFrom = self::toStore($values['storeFrom'] ?? null);
		$dto->storeTo = self::toStore($values['storeTo'] ?? null);

		return $dto;
	}

	/**
	 * An empty sum with no currency of its own is not the same as an absent price: a price the wizard
	 * did not fill in is later expressed in the currency of the document.
	 */
	private static function toMoney(mixed $value): MoneyDto
	{
		$value = is_array($value) ? $value : [];

		$money = new MoneyDto();
		$money->amount = (float)($value['amount'] ?? 0);
		$money->currency = self::toNullableString($value['currency'] ?? null);

		return $money;
	}

	private static function toStore(mixed $value): ?StoreDto
	{
		if (!is_array($value))
		{
			return null;
		}

		$store = new StoreDto();
		$store->id = self::toNullableInt($value['id'] ?? null);
		$store->title = self::toNullableString($value['title'] ?? null);

		return $store;
	}

	private static function toNullableArray(mixed $value): ?array
	{
		return is_array($value) ? $value : null;
	}

	private static function toNullableInt(mixed $value): ?int
	{
		return $value === null || $value === '' ? null : (int)$value;
	}

	private static function toNullableString(mixed $value): ?string
	{
		return is_scalar($value) ? (string)$value : null;
	}
}
