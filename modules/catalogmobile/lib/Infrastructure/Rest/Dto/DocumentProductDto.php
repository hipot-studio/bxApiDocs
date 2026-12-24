<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping\DocumentProductMapper;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Product row of a document: one shape for a store document and for a realization alike.
 *
 * The row does not come from a table but from the domain assembly, hence the manual mapping.
 * No property carries a default value on purpose: an initialized property always reaches the answer,
 * and the answer must contain exactly the fields the caller asked for.
 */
#[MappedBy(DocumentProductMapper::class)]
class DocumentProductDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_TYPE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_TYPE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $type;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_DOCUMENT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_DOCUMENT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $documentId;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_DOCUMENT_TYPE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_DOCUMENT_TYPE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $documentType;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_BASKET_CODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_BASKET_CODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $basketCode;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_PRODUCT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_PRODUCT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public int $productId;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_DESKTOP_URL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_DESKTOP_URL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $desktopUrl;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_GALLERY_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_GALLERY_DESCRIPTION', phraseSrcFile: __FILE__))]
	public array $gallery;

	/** Untyped on purpose: the keys are file ids, and a list type would lose them. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_GALLERY_INFO_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_GALLERY_INFO_DESCRIPTION', phraseSrcFile: __FILE__))]
	public mixed $galleryInfo;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_PROPERTIES_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_PROPERTIES_DESCRIPTION', phraseSrcFile: __FILE__))]
	public array $properties;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_SECTIONS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_SECTIONS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public array $sections;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_BARCODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_BARCODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $barcode;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_OLD_BARCODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_OLD_BARCODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $oldBarcode;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_AMOUNT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_AMOUNT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $amount;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_PRICE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_PRICE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?PriceDto $price;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_MEASURE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_MEASURE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?MeasureDto $measure;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?StoreDto $storeFrom;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?StoreDto $storeTo;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $storeFromId;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $storeToId;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_AMOUNT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_AMOUNT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $storeFromAmount;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_AMOUNT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_AMOUNT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $storeToAmount;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_AVAILABLE_AMOUNT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_FROM_AVAILABLE_AMOUNT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $storeFromAvailableAmount;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_AVAILABLE_AMOUNT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_STORE_TO_AVAILABLE_AMOUNT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $storeToAvailableAmount;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_HAS_STORE_FROM_ACCESS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_HAS_STORE_FROM_ACCESS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $hasStoreFromAccess;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_HAS_STORE_TO_ACCESS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_HAS_STORE_TO_ACCESS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $hasStoreToAccess;

	/** Untyped on purpose: the tree carries property codes of the product as keys. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_SKU_TREE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_DOCUMENT_PRODUCT_SKU_TREE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public mixed $skuTree;
}
