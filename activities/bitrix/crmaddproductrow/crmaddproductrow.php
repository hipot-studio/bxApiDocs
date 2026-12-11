<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm;
use Bitrix\Bizproc\Activity\Mixins\TargetDocumentResolverTrait;
use Bitrix\Catalog;
use Bitrix\Sale\Basket;
use Bitrix\Crm\Activity\Access\CatalogAccessChecker;
use Bitrix\Bizproc\Activity\Mixins\ChecksResolvedTargetAccessTrait;
use Bitrix\Main;
use Bitrix\Bizproc\FieldType;
use Bitrix\Crm\Integration\UI\EntitySelector\CatalogProductProvider;

class CBPCrmAddProductRow extends CBPActivity implements IBPConfigurableActivity
{
	use TargetDocumentResolverTrait;
	use ChecksResolvedTargetAccessTrait;

	private const RETURN_PARAM_PRODUCT_ROW_ID = 'ProductRowId';

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'ProductId' => null,
			'RowPriceAccount' => null,
			'RowQuantity' => 1,
			'RowDiscountRate' => null,
			self::RETURN_PARAM_PRODUCT_ROW_ID => null,
		];
	}

	protected function reInitialize()
	{
		parent::reInitialize();
		$this->{self::RETURN_PARAM_PRODUCT_ROW_ID} = null;
	}

	public function Execute()
	{
		$this->{self::RETURN_PARAM_PRODUCT_ROW_ID} = null;

		if (!CModule::IncludeModule('crm'))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$documentId = $this->resolveTargetDocumentId();

		if (!$this->canUpdateResolvedTarget($documentId))
		{
			$this->logResolvedTargetAccessDenied();

			return CBPActivityExecutionStatus::Closed;
		}

		[$entityTypeId, $entityId] = \CCrmBizProcHelper::resolveEntityId($documentId);

		if (
			$entityTypeId === \CCrmOwnerType::Order
			&& !Main\Loader::includeModule('sale')
			&& !Main\Loader::includeModule('catalog')
		)
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$id = $this->getProductId();
		$product = $this->getProduct($id);

		if (!$product)
		{
			if ($this->workflow->isDebug())
			{
				$this->writeDebugInfo($this->getDebugInfo(
					['ProductId' => $id],
					['ProductId' => self::getLegacyPropertiesMap($this->getDocumentType())['ProductId']]
				));
			}

			$this->WriteToTrackingService(GetMessage('CRM_APR_GET_PRODUCT_ERROR'), 0, CBPTrackingType::Error);

			return CBPActivityExecutionStatus::Closed;
		}

		$row = [
			'PRODUCT_ID' => $id,
			'QUANTITY' => (float)$this->RowQuantity,
			'PRODUCT_NAME' => $product['NAME'],
		];

		$discountRate = $this->RowDiscountRate;
		if (!CBPHelper::isEmptyValue($discountRate))
		{
			$row['DISCOUNT_TYPE_ID'] = Crm\Discount::PERCENTAGE;
			$row['DISCOUNT_RATE'] = (float)$discountRate;
		}

		$row['PRODUCT_NAME'] = $product['NAME'];
		$row['TAX_RATE'] = $product['VAT_RATE'];
		$row['TAX_INCLUDED'] = $product['VAT_INCLUDED'];
		$row['TYPE'] = (int)$product['TYPE'];

		$price = $this->RowPriceAccount;
		$isPriceGiven = !CBPHelper::isEmptyValue($price);
		if (!$isPriceGiven)
		{
			// Unlike the price given in the settings, the catalog price is already read including tax.
			$price = $product['PRICE'];
		}

		$this->calculatePrices($row, (float)$price, $isPriceGiven && CCrmTax::isVatMode());

		$entity = $documentId[1];
		$addResult = false;
		$productRowId = null;

		if ($entityTypeId === CCrmOwnerType::Deal)
		{
			$command = new Crm\V2\Public\Command\Item\ProductRow\AddCommand(
				Crm\V2\Public\EntityType::deal(),
				$entityId,
				$this->getDealRowFields($row),
				0,
			);
			$commandResult = $command
				->setScope(Crm\V2\Public\Command\Item\Scope::Automation)
				->withoutOwnerPermissionCheck()
				->run()
			;
			$addResult = $commandResult->isSuccess();

			if ($addResult)
			{
				$productRowId = (int)$commandResult
					->getData()[Crm\V2\Public\Command\Item\ProductRow\AddCommand::DATA_PRODUCT_ROW]
					->getId()
				;
			}
		}
		elseif (class_exists($entity) && method_exists($entity, 'addProductRows'))
		{
			$productRow = Crm\ProductRow::createFromArray($row);
			$addResult = $entity::addProductRows($documentId[2], [$productRow])->isSuccess();

			if ($addResult)
			{
				$productRowId = (int)$productRow->getId();
			}
		}
		elseif ($entityTypeId === CCrmOwnerType::Order)
		{
			$order = Crm\Order\Order::load($entityId);
			if ($order === null)
			{
				$this->writeToTrackingService(GetMessage('CRM_EMPTY_ORDER_ERROR'), 0, CBPTrackingType::Error);
				return CBPActivityExecutionStatus::Closed;
			}

			$basket = $order->getBasket();

			// The basket applies the tax itself according to the product settings, so it gets the price
			// in the product tax mode instead of the tax inclusive price stored in a product row.
			// Invariant: $price here is deliberately the value before convertToPriceIncludingTax(), and it
			// stays that way only because calculatePrices() takes it by value. Passing it by reference,
			// converting in Execute() or sending $row['PRICE'] here overprices the order line by exactly
			// the tax, and no automated test covers this branch. Manual run to reproduce after touching it:
			// a given price of 1000 makes an order line of 1000 without a discount, 900 with a 10% discount
			// and 0 with a 100% discount - the values this branch produced before the fix, to the kopeck.
			$result = Catalog\Product\Basket::addProductToBasket(
				$basket,
				[
					'LID' => $order->getSiteId(),
					'PRODUCT_ID' => $row['PRODUCT_ID'],
					'QUANTITY' => $row['QUANTITY'],
					'PRICE' => $this->applyDiscount($row, (float)$price),
					'CUSTOM_PRICE' => 'Y',
					'CURRENCY' => $order->getCurrency(),
				],
				[]
			);

			$basketItem = $result->getData()['BASKET_ITEM'] ?? null;

			if (
				$result->isSuccess()
				&& $basketItem !== null
			)
			{
				$singleStrategy = Basket\RefreshFactory::createSingle($basketItem->getBasketCode());
				$basket->refresh($singleStrategy);

				$addResult = $order->save()->isSuccess();

				if ($addResult)
				{
					$productRowId = (int)$basketItem->getId();
				}
			}
		}
		else
		{
			return CBPActivityExecutionStatus::Closed;
		}

		if ($this->workflow->isDebug())
		{
			$this->writeDebugInfo($this->getDebugInfo(
				[
					'ProductId' => $row['PRODUCT_ID'],
					'RowPriceAccount' => $price,
					'RowQuantity' => $row['QUANTITY'],
					'RowDiscountRate' => $row['DISCOUNT_RATE'],
				],
				self::getLegacyPropertiesMap($this->getDocumentType())
			));
		}

		if ($addResult && $productRowId > 0)
		{
			$this->{self::RETURN_PARAM_PRODUCT_ROW_ID} = $productRowId;
		}

		if (!$addResult)
		{
			$this->WriteToTrackingService(GetMessage('CRM_APR_ADD_ERROR'), 0, CBPTrackingType::Error);
		}

		return CBPActivityExecutionStatus::Closed;
	}

	private function getDealRowFields(array $row): array
	{
		$fieldsByColumn = [
			'PRODUCT_ID' => 'productId',
			'PRODUCT_NAME' => 'name',
			'QUANTITY' => 'quantity',
			'PRICE' => 'price',
			'DISCOUNT_SUM' => 'discount',
			'DISCOUNT_TYPE_ID' => 'discountTypeId',
			'DISCOUNT_RATE' => 'discountRate',
			'TAX_RATE' => 'taxRate',
			'TAX_INCLUDED' => 'taxIncluded',
		];

		$fields = [];
		foreach ($fieldsByColumn as $column => $field)
		{
			if (array_key_exists($column, $row))
			{
				$fields[$field] = $row[$column];
			}
		}

		return $fields;
	}

	private function getProductId(): int
	{
		$id = $this->ProductId;
		if (is_array($id))
		{
			$id = current(CBPHelper::MakeArrayFlat($id));
		}

		return (int)$id;
	}

	private function getProduct(int $id): ?array
	{
		$dbProduct = CCrmProduct::GetList(
			[],
			[
				'ID' => $id,
			],
			[
				'ID',
				'NAME',
				'TYPE',
				'PRICE',
				'VAT_ID',
				'VAT_INCLUDED',
			]
		);

		$product = $dbProduct->fetch();

		if ($product)
		{
			$product['VAT_RATE'] = null;

			if ($product['VAT_ID'])
			{
				$product['VAT_RATE'] = self::getVatRate($product['VAT_ID']);
			}

			return $product;
		}

		return null;
	}

	private function calculatePrices(array &$row, float $price, bool $convertToPriceIncludingTax): void
	{
		if ($convertToPriceIncludingTax)
		{
			$price = $this->convertToPriceIncludingTax($row, $price);
		}

		if (isset($row['DISCOUNT_RATE']) && (float)$row['DISCOUNT_RATE'] === 100.0)
		{
			$taxRate = (float)($row['TAX_RATE'] ?? 0);
			$row['DISCOUNT_SUM'] = Crm\Service\Accounting::calculatePriceExcludingTax($price, $taxRate);
		}

		$row['PRICE'] = $this->applyDiscount($row, $price);
	}

	private function convertToPriceIncludingTax(array $row, float $price): float
	{
		$taxRate = (float)($row['TAX_RATE'] ?? 0);

		if ($taxRate === 0.0 || ($row['TAX_INCLUDED'] ?? '') === 'Y')
		{
			return $price;
		}

		return Crm\Service\Accounting::calculatePriceIncludingTax($price, $taxRate);
	}

	private function applyDiscount(array $row, float $price): float
	{
		if (!isset($row['DISCOUNT_RATE']))
		{
			return $price;
		}

		return (float)Crm\Discount::calculatePrice($price, $row['DISCOUNT_RATE']);
	}

	public static function GetPropertiesDialog($documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters, $arWorkflowVariables, $arCurrentValues = null, $formName = '', $popupWindow = null, $siteId = '')
	{
		if (!CModule::IncludeModule('crm'))
		{
			return '';
		}

		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(__FILE__, [
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $arWorkflowTemplate,
			'workflowParameters' => $arWorkflowParameters,
			'workflowVariables' => $arWorkflowVariables,
			'currentValues' => $arCurrentValues,
			'formName' => $formName,
			'siteId' => $siteId,
		]);

		if (!CatalogAccessChecker::hasAccess())
		{
			$dialog->setRenderer(CatalogAccessChecker::getDialogRenderer());
		}
		else
		{
			$dialog->setMap(self::getLegacyPropertiesMap($documentType));
		}

		return $dialog;
	}

	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$map = self::getLegacyPropertiesMap($documentType);
		$map['ProductId']['Type'] = FieldType::ENTITYSELECTOR;
		$map['ProductId']['Settings'] = [
			'entity' => [
				'id' => CatalogProductProvider::ENTITY_ID,
				'dynamicLoad' => true,
				'dynamicSearch' => true,
			],
			'enableSearch' => true,
		];

		return $map;
	}

	private static function getLegacyPropertiesMap(array $documentType): array
	{
		$productSettings = [];
		if (Main\Loader::includeModule('iblock') && Main\Loader::includeModule('catalog'))
		{
			$productSettings = [
				'iblockId' => \Bitrix\Crm\Product\Catalog::getDefaultId(),
				'basePriceId' => \Bitrix\Crm\Product\Price::getBaseId(),
			];
		}

		return [
			'ProductId' => [
				'Name' => GetMessage('CRM_APR_PRODUCT_ID'),
				'FieldName' => 'product_id',
				'Type' => 'int',
				'Required' => true,
				'AllowSelection' => true,
				'Settings' => $productSettings
			],
			'RowPriceAccount' => [
				'Name' => GetMessage('CRM_APR_ROW_PRICE_ACCOUNT'),
				'FieldName' => 'row_price_account',
				'Type' => 'double',
				'AllowSelection' => true,
			],
			'RowQuantity' => [
				'Name' => GetMessage('CRM_APR_ROW_QUANTITY'),
				'FieldName' => 'row_quantity',
				'Type' => 'double',
				'Default' => 1,
				'AllowSelection' => true,
			],
			'RowDiscountRate' => [
				'Name' => GetMessage('CRM_APR_ROW_DISCOUNT_RATE'),
				'FieldName' => 'row_discount_rate',
				'Type' => 'double',
				'AllowSelection' => true,
			],
		];
	}

	private static function getVatRate(int $vatId): ?float
	{
		foreach (CCrmTax::GetVatRateInfos() as $vatRow)
		{
			if ($vatId === $vatRow['ID'])
			{
				return $vatRow['VALUE'];
			}
		}

		return null;
	}

	public static function GetPropertiesDialogValues($documentType, $activityName, &$arWorkflowTemplate, &$arWorkflowParameters, &$arWorkflowVariables, $arCurrentValues, &$errors)
	{
		if (!CatalogAccessChecker::hasAccess())
		{
			return false;
		}

		$errors = [];
		$properties = [];

		$documentService = CBPRuntime::GetRuntime(true)->getDocumentService();

		foreach (self::getLegacyPropertiesMap($documentType) as $key => $property)
		{
			$properties[$key] = $documentService->GetFieldInputValue(
				$documentType,
				$property,
				$property['FieldName'],
				$arCurrentValues,
				$errors
			);
		}

		if ($errors)
		{
			return false;
		}

		$errors = self::ValidateProperties($properties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));

		if ($errors)
		{
			return false;
		}

		$activity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$activity['Properties'] = $properties;

		return true;
	}
}
