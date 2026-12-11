<?php

use Bitrix\Catalog\ProductTable;
use Bitrix\Catalog\VatTable;
use Bitrix\Crm;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

class CAllCrmProductRow
{
	const CACHE_NAME = 'CRM_PRODUCT_ROW_CACHE';
	const TABLE_ALIAS = 'PR';
	const TAX_MODE = 1;
	const LD_TAX_MODE = 1;

	public const PRODUCT_ORDER_DELIVERY = 'OrderDelivery';
	public const PRODUCT_ORDER_DISCOUNT = 'OrderDiscount';

	protected static $LAST_ERROR = '';
	protected static $FIELD_INFOS = null;

	/**
	 * @deprecated
	 * @see Crm\Service\Accounting::calculatePriceIncludingTax
	 *
	 * @param $exclusivePrice
	 * @param $taxRate
	 * @return float
	 */
	public static function CalculateInclusivePrice($exclusivePrice, $taxRate)
	{
		return Crm\Service\Accounting::calculatePriceIncludingTax((float)$exclusivePrice, (float)$taxRate);
	}

	/**
	 * @deprecated
	 * @see Crm\Service\Accounting::calculatePriceExcludingTax
	 *
	 * @param $inclusivePrice
	 * @param $taxRate
	 * @return float
	 */
	public static function CalculateExclusivePrice($inclusivePrice, $taxRate)
	{
		return Crm\Service\Accounting::calculatePriceExcludingTax((float)$inclusivePrice, (float)$taxRate);
	}

	// CRUD -->
	public static function Add($arFields, $checkPerms = true, $regEvent = true)
	{
		global $DB;

		if (!self::CheckFields('ADD', $arFields, 0))
		{
			return false;
		}

		$ownerType = isset($arFields['OWNER_TYPE']) ? strval($arFields['OWNER_TYPE']) : '';
		$ownerID = isset($arFields['OWNER_ID']) ? intval($arFields['OWNER_ID']) : 0;

		if($ownerType !== '' && $ownerID > 0)
		{
			$accContext = self::PrepareAccountingContext($ownerType, $ownerID);
			if(isset($accContext['CURRENCY_ID']))
			{
				$arFields['CURRENCY_ID'] = $accContext['CURRENCY_ID'];
			}

			if(isset($accContext['EXCH_RATE']))
			{
				$arFields['EXCH_RATE'] = $accContext['EXCH_RATE'];
			}
		}

		// Calculation of Account Data
		if(isset($arFields['CURRENCY_ID']))
		{
			$accData = CCrmAccountingHelper::PrepareAccountingData(
				array(
					'CURRENCY_ID' => $arFields['CURRENCY_ID'],
					'SUM' => $arFields['PRICE'] ?? null,
					'EXCH_RATE' => $arFields['EXCH_RATE'] ?? null,
				)
			);

			if(is_array($accData))
			{
				$arFields['PRICE_ACCOUNT'] = $accData['ACCOUNT_SUM'];
			}
		}

		$productID = $arFields['PRODUCT_ID'] = isset($arFields['PRODUCT_ID']) ? intval($arFields['PRODUCT_ID']) : 0;
		$arFields['PRODUCT_NAME'] = $arFields['PRODUCT_NAME'] ?? '';
		if ($productID > 0
			&& $arFields['PRODUCT_NAME'] !== ''
			&& $arFields['PRODUCT_NAME'] === CCrmProduct::GetProductName($productID))
		{
			$arFields['PRODUCT_NAME'] = '';
		}

		$arFields['DISCOUNT_TYPE_ID'] = (int)($arFields['DISCOUNT_TYPE_ID'] ?? Crm\Discount::UNDEFINED);

		if (!Crm\Discount::isDefined($arFields['DISCOUNT_TYPE_ID']))
		{
			$arFields['DISCOUNT_TYPE_ID'] = Crm\Discount::PERCENTAGE;
		}

		switch ($arFields['DISCOUNT_TYPE_ID'])
		{
			case Crm\Discount::MONETARY:
				$arFields['DISCOUNT_SUM'] = (float)$arFields['DISCOUNT_SUM'];
				$arFields['DISCOUNT_RATE'] = Crm\Discount::calculateDiscountRate(
					($arFields['PRICE'] + $arFields['DISCOUNT_SUM']),
					$arFields['PRICE']
				);
				break;
			case Crm\Discount::PERCENTAGE:
				$arFields['DISCOUNT_RATE'] = (float)$arFields['DISCOUNT_RATE'];
				$arFields['DISCOUNT_SUM'] = Crm\Discount::calculateDiscountSum(
					$arFields['PRICE'],
					$arFields['DISCOUNT_RATE']
				);
				break;
			default:
				$arFields['DISCOUNT_RATE'] = 0.0;
				$arFields['DISCOUNT_SUM'] = 0.0;
				break;
		}

		$arFields['MEASURE_CODE'] = (int)($arFields['MEASURE_CODE'] ?? 0);
		$arFields['MEASURE_NAME'] = $arFields['MEASURE_NAME'] ?? '';

		$defaultMeasureInfo = Crm\Measure::getDefaultMeasure();

		if ($arFields['MEASURE_CODE'] <= 0)
		{
			if ($productID > 0)
			{
				$measureInfos = Crm\Measure::getProductMeasures($productID);
				if (isset($measureInfos[$productID]) && !empty($measureInfos[$productID]))
				{
					$measureInfo = $measureInfos[$productID][0];
					$arFields['MEASURE_CODE'] = $measureInfo['CODE'];
					$arFields['MEASURE_NAME'] = $measureInfo['SYMBOL'];
				}

			}
			if ($arFields['MEASURE_CODE'] <= 0 && $defaultMeasureInfo !== null)
			{
				$arFields['MEASURE_CODE'] = $defaultMeasureInfo['CODE'];
				$arFields['MEASURE_NAME'] = $defaultMeasureInfo['SYMBOL'];
			}
		}
		elseif ($arFields['MEASURE_NAME'] === '')
		{
			$measureInfo = Crm\Measure::getMeasureByCode($arFields['MEASURE_CODE']);
			if(is_array($measureInfo))
			{
				$arFields['MEASURE_NAME'] = $measureInfo['SYMBOL'];
			}
		}

		if (isset($arFields['TAX_RATE']))
		{
			$arFields['TAX_RATE'] = (float)$arFields['TAX_RATE'];
			$taxRateResult = Crm\ProductRow::checkTaxRate($arFields['TAX_RATE']);
			if (!$taxRateResult->isSuccess())
			{
				self::RegisterError(implode('; ', $taxRateResult->getErrorMessages()));

				return false;
			}
		}
		$arFields['TAX_INCLUDED'] = isset($arFields['TAX_INCLUDED']) && mb_strtoupper($arFields['TAX_INCLUDED']) === 'Y' ? 'Y' : 'N';
		$arFields['CUSTOMIZED'] = isset($arFields['CUSTOMIZED']) && mb_strtoupper($arFields['CUSTOMIZED']) === 'Y' ? 'Y' : 'N';

		$ID = $DB->Add(CCrmProductRow::TABLE_NAME, $arFields);
		if ($ID === false)
		{
			self::RegisterError('DB connection was lost');
		}
		else
		{
			$arFields['ID'] = $ID;

			// Update list of taxes
			self::UpdateTotalInfo($ownerType, $ownerID);

			self::SynchronizeOwner($ownerType, $ownerID);

			if ($regEvent)
			{
				self::RegisterAddEvent($ownerType, $ownerID, $arFields, $checkPerms);
			}
		}

		return $ID;
	}

	/**
	 * @deprecated
	 * @see Crm\ProductRowTable::update
	 *
	 * Careless usage of this method can cause awful data loss!
	 *
	 */
	public static function Update($ID, $arFields, $checkPerms = true, $regEvent = true)
	{
		global $DB;

		if (!self::CheckFields('UPDATE', $arFields, $ID))
		{
			return false;
		}

		$arParams = self::GetByID($ID);
		if (!is_array($arParams))
		{
			self::RegisterError("Could not find CrmProductRow '{$ID}'!");

			return false;
		}

		$ownerType = (isset($arFields['OWNER_TYPE']) ? strval($arFields['OWNER_TYPE']) : (isset($arParams['OWNER_TYPE']) ? strval($arParams['OWNER_TYPE']) : ''));
		$ownerID = (isset($arFields['OWNER_ID']) ? intval($arFields['OWNER_ID']) : (isset($arParams['OWNER_ID']) ? intval($arParams['OWNER_ID']) : 0));

		if ($ownerType !== '' && $ownerID > 0)
		{
			$accContext = self::PrepareAccountingContext($ownerType, $ownerID);
			if(isset($accContext['CURRENCY_ID']))
			{
				$arFields['CURRENCY_ID'] = $accContext['CURRENCY_ID'];
			}

			if(isset($accContext['EXCH_RATE']))
			{
				$arFields['EXCH_RATE'] = $accContext['EXCH_RATE'];
			}
		}

		// Calculation of Account Data
		if(isset($arFields['CURRENCY_ID']))
		{
			$accData = CCrmAccountingHelper::PrepareAccountingData(
				array(
					'CURRENCY_ID' => $arFields['CURRENCY_ID'],
					'SUM' => $arFields['PRICE'] ?? null,
					'EXCH_RATE' => $arFields['EXCH_RATE'] ?? null
				)
			);

			if(is_array($accData))
			{
				$arFields['PRICE_ACCOUNT'] = $accData['ACCOUNT_SUM'];
			}
		}

		if(isset($arFields['PRODUCT_ID']) && isset($arFields['PRODUCT_NAME']))
		{
			$arFields['PRODUCT_ID'] = (int)$arFields['PRODUCT_ID'];
			if($arFields['PRODUCT_ID'] > 0
				&& $arFields['PRODUCT_NAME'] !== ''
				&& $arFields['PRODUCT_NAME'] === CCrmProduct::GetProductName($arFields['PRODUCT_ID']))
			{
				$arFields['PRODUCT_NAME'] = '';
			}
		}

		if (!isset($arFields['PRICE']))
		{
			unset($arFields['DISCOUNT_TYPE_ID']);
			unset($arFields['DISCOUNT_SUM']);
			unset($arFields['DISCOUNT_RATE']);
		}
		else
		{
			$arFields['PRICE'] = (float)$arFields['PRICE'];

			$discountTypeID = (int)($arFields['DISCOUNT_TYPE_ID'] ?? Crm\Discount::UNDEFINED);

			if (!Crm\Discount::isDefined($discountTypeID))
			{
				$discountTypeID = (int)($arParams['DISCOUNT_TYPE_ID'] ?? Crm\Discount::UNDEFINED);
			}

			$arFields['DISCOUNT_TYPE_ID'] = $discountTypeID;

			switch ($arFields['DISCOUNT_TYPE_ID'])
			{
				case Crm\Discount::MONETARY:
					if (isset($arFields['DISCOUNT_SUM']))
					{
						$arFields['DISCOUNT_SUM'] = (float)$arFields['DISCOUNT_SUM'];
					}
					else
					{
						$arFields['DISCOUNT_SUM'] =
							isset($arParams['DISCOUNT_SUM'])
								? (float)$arParams['DISCOUNT_SUM']
								: 0.0
						;
					}
					$arFields['DISCOUNT_RATE'] = Crm\Discount::calculateDiscountRate(
						$arFields['PRICE'] + $arFields['DISCOUNT_SUM'],
						$arFields['PRICE']
					);
					break;
				case Crm\Discount::PERCENTAGE:
					if (isset($arFields['DISCOUNT_RATE']))
					{
						$arFields['DISCOUNT_RATE'] = (float)$arFields['DISCOUNT_RATE'];
					}
					else
					{
						$arFields['DISCOUNT_RATE'] =
							isset($arParams['DISCOUNT_RATE'])
								? (float)$arParams['DISCOUNT_RATE']
								: 0.0
						;
					}
					$arFields['DISCOUNT_SUM'] = Crm\Discount::calculateDiscountSum(
						$arFields['PRICE'],
						$arFields['DISCOUNT_RATE']
					);
					break;
				default:
					$arFields['DISCOUNT_RATE'] = 0.0;
					$arFields['DISCOUNT_SUM'] = 0.0;
					break;
			}
		}

		if(isset($arFields['MEASURE_CODE']))
		{
			$arFields['MEASURE_CODE'] = (int)$arFields['MEASURE_CODE'];
			$arFields['MEASURE_NAME'] = $arFields['MEASURE_NAME'] ?? '';

			if($arFields['MEASURE_CODE'] <= 0)
			{
				unset($arFields['MEASURE_CODE']);
				unset($arFields['MEASURE_NAME']);
			}
			elseif($arFields['MEASURE_NAME'] === '')
			{
				$measureInfo = Crm\Measure::getMeasureByCode($arFields['MEASURE_CODE']);
				if(is_array($measureInfo))
				{
					$arFields['MEASURE_NAME'] = $measureInfo['SYMBOL'];
				}
			}
		}
		else
		{
			unset($arFields['MEASURE_NAME']);
		}

		if (isset($arFields['TAX_RATE']))
		{
			$arFields['TAX_RATE'] = (float)$arFields['TAX_RATE'];
			$taxRateResult = Crm\ProductRow::checkTaxRate($arFields['TAX_RATE']);
			if (!$taxRateResult->isSuccess())
			{
				self::RegisterError(implode('; ', $taxRateResult->getErrorMessages()));

				return false;
			}
		}

		if($arFields['TAX_INCLUDED'])
		{
			$arFields['TAX_INCLUDED'] = mb_strtoupper($arFields['TAX_INCLUDED']) === 'Y' ? 'Y' : 'N';
		}

		if($arFields['CUSTOMIZED'])
		{
			$arFields['CUSTOMIZED'] = mb_strtoupper($arFields['CUSTOMIZED']) === 'Y' ? 'Y' : 'N';
		}

		$sUpdate = trim($DB->PrepareUpdate(CCrmProductRow::TABLE_NAME, $arFields));
		if (!empty($sUpdate))
		{
			$sQuery = 'UPDATE '.CCrmProductRow::TABLE_NAME.' SET '.$sUpdate.' WHERE ID = '.$ID;
			$DB->Query($sQuery, false, 'File: '.__FILE__.'<br/>Line: '.__LINE__);

			CCrmEntityHelper::RemoveCached(self::CACHE_NAME, $ID);
		}

		if(isset($ownerType[0]) && $ownerID > 0)
		{
			// Update list of taxes
			self::UpdateTotalInfo($ownerType, $ownerID);

			self::SynchronizeOwner($ownerType,$ownerID);

			if($regEvent)
			{
				self::RegisterUpdateEvent($ownerType, $ownerID, $arFields, $arParams, $checkPerms, $arFields['CURRENCY_ID'] ?? null);
			}
		}
		return true;
	}

	public static function Delete($ID, $checkPerms = true, $regEvent = true)
	{
		global $DB;

		$ID = intval($ID);
		$arParams = self::GetByID($ID);
		if(!is_array($arParams))
		{
			self::RegisterError("Could not find CrmProductRow($ID).");
			return false;
		}

		if(!$DB->Query('DELETE FROM '.CCrmProductRow::TABLE_NAME.' WHERE ID = '.$ID, true))
		{
			self::RegisterError("Could not delete CrmProductRow($ID).");
			return false;
		}

		Crm\Reservation\Internals\ProductRowReservationTable::deleteByRowId($ID);

		CCrmEntityHelper::RemoveCached(self::CACHE_NAME, $ID);
		if(isset($arParams['OWNER_TYPE']) && isset($arParams['OWNER_ID']))
		{
			// Update list of taxes
			self::UpdateTotalInfo($arParams['OWNER_TYPE'], $arParams['OWNER_ID']);

			self::SynchronizeOwner($arParams['OWNER_TYPE'], $arParams['OWNER_ID']);

			if($regEvent)
			{
				self::RegisterRemoveEvent($arParams['OWNER_TYPE'], $arParams['OWNER_ID'], $arParams, $checkPerms);
			}
		}

		return true;
	}
	// <-- CRUD

	// Service -->
	public static function GetFieldsInfo()
	{
		if(!self::$FIELD_INFOS)
		{
			self::$FIELD_INFOS = array(
				'ID' => array(
					'TYPE' => 'integer',
					'ATTRIBUTES' => array(CCrmFieldInfoAttr::ReadOnly)
				),
				'OWNER_ID' => array(
					'TYPE' => 'integer',
					'ATTRIBUTES' => array(CCrmFieldInfoAttr::Required, CCrmFieldInfoAttr::Immutable)
				),
				'OWNER_TYPE' => array(
					'TYPE' => 'string',
					'ATTRIBUTES' => array(CCrmFieldInfoAttr::Required, CCrmFieldInfoAttr::Immutable)
				),
				'PRODUCT_ID' => array(
					'TYPE' => 'integer',
					'ATTRIBUTES' => array(CCrmFieldInfoAttr::Required)
				),
				'PRODUCT_NAME' => array('TYPE' => 'string'),
				'PRICE' => array('TYPE' => 'double'),
				'PRICE_EXCLUSIVE' => array('TYPE' => 'double'),
				'PRICE_NETTO' => array('TYPE' => 'double'),
				'PRICE_BRUTTO' => array('TYPE' => 'double'),
				'QUANTITY' => array('TYPE' => 'double'),
				'DISCOUNT_TYPE_ID' => array('TYPE' => 'integer'),
				'DISCOUNT_RATE' => array('TYPE' => 'double'),
				'DISCOUNT_SUM' => array('TYPE' => 'double'),
				'TAX_RATE' => array('TYPE' => 'double'),
				'TAX_NAME' => array('TYPE' => 'string'),
				'TAX_INCLUDED' => array('TYPE' => 'char'),
				'CUSTOMIZED' => array('TYPE' => 'char'),
				'MEASURE_CODE' => array('TYPE' => 'integer'),
				'MEASURE_NAME' => array('TYPE' => 'string'),
				'SORT' => array('TYPE' => 'integer'),
				'TYPE' => array(
					'TYPE' => 'integer',
					'ATTRIBUTES' => array(CCrmFieldInfoAttr::ReadOnly)
				),
			);
		}

		return self::$FIELD_INFOS;
	}

	public static function GetFieldCaption($fieldName)
	{
		$result = GetMessage("CRM_PRODUCT_ROW_FIELD_{$fieldName}");
		return is_string($result) ? $result : '';
	}

	protected static function GetFields()
	{
		return [
			'ID' => ['FIELD' => 'PR.ID', 'TYPE' => 'int'],
			'OWNER_ID' => ['FIELD' => 'PR.OWNER_ID', 'TYPE' => 'int'],
			'OWNER_TYPE' => ['FIELD' => 'PR.OWNER_TYPE', 'TYPE' => 'string'],
			'PRODUCT_ID' => ['FIELD' => 'PR.PRODUCT_ID', 'TYPE' => 'int'],
			'PRODUCT_NAME' => ['FIELD' => 'PR.PRODUCT_NAME', 'TYPE' => 'string'],
			'ORIGINAL_PRODUCT_NAME' => ['FIELD' => 'E.NAME', 'TYPE' => 'string', 'FROM' => 'LEFT OUTER JOIN b_iblock_element E ON PR.PRODUCT_ID = E.ID'],
			'PRODUCT_DESCRIPTION' => ['FIELD' => 'E.DETAIL_TEXT', 'TYPE' => 'string', 'FROM' => 'LEFT OUTER JOIN b_iblock_element E ON PR.PRODUCT_ID = E.ID'],
			'PRICE' => ['FIELD' => 'PR.PRICE', 'TYPE' => 'double'],
			'PRICE_EXCLUSIVE' => ['FIELD' => 'PR.PRICE_EXCLUSIVE', 'TYPE' => 'double'],
			'PRICE_NETTO' => ['FIELD' => 'PR.PRICE_NETTO', 'TYPE' => 'double'],
			'PRICE_BRUTTO' => ['FIELD' => 'PR.PRICE_BRUTTO', 'TYPE' => 'double'],
			'PRICE_ACCOUNT' => ['FIELD' => 'PR.PRICE_ACCOUNT', 'TYPE' => 'double'],
			'QUANTITY' => ['FIELD' => 'PR.QUANTITY', 'TYPE' => 'double'],
			'DISCOUNT_TYPE_ID' => ['FIELD' => 'PR.DISCOUNT_TYPE_ID', 'TYPE' => 'int'],
			'DISCOUNT_RATE' => ['FIELD' => 'PR.DISCOUNT_RATE', 'TYPE' => 'double'],
			'DISCOUNT_SUM' => ['FIELD' => 'PR.DISCOUNT_SUM', 'TYPE' => 'double'],
			'TAX_RATE' => ['FIELD' => 'PR.TAX_RATE', 'TYPE' => 'double'],
			'TAX_NAME' => ['FIELD' => 'PR.TAX_NAME', 'TYPE' => 'string'],
			'TAX_INCLUDED' => ['FIELD' => 'PR.TAX_INCLUDED', 'TYPE' => 'char'],
			'CUSTOMIZED' => ['FIELD' => 'PR.CUSTOMIZED', 'TYPE' => 'char'],
			'MEASURE_CODE' => ['FIELD' => 'PR.MEASURE_CODE', 'TYPE' => 'int'],
			'MEASURE_NAME' => ['FIELD' => 'PR.MEASURE_NAME', 'TYPE' => 'string'],
			'SORT' => ['FIELD' => 'PR.SORT', 'TYPE' => 'int'],
			'XML_ID' => ['FIELD' => 'PR.XML_ID', 'TYPE' => 'string'],
			'TYPE' => ['FIELD' => 'PR.TYPE', 'TYPE' => 'int'],
		];
	}

	protected static function GetExtendedFields()
	{
		return array(
			'PRODUCT_NAME' => array(
				'FIELD' => 'CASE WHEN PR.PRODUCT_NAME IS NOT NULL AND '.
					'PR.PRODUCT_NAME != \'\' THEN PR.PRODUCT_NAME ELSE E.NAME END',
				'TYPE' => 'string',
				'FROM' => 'LEFT OUTER JOIN b_iblock_element E ON PR.PRODUCT_ID = E.ID'
			)
		);
	}

	public static function GetProductTypeName(string $type): ?string
	{
		if ($type == self::PRODUCT_ORDER_DISCOUNT)
		{
			return GetMessage('CRM_PRODUCT_ROW_DISCOUNT');
		}
		elseif ($type == self::PRODUCT_ORDER_DELIVERY)
		{
			return GetMessage('CRM_PRODUCT_ROW_DELIVERY');
		}
		return null;
	}

	//Check fields before ADD and UPDATE.
	private static function CheckFields($sAction, &$arFields, $ID)
	{
		if($sAction == 'ADD')
		{
			if (!isset($arFields['OWNER_ID']))
			{
				self::RegisterError('Could not find Owner ID.');
				return false;
			}

			if (!isset($arFields['OWNER_TYPE']))
			{
				self::RegisterError('Could not find Owner Type.');
				return false;
			}

			if (!isset($arFields['PRODUCT_ID']))
			{
				self::RegisterError('Could not find Product ID.');
				return false;
			}

			if (!isset($arFields['PRICE']))
			{
				self::RegisterError('Could not find Price.');
				return false;
			}

			if (!isset($arFields['QUANTITY']))
			{
				self::RegisterError('Could not find Quantity.');
				return false;
			}

			$discountTypeID = isset($arFields['DISCOUNT_TYPE_ID'])
				&& Crm\Discount::isDefined($arFields['DISCOUNT_TYPE_ID'])
				? intval($arFields['DISCOUNT_TYPE_ID']) : Crm\Discount::UNDEFINED;

			if($discountTypeID !== Crm\Discount::UNDEFINED
				&& !Crm\Discount::isDefined($discountTypeID))
			{
				self::RegisterError("Discount type ID (DISCOUNT_TYPE_ID) '{$discountTypeID}' is not supported in current context.");
			}
			else if($discountTypeID === Crm\Discount::MONETARY && !isset($arFields['DISCOUNT_SUM']))
			{
				self::RegisterError("Discount Sum (DISCOUNT_SUM) is required if Monetary Discount Type (DISCOUNT_TYPE_ID) is defined.");
			}
			else if($discountTypeID === Crm\Discount::PERCENTAGE && !isset($arFields['DISCOUNT_RATE']))
			{
				self::RegisterError("Discount Rate (DISCOUNT_RATE) is required if Percentage Discount Type (DISCOUNT_TYPE_ID) is defined.");
			}
		}
		else//if($sAction == 'UPDATE')
		{
			if(!self::Exists($ID))
			{
				self::RegisterError("Could not find Product Row($ID).");
				return false;
			}
		}

		return true;
	}

	public static function ResolveOwnerTypeName($ownerType)
	{
		if (!is_string($ownerType))
		{
			return '';
		}

		$ownerType = mb_strtoupper($ownerType);
		$result = '';
		switch ($ownerType)
		{
			case CCrmOwnerTypeAbbr::Deal:
			case CCrmOwnerTypeAbbr::Order:
			case CCrmOwnerTypeAbbr::Quote:
			case CCrmOwnerTypeAbbr::Lead:
			case CCrmOwnerTypeAbbr::Invoice:
			case CCrmOwnerTypeAbbr::SmartInvoice:
				$result = CCrmOwnerTypeAbbr::ResolveName($ownerType);
				break;
		}

		if (empty($result) && CCrmOwnerTypeAbbr::isDynamicTypeAbbreviation($ownerType))
		{
			$result = CCrmOwnerTypeAbbr::ResolveName($ownerType);
		}

		return $result;
	}

	/**
	 * Synchronize owner fields if required.
	 * For example, update Deal OPPORTUNITY field according to totals of the product rows.
	 * @param string $ownerType Owner Type Character ('D' - Deal, 'L' - Lead, 'Q' - Quote).
	 * @param int $ownerID Owner ID.
	 * @param bool $checkPerms Check Permission Flag.
	 * @param array $totalInfo Reserveds parameter.
	 */
	protected static function SynchronizeOwner($ownerType, $ownerID, $checkPerms = true, $totalInfo = array())
	{
		$ownerType = mb_strtoupper(strval($ownerType));
		$ownerID = intval($ownerID);

		if($ownerType === CCrmOwnerTypeAbbr::Deal)
		{
			CCrmDeal::SynchronizeProductRows($ownerID, $checkPerms);
		}
		elseif($ownerType === CCrmOwnerTypeAbbr::Quote)
		{
			CCrmQuote::SynchronizeProductRows($ownerID, $checkPerms);
		}
		elseif($ownerType === CCrmOwnerTypeAbbr::Lead)
		{
			CCrmLead::SynchronizeProductRows($ownerID, $checkPerms);
		}
	}

	protected static function RegisterError($msg)
	{
		global $APPLICATION;
		$APPLICATION->ThrowException(new CAdminException(array(array('text' => $msg))));
		self::$LAST_ERROR = $msg;
	}
	// <-- Service

	// Contract -->
	public static function GetList($arOrder = array(), $arFilter = array(), $arGroupBy = false, $arNavStartParams = false, $arSelectFields = array(), $arOptions = array())
	{
		$fields = self::GetFields();
		if (is_array($arOptions) && isset($arOptions['EXTENDED_FIELDS']))
		{
			if ($arOptions['EXTENDED_FIELDS'] === 'Y' || $arOptions['EXTENDED_FIELDS'] === true)
			{
				$fields = array_replace($fields, self::GetExtendedFields());
			}
		}
		$lb = new CCrmEntityListBuilder(
			CCrmProductRow::DB_TYPE,
			CCrmProductRow::TABLE_NAME,
			self::TABLE_ALIAS,
			$fields,
			'',
			'',
			array()
		);

		return $lb->Prepare($arOrder, $arFilter, $arGroupBy, $arNavStartParams, $arSelectFields, $arOptions);
	}

	public static function GetRowQuantity($ownerType, $ownerID)
	{
		$ownerType = strval($ownerType);
		$ownerID = intval($ownerID);

		return $ownerType !== '' && $ownerID > 0
			? self::GetList(array(), array('OWNER_TYPE' => $ownerType, 'OWNER_ID' => $ownerID), array())
			: 0;
	}

	public static function LoadRows($ownerType, $ownerID, $assoc = false)
	{
		$ownerType = strval($ownerType);
		$filter = array();

		if(isset($ownerType[0]))
		{
			$filter['OWNER_TYPE'] = $ownerType;
		}

		if(is_array($ownerID))
		{
			if(count($ownerID) > 0)
			{
				$filter['@OWNER_ID'] = $ownerID;
			}
		}
		else
		{
			$ownerID = (int)$ownerID;
			if($ownerID > 0)
			{
				$filter['OWNER_ID'] = $ownerID;
			}
		}

		$quantityPrecision = Crm\Service\Accounting::getQuantityPrecision();

		$measurelessProductIDs = array();
		$dbRes = self::GetList(array('SORT' => 'ASC', 'ID'=>'ASC'), $filter);
		$results = array();
		while($ary = $dbRes->Fetch())
		{
			$ary['PRODUCT_ID'] = (int)($ary['PRODUCT_ID'] ?? 0);
			$productID = $ary['PRODUCT_ID'];

			$ary['QUANTITY'] = Crm\Service\Accounting::round((float)($ary['QUANTITY'] ?? 0.0), $quantityPrecision);
			$ary['PRICE'] = (float)($ary['PRICE'] ?? 0.0);
			$ary['PRICE_EXCLUSIVE'] = (float)($ary['PRICE_EXCLUSIVE'] ?? 0.0);
			$ary['PRICE_NETTO'] = (float)($ary['PRICE_NETTO'] ?? 0.0);
			$ary['PRICE_BRUTTO'] = (float)($ary['PRICE_BRUTTO'] ?? 0.0);

			$ary['DISCOUNT_TYPE_ID'] = (int)($ary['DISCOUNT_TYPE_ID'] ?? Crm\Discount::UNDEFINED);
			$ary['DISCOUNT_RATE'] = (float)($ary['DISCOUNT_RATE'] ?? 0.0);
			$ary['DISCOUNT_SUM'] = (float)($ary['DISCOUNT_SUM'] ?? 0.0);

			$ary['TAX_RATE'] = isset($ary['TAX_RATE']) ? (float)$ary['TAX_RATE'] : null;
			$ary['TAX_NAME'] = $ary['TAX_NAME'] ?? '';
			$ary['TAX_INCLUDED'] = $ary['TAX_INCLUDED'] ?? 'N';
			$ary['CUSTOMIZED'] = $ary['CUSTOMIZED'] ?? 'N';

			$ary['SORT'] = (int)($ary['SORT'] ?? 0);

			$ary['MEASURE_CODE'] = (int)($ary['MEASURE_CODE'] ?? 0);
			$ary['MEASURE_NAME'] = $ary['MEASURE_NAME'] ?? '';

			$ary['TYPE'] = (int)($ary['TYPE'] ?? Crm\ProductType::TYPE_PRODUCT);

			if ($productID > 0 && $ary['MEASURE_CODE'] <= 0)
			{
				if (!in_array($productID, $measurelessProductIDs, true))
				{
					$measurelessProductIDs[] = $productID;
				}
			}

			if(!isset($ary['PRODUCT_NAME']) || $ary['PRODUCT_NAME'] === '')
			{
				if($ary['PRODUCT_ID'] > 0 && isset($ary['ORIGINAL_PRODUCT_NAME']))
				{
					$ary['PRODUCT_NAME'] = $ary['ORIGINAL_PRODUCT_NAME'];
				}
				elseif(!isset($ary['PRODUCT_NAME']))
				{
					$ary['PRODUCT_NAME'] = '';
				}
			}

			if($assoc)
			{
				$results[(int)$ary['ID']] = $ary;
			}
			else
			{
				$results[] = $ary;
			}
		}

		$results = Crm\Service\Sale\Reservation\ReservationService::getInstance()->fillCrmReserves($results);

		if(!empty($measurelessProductIDs))
		{
			$defaultMeasureInfo = Crm\Measure::getDefaultMeasure();
			$measureInfos = Crm\Measure::getProductMeasures($measurelessProductIDs);
			foreach($results as &$result)
			{
				if($result['MEASURE_CODE'] > 0)
				{
					continue;
				}

				$productID = $result['PRODUCT_ID'];
				if(!empty($measureInfos[$productID]))
				{
					$measureInfo = $measureInfos[$productID][0];
					$result['MEASURE_CODE'] = $measureInfo['CODE'];
					$result['MEASURE_NAME'] = $measureInfo['SYMBOL'];
				}
				elseif($defaultMeasureInfo !== null)
				{
					$result['MEASURE_CODE'] = $defaultMeasureInfo['CODE'];
					$result['MEASURE_NAME'] = $defaultMeasureInfo['SYMBOL'];
				}
			}
			unset($result);
		}

		return $results;
	}

	public static function SaveRows(
		$ownerType,
		$ownerID,
		$arRows,
		$accountContext = null,
		$checkPerms = true,
		$regEvent = true,
		$syncOwner = true,
		$totalInfo = []
	)
	{
		$ownerType = strval($ownerType);
		$ownerID = intval($ownerID);

		if(!isset($ownerType[0]) || $ownerID <= 0 || !is_array($arRows))
		{
			self::RegisterError('Invalid arguments are supplied.');
			return false;
		}

		if (!is_array($totalInfo))
			$totalInfo = array();

		$owner = null;
		if (!is_array($accountContext))
		{
			if($ownerType === CCrmOwnerTypeAbbr::Deal)
			{
				$dbResult = CCrmDeal::GetListEx(
					array(),
					array('=ID' => $ownerID, 'CHECK_PERMISSIONS' => 'N'),
					false,
					false,
					array('ID', 'CURRENCY_ID', 'EXCH_RATE')
				);
				if(is_object($dbResult))
				{
					$owner = $dbResult->Fetch();
				}
			}
			elseif($ownerType === CCrmOwnerTypeAbbr::Lead)
			{
				$dbResult = CCrmLead::GetListEx(
					array(),
					array('=ID' => $ownerID, 'CHECK_PERMISSIONS' => 'N'),
					false,
					false,
					array('ID', 'CURRENCY_ID', 'EXCH_RATE')
				);
				if(is_object($dbResult))
				{
					$owner = $dbResult->Fetch();
				}
			}
			elseif($ownerType === CCrmOwnerTypeAbbr::Quote)
			{
				$dbResult = CCrmQuote::GetList(
					array(),
					array('=ID' => $ownerID, 'CHECK_PERMISSIONS' => 'N'),
					false,
					false,
					array('ID', 'CURRENCY_ID', 'EXCH_RATE')
				);
				if(is_object($dbResult))
				{
					$owner = $dbResult->Fetch();
				}
			}
		}

		// Preparing accounting context -->
		if(!is_array($accountContext))
		{
			$accountContext = array();

			if(is_array($owner))
			{
				if(isset($owner['CURRENCY_ID']))
				{
					$accountContext['CURRENCY_ID'] = $owner['CURRENCY_ID'];
				}

				if(isset($owner['EXCH_RATE']))
				{
					$accountContext['EXCH_RATE'] = $owner['EXCH_RATE'];
				}
			}
		}

		$currencyID = $accountContext['CURRENCY_ID'] ?? CCrmCurrency::GetBaseCurrencyID();

		$exchRate = $accountContext['EXCH_RATE'] ?? null;
		// <-- Preparing accounting context

		$productIDs = array();
		$products = array();
		foreach($arRows as &$arRow)
		{
			$productID = (int)($arRow['PRODUCT_ID'] ?? 0);
			if($productID > 0 && !in_array($productID, $productIDs, true))
			{
				$productIDs[] = $productID;
			}
		}
		unset($arRow);

		if(!empty($productIDs))
		{
			$dbProduct = CCrmProduct::GetList(
				array(),
				array('ID' => $productIDs),
				array('ID', 'NAME', 'XML_ID')
			);
			if(is_object($dbProduct))
			{
				while($product = $dbProduct->Fetch())
				{
					$product['ID'] = (int)$product['ID'];
					$products[$product['ID']] = $product;
				}
			}
		}

		$measurelessProductIDs = array();
		$arSafeRows = array();
		foreach($arRows as &$arRow)
		{
			$rowID = (int)($arRow['ID'] ?? 0);
			$arRow['PRODUCT_ID'] = (int)($arRow['PRODUCT_ID'] ?? 0);
			$productID = $arRow['PRODUCT_ID'];
			$arRow['PRODUCT_NAME'] = (string)($arRow['PRODUCT_NAME'] ?? '');
			$productName = $arRow['PRODUCT_NAME'];
			$arRow['MEASURE_CODE'] = (int)($arRow['MEASURE_CODE'] ?? 0);
			$arRow['MEASURE_NAME'] = (string)($arRow['MEASURE_NAME'] ?? '');
			$arRow['CUSTOMIZED'] = isset($arRow['CUSTOMIZED']) && mb_strtoupper($arRow['CUSTOMIZED']) === 'Y' ? 'Y' : 'N';
			$arRow['SORT'] = (int)($arRow['SORT'] ?? 0);

			$prices = static::preparePrices($arRow, $currencyID, $exchRate);
			if (false === $prices)
			{
				return false;
			}

			$taxRateResult = Crm\ProductRow::checkTaxRate($prices['TAX_RATE'] ?? null);
			if (!$taxRateResult->isSuccess())
			{
				self::RegisterError(implode('; ', $taxRateResult->getErrorMessages()));

				return false;
			}

			$measureCode = $arRow['MEASURE_CODE'];
			if($productID > 0 && $measureCode <= 0)
			{
				if(!in_array($productID, $measurelessProductIDs, true))
				{
					$measurelessProductIDs[] = $productID;
				}
			}

			$safeRow = [
				'ID' => $rowID,
				'OWNER_TYPE' => $ownerType,
				'OWNER_ID' => $ownerID,
				'PRODUCT_ID' => $productID,
				'PRODUCT_NAME' => $productName,

				'PRICE' => $prices['PRICE'],
				'PRICE_EXCLUSIVE' => $prices['PRICE_EXCLUSIVE'],
				'PRICE_NETTO' => $prices['PRICE_NETTO'],
				'PRICE_BRUTTO' => $prices['PRICE_BRUTTO'],
				'QUANTITY'=> $prices['QUANTITY'],
				'DISCOUNT_TYPE_ID' => $prices['DISCOUNT_TYPE_ID'],
				'DISCOUNT_SUM' => $prices['DISCOUNT_SUM'],
				'DISCOUNT_RATE' => $prices['DISCOUNT_RATE'],
				'TAX_RATE' => $prices['TAX_RATE'],
				'TAX_NAME' => $arRow['TAX_NAME'] ?? '',
				'TAX_INCLUDED' => $prices['TAX_INCLUDED'],

				'MEASURE_CODE' => $measureCode,
				'MEASURE_NAME' => $arRow['MEASURE_NAME'],
				'CUSTOMIZED' => 'Y', //Is always enabled for disable requests to product catalog
				'SORT' => $arRow['SORT'],

				'TYPE' => (int)($arRow['TYPE'] ?? Crm\ProductType::TYPE_PRODUCT),
			];

			if(isset($arRow['XML_ID']))
			{
				$safeRow['XML_ID'] = $arRow['XML_ID'];
			}

			if(isset($prices['PRICE_ACCOUNT']))
			{
				$safeRow['PRICE_ACCOUNT'] = $prices['PRICE_ACCOUNT'];
			}

			$safeRow = self::normalizeTaxName($safeRow);

			$safeRow['ORIGINAL_ROW'] = $arRow;
			$arSafeRows[] = &$safeRow;
			unset($safeRow);
		}
		unset($arRow);

		if(!empty($measurelessProductIDs))
		{
			$defaultMeasureInfo = Crm\Measure::getDefaultMeasure();
			$measureInfos = Crm\Measure::getProductMeasures($measurelessProductIDs);
			foreach($arSafeRows as &$safeRow)
			{
				if($safeRow['MEASURE_CODE'] > 0)
				{
					continue;
				}

				$productID = $safeRow['PRODUCT_ID'];
				if(isset($measureInfos[$productID]) && !empty($measureInfos[$productID]))
				{
					$measureInfo = $measureInfos[$productID][0];
					$safeRow['MEASURE_CODE'] = $measureInfo['CODE'];
					$safeRow['MEASURE_NAME'] = $measureInfo['SYMBOL'] ?? '';
				}
				elseif($defaultMeasureInfo !== null)
				{
					$safeRow['MEASURE_CODE'] = $defaultMeasureInfo['CODE'];
					$safeRow['MEASURE_NAME'] = $defaultMeasureInfo['SYMBOL'] ?? '';
				}

				if(!isset($safeRow['MEASURE_NAME']) || $safeRow['MEASURE_NAME'] === '')
				{
					$safeRow['MEASURE_NAME'] = '-';
				}
			}
			unset($safeRow);
		}

		$arPresentRows = self::LoadRows($ownerType, $ownerID, true);

		// Registering events -->
		if($regEvent)
		{
			$arRowIDs = array();
			foreach($arRows as &$arRow)
			{
				if(isset($arRow['ID']))
				{
					$arRowIDs[] = intval($arRow['ID']);
				}

				$rowID = isset($arRow['ID']) ? intval($arRow['ID']) : 0;
				if($rowID <= 0)
				{
					// Row was added
					self::RegisterAddEvent($ownerType, $ownerID, $arRow, $checkPerms);
					continue;
				}

				$arPresentRow = $arPresentRows[$rowID] ?? null;
				if($arPresentRow)
				{
					// Row was modified
					self::RegisterUpdateEvent($ownerType, $ownerID, $arRow, $arPresentRow, $checkPerms, $currencyID);
				}
			}
			unset($arRow);

			foreach($arPresentRows as $rowID => &$arPresentRow)
			{
				if(!in_array($rowID, $arRowIDs, true))
				{
					// Product  was removed
					self::RegisterRemoveEvent($ownerType, $ownerID, $arPresentRow, $checkPerms);
				}
			}
		}
		// <-- Registering events

		$result = CCrmProductRow::DoSaveRows($ownerType, $ownerID, $arSafeRows);

		// Update list of taxes
		if (!isset($totalInfo['CURRENCY_ID']))
			$totalInfo['CURRENCY_ID'] = $currencyID;
		self::UpdateTotalInfo($ownerType, $ownerID, $totalInfo);

		// Disable sum synchronization if product rows are empty
		if($result && $syncOwner && (count($arPresentRows) > 0 || count($arSafeRows) > 0))
		{
			self::SynchronizeOwner($ownerType, $ownerID, $checkPerms, $totalInfo);
		}
		return $result;
	}

	private static function normalizeTaxName(array $row): array
	{
		$row['TAX_NAME'] = (string)($row['TAX_NAME'] ?? '');
		if ($row['TAX_NAME'] !== '')
		{
			return $row;
		}

		if (!Loader::includeModule('catalog'))
		{
			return $row;
		}

		$taxRate = $row['TAX_RATE'];
		$productId = (int)($row['PRODUCT_ID'] ?? 0);

		if ($productId > 0)
		{
			$catalogProductVat = ProductTable::getRow([
				'select' => [
					'RATE' => 'VAT.RATE',
					'NAME' => 'VAT.NAME',
				],
				'filter' => ['=ID' => $productId],
				'cache' => [
					'ttl' => 86400,
					'cache_joins' => true,
				],
				'runtime' => [
					new Reference(
						'VAT',
						VatTable::class,
						Join::on('this.VAT_ID', 'ref.ID')
					),
				],
			]);

			if ($catalogProductVat)
			{
				$catalogVatRate = $catalogProductVat['RATE'] !== null
					? (float)$catalogProductVat['RATE']
					: null;

				if ($catalogVatRate === $taxRate)
				{
					$row['TAX_NAME'] = (string)($catalogProductVat['NAME'] ?? '');

					return $row;
				}
			}
		}

		$filter = ['=ACTIVE' => 'Y'];
		if ($taxRate === null)
		{
			$filter['=EXCLUDE_VAT'] = 'Y';
		}
		else
		{
			$filter['=EXCLUDE_VAT'] = 'N';
			$filter['=RATE'] = (float)$taxRate;
		}

		$vat = VatTable::getRow([
			'select' => ['ID', 'NAME'],
			'filter' => $filter,
			'order' => [
				'SORT' => 'ASC',
				'ID' => 'ASC',
			],
			'cache' => ['ttl' => 86400],
		]);

		if ($vat)
		{
			$row['TAX_NAME'] = (string)($vat['NAME'] ?? '');
		}

		return $row;
	}

	/**
	 * @deprecated
	 * @see Crm\Service\Accounting::calculateProductPrices
	 *
	 * @param $product
	 * @param $currencyID
	 * @param $exchRate
	 * @param null|array $precision
	 * @return array|false
	 */
	protected static function preparePrices($product, $currencyID, $exchRate, ?array $precision = null)
	{
		$accounter = Crm\Service\Container::getInstance()->getAccounting();
		$internalResult = $accounter->calculateProductPrices(
			$product,
			[
				'CURRENCY_ID' => $currencyID,
				'EXCH_RATE' => $exchRate,
				'PRECISION' =>
					$precision
					?? [
						'PRICE_PRECISION' => $accounter->getPricePrecision(),
						'RATE_PRECISION' => $accounter->getRatePrecision(),
						'QUANTITY_PRECISION' => $accounter->getQuantityPrecision(),
					]
				,
			]
		);

		if (!$internalResult->isSuccess())
		{
			self::RegisterError(
				implode('; ', $internalResult->getErrorMessages())
			);

			return false;
		}

		$data = $internalResult->getData();
		unset($data['PRECISION']);

		return $data;
	}

	protected static function NeedForUpdate(array $original, array $modified)
	{
		if (array_key_exists('TAX_RATE', $modified))
		{
			$originalTaxRate = $original['TAX_RATE'];
			$modifiedTaxRate = $modified['TAX_RATE'];
			if ($modifiedTaxRate !== null && $originalTaxRate !== null)
			{
				$modifiedTaxRate = (float)$modifiedTaxRate;
				$originalTaxRate = (float)$originalTaxRate;
			}

			if ($modifiedTaxRate !== $originalTaxRate)
			{
				return true;
			}
		}

		return(
			isset($modified['PRODUCT_ID']) && $modified['PRODUCT_ID'] != $original['PRODUCT_ID'] ||
			isset($modified['PRODUCT_NAME']) && $modified['PRODUCT_NAME'] != $original['PRODUCT_NAME'] ||
			isset($modified['PRICE']) && $modified['PRICE'] != $original['PRICE'] ||
			isset($modified['PRICE_ACCOUNT']) && $modified['PRICE_ACCOUNT'] != $original['PRICE_ACCOUNT'] ||
			isset($modified['PRICE_EXCLUSIVE']) && $modified['PRICE_EXCLUSIVE'] != $original['PRICE_EXCLUSIVE'] ||
			isset($modified['PRICE_NETTO']) && $modified['PRICE_NETTO'] != $original['PRICE_NETTO'] ||
			isset($modified['PRICE_BRUTTO']) && $modified['PRICE_BRUTTO'] != $original['PRICE_BRUTTO'] ||
			isset($modified['QUANTITY']) && $modified['QUANTITY'] != $original['QUANTITY'] ||
			isset($modified['DISCOUNT_TYPE_ID']) && $modified['DISCOUNT_TYPE_ID'] != $original['DISCOUNT_TYPE_ID'] ||
			isset($modified['DISCOUNT_RATE']) && $modified['DISCOUNT_RATE'] != $original['DISCOUNT_RATE'] ||
			isset($modified['DISCOUNT_SUM']) && $modified['DISCOUNT_SUM'] != $original['DISCOUNT_SUM'] ||
			isset($modified['TAX_INCLUDED']) && $modified['TAX_INCLUDED'] != $original['TAX_INCLUDED'] ||
			isset($modified['TAX_NAME']) && $modified['TAX_NAME'] != $original['TAX_NAME'] ||
			isset($modified['CUSTOMIZED']) && $modified['CUSTOMIZED'] != $original['CUSTOMIZED'] ||
			isset($modified['MEASURE_CODE']) && $modified['MEASURE_CODE'] != $original['MEASURE_CODE'] ||
			isset($modified['MEASURE_NAME']) && $modified['MEASURE_NAME'] != $original['MEASURE_NAME'] ||
			isset($modified['SORT']) && $modified['SORT'] != $original['SORT'] ||
			isset($modified['XML_ID']) && $modified['XML_ID'] != $original['XML_ID']
		);
	}

	protected static function UpdateTotalInfo($ownerType, $ownerID, $totalInfo = array())
	{
		$result = array();

		if (!is_array($totalInfo))
			$totalInfo = array();

		$taxMode = (int)($totalInfo['TAX_MODE'] ?? 0);
		if ($taxMode !== self::TAX_MODE && $taxMode !== self::LD_TAX_MODE)
			$taxMode = CCrmTax::isVatMode() ? self::TAX_MODE : self::LD_TAX_MODE;

		$taxList = null;
		if (is_array(($totalInfo['TAX_LIST'] ?? null)))
			$taxList = $totalInfo['TAX_LIST'];
		else
		{
			$owner = null;
			if (!isset($totalInfo['CURRENCY']) || !isset($totalInfo['PERSON_TYPE_ID']))
			{
				$owner = self::getOwnerData($ownerType, $ownerID, ['COMPANY_ID', 'CONTACT_ID', 'CURRENCY_ID', 'LOCATION_ID']);
			}

			// Determine person type
			$personTypeID = 0;
			$arPersonTypes = CCrmPaySystem::getPersonTypeIDs();
			if (isset($arPersonTypes['COMPANY']) && isset($arPersonTypes['CONTACT']))
			{
				if (!isset($totalInfo['PERSON_TYPE_ID']))
				{
					if (intval($owner['COMPANY_ID']) > 0)
						$personTypeID = intval($arPersonTypes['COMPANY']);
					elseif (intval($owner['CONTACT_ID']) > 0)
						$personTypeID = intval($arPersonTypes['CONTACT']);
				}
				else
					$personTypeID = intval($totalInfo['PERSON_TYPE_ID']);

				if ($personTypeID !== intval($arPersonTypes['COMPANY'])
					&& $personTypeID !== intval($arPersonTypes['CONTACT']))
				{
					$personTypeID = 0;
				}
			}

			$currencyID = '';
			if (isset($totalInfo['CURRENCY_ID']))
				$currencyID = $totalInfo['CURRENCY_ID'];
			if (empty($currencyID) && !empty($owner['CURRENCY_ID']))
				$currencyID = $owner['CURRENCY_ID'];
			if (empty($currencyID))
				$currencyID = CCrmCurrency::GetBaseCurrencyID();

			$locationID = 0;
			if (isset($totalInfo['LOCATION_ID']))
				$locationID = $totalInfo['LOCATION_ID'];
			else if (isset($owner['LOCATION_ID']))
				$locationID = $owner['LOCATION_ID'];

			$enableSaleDiscount = false;
			$siteID = '';
			if (!defined("SITE_ID"))
			{
				$obSite = CSite::GetList("def", "desc", array("ACTIVE" => "Y"));
				if ($obSite && $arSite = $obSite->Fetch())
					$siteID= $arSite["LID"];
				unset($obSite, $arSite);
			}
			else
			{
				$siteID = SITE_ID;
			}

			$arRows = self::LoadRows($ownerType, $ownerID, true);

			$calculateOptions = array();
			if ($taxMode === self::LD_TAX_MODE)
				$calculateOptions['LOCATION_ID'] = $locationID;
			$arResult = CCrmSaleHelper::Calculate($arRows, $currencyID, $personTypeID, $enableSaleDiscount, $siteID, $calculateOptions);

			if (is_array(($arResult['TAX_LIST'] ?? null)))
			{
				$taxList = $arResult['TAX_LIST'];
			}
		}

		$settings = CCrmProductRow::LoadSettings($ownerType, $ownerID);
		$settings["TAX_MODE"] = $taxMode;
		if (is_array($taxList))
			$settings['TAX_LIST'] = $taxList;
		CCrmProductRow::SaveSettings($ownerType, $ownerID, $settings);

		return $result;
	}

	public static function LoadTotalInfo($ownerType, $ownerID)
	{
		return static::PrepareTotalInfoFromSettings(CCrmProductRow::LoadSettings($ownerType, $ownerID));
	}

	public static function PrepareTotalInfoFromSettings(array $settings): array
	{
		$result = array();

		$taxMode = isset($settings['TAX_MODE']) ? intval($settings['TAX_MODE']) : 0;
		if ($taxMode !== self::TAX_MODE && $taxMode !== self::LD_TAX_MODE)
			$taxMode = CCrmTax::isVatMode() ? self::TAX_MODE : self::LD_TAX_MODE;

		$result['TAX_MODE'] = $taxMode;

		if (isset($settings['TAX_LIST']) && is_array($settings['TAX_LIST']))
			$result['TAX_LIST'] = $settings['TAX_LIST'];

		return $result;
	}

	protected static function PrepareAccountingContext($ownerType, $ownerID)
	{
		$result = array();

		$owner = self::getOwnerData($ownerType, $ownerID, ['CURRENCY_ID', 'EXCH_RATE']);

		if(is_array($owner))
		{
			if(isset($owner['CURRENCY_ID']))
			{
				$result['CURRENCY_ID'] = $owner['CURRENCY_ID'];
			}

			if(isset($owner['EXCH_RATE']))
			{
				$result['EXCH_RATE'] = $owner['EXCH_RATE'];
			}
		}

		return $result;
	}

	public static function NormalizeProductName($productID, $productName)
	{
		$result = $productName;

		if($productID > 0 && empty($productName))
		{
			$result = CCrmProduct::GetProductName($productID);
			if (empty($result))
				$result = '['.$productID.']';
		}

		return $result;
	}

	private static function RegisterAddEvent($ownerType, $ownerID, $arRow, $checkPerms)
	{
		IncludeModuleLangFile(__FILE__);

		$productID = (int)($arRow['PRODUCT_ID'] ?? 0);
		$productName = (string)($arRow['PRODUCT_NAME'] ?? '');
		$productName = self::NormalizeProductName($productID, $productName);

		$arFields = array(
			'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_ADD'),
			'EVENT_TEXT_1' => $productName,
			'EVENT_TEXT_2' => ''
		);

		return self::RegisterEvents($ownerType, $ownerID, array($arFields), $checkPerms);
	}

	private static function RegisterUpdateEvent($ownerType, $ownerID, $arRow, $arPresentRow, $checkPerms, ?string $currencyID = null)
	{
		IncludeModuleLangFile(__FILE__);

		$productID = (int)($arRow['PRODUCT_ID'] ?? 0);
		$productName = (string)($arRow['PRODUCT_NAME'] ?? '');
		$productName = self::NormalizeProductName($productID, $productName);
		$presentProductID = (int)($arPresentRow['PRODUCT_ID'] ?? 0);
		$presentproductName = (string)($arPresentRow['PRODUCT_NAME'] ?? '');
		$presentproductName = self::NormalizeProductName($presentProductID, $presentproductName);
		$accounter = Crm\Service\Container::getInstance()->getAccounting();

		$arEvents = array();
		if($arPresentRow['PRODUCT_ID'] !== $arRow['PRODUCT_ID'])
		{
			// Product was changed
			$arEvents[] = array(
				'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_UPD'),
				'EVENT_TEXT_1' => $presentproductName,
				'EVENT_TEXT_2' => $productName
			);
		}
		else
		{
			if($arRow['PRODUCT_ID'] === 0)
			{
				$nameChanged = $arRow['PRODUCT_NAME'] !== $arPresentRow['PRODUCT_NAME'];
			}
			else
			{
				//If PRODUCT_NAME is not emty - user set custom name
				$nameChanged = ($arRow['PRODUCT_NAME'] !== '' && $arRow['PRODUCT_NAME'] !== $arPresentRow['PRODUCT_NAME'])
					|| ($arRow['PRODUCT_NAME'] === '' && $arPresentRow['PRODUCT_NAME'] !== $arPresentRow['ORIGINAL_PRODUCT_NAME']);
			}

			if($nameChanged)
			{
				// Product name was changed
				$arEvents[] = array(
					'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_NAME_UPD'),
					'EVENT_TEXT_1' => $arPresentRow['PRODUCT_NAME'],
					'EVENT_TEXT_2' => $arRow['PRODUCT_NAME'] !== '' ? $arRow['PRODUCT_NAME'] : $arPresentRow['ORIGINAL_PRODUCT_NAME']
				);
			}

			$productName = $arRow['PRODUCT_NAME'];
			if($productName === '' && $arRow['PRODUCT_ID'] > 0)
			{
				$productName = $arPresentRow['ORIGINAL_PRODUCT_NAME'];
			}

			$pricePublicPrecision = $accounter->getPricePublicPrecision($currencyID);
			$price = $accounter->round((float)$arRow['PRICE'], $pricePublicPrecision);
			$presentPrice = $accounter->round((float)$arPresentRow['PRICE'], $pricePublicPrecision);
			if($presentPrice !== $price)
			{
				// Product price was changed
				$arEvents[] = array(
					'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_PRICE_UPD', array('#NAME#' => $productName)),
					'EVENT_TEXT_1' => $arPresentRow['PRICE'],
					'EVENT_TEXT_2' => $arRow['PRICE']
				);
			}

			$quantity = $accounter->round((float)$arRow['QUANTITY'], $accounter->getQuantityPrecision());
			$presentQuantity = $accounter->round((float)$arPresentRow['QUANTITY'], $accounter->getQuantityPrecision());
			if($presentQuantity !== $quantity)
			{
				// Product  quantity was changed
				$arEvents[] = array(
					'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_QTY_UPD', array('#NAME#' => $productName)),
					'EVENT_TEXT_1' => $arPresentRow['QUANTITY'],
					'EVENT_TEXT_2' => $arRow['QUANTITY']
				);
			}

			$discountSum = $accounter->round((float)$arRow['DISCOUNT_SUM'], $pricePublicPrecision);
			$presentDiscountSum = $accounter->round((float)$arPresentRow['DISCOUNT_SUM'], $pricePublicPrecision);
			if($discountSum !== $presentDiscountSum)
			{
				// Product  discount was changed
				$arEvents[] = array(
					'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_DISCOUNT_UPD', array('#NAME#' => $productName)),
					'EVENT_TEXT_1' => $presentDiscountSum,
					'EVENT_TEXT_2' => $discountSum
				);
			}
			unset($discountSum, $presentDiscountSum);

			$taxRate =
				isset($arRow['TAX_RATE'])
					? $accounter->round((float)($arRow['TAX_RATE']), $accounter->getRatePrecision())
					: null
			;

			$presentTaxRate =
				isset($arPresentRow['TAX_RATE'])
					? $accounter->round((float)($arPresentRow['TAX_RATE']), $accounter->getRatePrecision())
					: null
			;
			if($presentTaxRate !== $taxRate)
			{
				// Product  tax was changed
				$arEvents[] = array(
					'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_TAX_UPD', array('#NAME#' => $productName)),
					'EVENT_TEXT_1' => "{$arPresentRow['TAX_RATE']}%",
					'EVENT_TEXT_2' => "{$arRow['TAX_RATE']}%"
				);
			}

			if($arPresentRow['MEASURE_NAME'] !== $arRow['MEASURE_NAME'])
			{
				// Product  measure was changed
				$arEvents[] = array(
					'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_MEASURE_UPD', array('#NAME#' => $productName)),
					'EVENT_TEXT_1' => $arPresentRow['MEASURE_NAME'],
					'EVENT_TEXT_2' => $arRow['MEASURE_NAME']
				);
			}
		}

		return !empty($arEvents) ? self::RegisterEvents($ownerType, $ownerID, $arEvents, $checkPerms) : false;
	}

	private static function RegisterRemoveEvent($ownerType, $ownerID, $arPresentRow, $checkPerms)
	{
		IncludeModuleLangFile(__FILE__);

		$productID = (int)($arPresentRow['PRODUCT_ID'] ?? 0);
		$productName = (string)($arPresentRow['PRODUCT_NAME'] ?? '');
		$productName = self::NormalizeProductName($productID, $productName);

		$arFields = array(
			'EVENT_NAME' => GetMessage('CRM_EVENT_PROD_ROW_REM'),
			'EVENT_TEXT_1' => $productName,
			'EVENT_TEXT_2' => ''
		);

		return self::RegisterEvents($ownerType, $ownerID, array($arFields), $checkPerms);
	}

	private static function RegisterEvents($ownerType, $ownerID, $arEvents, $checkPerms)
	{
		$CCrmEvent = new CCrmEvent();
		foreach($arEvents as $arEvent)
		{
			$arEvent['EVENT_TYPE'] = 1;
			$arEvent['ENTITY_TYPE'] = CCrmOwnerTypeAbbr::ResolveName($ownerType);
			$arEvent['ENTITY_ID'] = $ownerID;
			$arEvent['ENTITY_FIELD'] = 'PRODUCT_ROWS';

			// Do not stamp the ambient hit user as the author; let
			// CCrmEvent::Add resolve a meaningful one (explicit context user / system).
			$CCrmEvent->Add($arEvent, $checkPerms);
		}

		return true;
	}

	public static function GetByID($ID, $arOptions = array())
	{
		$ID = intval($ID);

		$arResult = CCrmEntityHelper::GetCached(self::CACHE_NAME, $ID);
		if (is_array($arResult))
		{
			return $arResult;
		}

		$dbRes = CCrmProductRow::GetList(array(), array('ID' => $ID), false, false, array(), $arOptions);
		$arResult = $dbRes->Fetch();

		if(is_array($arResult))
		{
			$accounter = Crm\Service\Container::getInstance()->getAccounting();
			CCrmEntityHelper::SetCached(self::CACHE_NAME, $ID, $arResult);

			if(isset($arResult['OWNER_TYPE']))
			{
				// Remove space padding of CHAR column
				$arResult['OWNER_TYPE'] = trim($arResult['OWNER_TYPE']);
			}

			$arResult['PRODUCT_ID'] = (int)$arResult['PRODUCT_ID'];
			$productID = $arResult['PRODUCT_ID'];
			$arResult['PRICE'] = $accounter->round((float)$arResult['PRICE']);
			$arResult['QUANTITY'] = $accounter->round((float)$arResult['QUANTITY'], $accounter->getQuantityPrecision());

			$arResult['DISCOUNT_TYPE_ID'] = (int)($arResult['DISCOUNT_TYPE_ID'] ?? Crm\Discount::UNDEFINED);
			$arResult['DISCOUNT_RATE'] = isset($arResult['DISCOUNT_RATE']) ? $accounter->round((float)$arResult['DISCOUNT_RATE'], $accounter->getRatePrecision()) : 0.0;
			$arResult['DISCOUNT_SUM'] = isset($arResult['DISCOUNT_SUM']) ? $accounter->round((float)$arResult['DISCOUNT_SUM']) : 0.0;

			$arResult['TAX_RATE'] = isset($arResult['TAX_RATE']) ? $accounter->round((float)$arResult['TAX_RATE'], $accounter->getRatePrecision()) : null;
			$arResult['TAX_INCLUDED'] = isset($arResult['TAX_INCLUDED']) ? $arResult['DISCOUNT_SUM'] : 'N';
			$arResult['CUSTOMIZED'] = $arResult['CUSTOMIZED'] ?? 'N';

			$arResult['MEASURE_CODE'] = (int)($arResult['MEASURE_CODE'] ?? 0);
			$arResult['MEASURE_NAME'] = $arResult['MEASURE_NAME'] ?? '';

			if($productID > 0 && $arResult['MEASURE_CODE'] <= 0)
			{
				$defaultMeasureInfo = Crm\Measure::getDefaultMeasure();
				$measureInfos = Crm\Measure::getProductMeasures($productID);

				if (isset($measureInfos[$productID]) && !empty($measureInfos[$productID]))
				{
					$measureInfo = $measureInfos[$productID][0];
					$arResult['MEASURE_CODE'] = $measureInfo['CODE'];
					$arResult['MEASURE_NAME'] = $measureInfo['SYMBOL'];
				}
				elseif ($defaultMeasureInfo !== null)
				{
					$arResult['MEASURE_CODE'] = $defaultMeasureInfo['CODE'];
					$arResult['MEASURE_NAME'] = $defaultMeasureInfo['SYMBOL'];
				}
			}
		}

		return $arResult;
	}

	public static function Exists($ID)
	{
		$dbRes = CCrmProductRow::GetList(array(), array('ID'=> $ID), false, false, array('ID'));
		return $dbRes->Fetch() ? true : false;
	}

	public static function CalculateTotalInfo($ownerType, $ownerID, $checkPerms = true, $params = null, $rows = null, $totalInfo = array())
	{
		if (!is_array($totalInfo))
		{
			$totalInfo = array();
		}

		$result = false;
		if (isset($totalInfo['OPPORTUNITY']) && isset($totalInfo['TAX_VALUE']))
		{
			$result = array(
				'OPPORTUNITY' => round(doubleval($totalInfo['OPPORTUNITY']), 2),
				'TAX_VALUE' => round(doubleval($totalInfo['TAX_VALUE']), 2)
			);
		}
		else
		{
			$arParams = null;
			if ($ownerID <= 0)
			{
				$arParams = $params;
			}
			else
			{
				$arParams = self::getOwnerData($ownerType, $ownerID, ['LOCATION_ID'], $checkPerms);
			}

			if(!is_array($arParams))
			{
				return $result;
			}

			$arRows = null;
			if (is_array($rows))
			{
				$arRows = $rows;
			}
			elseif($ownerID > 0)
			{
				$arRows = CCrmProductRow::LoadRows($ownerType, $ownerID);
			}

			if (!is_array($arRows))
			{
				return $result;
			}

			$currencyID = (string)($params['CURRENCY_ID'] ?? '');
			if ($currencyID === '')
			{
				$currencyID = CCrmCurrency::GetBaseCurrencyID();
			}

			$companyID = (int)($params['COMPANY_ID'] ?? 0);
			$contactID = (int)($params['CONTACT_ID'] ?? 0);

			// Determine person type
			$personTypeId = 0;
			$arPersonTypes = CCrmPaySystem::getPersonTypeIDs();
			if ($companyID > 0 && isset($arPersonTypes['COMPANY']))
			{
				$personTypeId = $arPersonTypes['COMPANY'];
			}
			elseif ($contactID > 0 && isset($arPersonTypes['CONTACT']))
			{
				$personTypeId = $arPersonTypes['CONTACT'];
			}

			$enableSaleDiscount = false;
			$siteID = '';
			if (defined('SITE_ID'))
			{
				$siteID = SITE_ID;
			}
			else
			{
				$obSite = CSite::GetList('def', 'desc', array('ACTIVE' => 'Y'));
				if ($obSite && $arSite = $obSite->Fetch())
					$siteID= $arSite["LID"];
				unset($obSite, $arSite);
			}

			$calculateOptions = array();
			if (CCrmTax::isTaxMode())
			{
				$calculateOptions['LOCATION_ID'] = $arParams['LOCATION_ID'] ?? '';
			}

			$calculated = CCrmSaleHelper::Calculate($arRows, $currencyID, $personTypeId, $enableSaleDiscount, $siteID, $calculateOptions);

			$result = [
				'OPPORTUNITY' => (float)($calculated['PRICE'] ?? 0.0),
				'TAX_VALUE' => (float)($calculated['TAX_VALUE'] ??  0.0),
			];
		}

		return $result;
	}

	private static function GetProductNameByID($ID)
	{
		$prod = CCrmProduct::GetByID($ID);
		return is_array($prod) && isset($prod['NAME']) ? $prod['NAME'] : '['.$ID.']';
	}

	public static function GetProductName($arRow)
	{
		if(isset($arRow['PRODUCT_NAME']) && $arRow['PRODUCT_NAME'] !== '')
		{
			return $arRow['PRODUCT_NAME'];
		}

		$productID = isset($arRow['PRODUCT_ID']) ? (int)$arRow['PRODUCT_ID'] : 0;
		if($productID > 0)
		{
			$rs = CCrmProduct::GetList(array(), array('ID' => $productID), array('NAME'));
			return ($ary = $rs->Fetch()) ? $ary['NAME'] : $productID;
		}
		return "[{$productID}]";
	}

	public static function GetPrice($arRow, $default = 0.0)
	{
		return
			isset($arRow['PRICE'])
				? Crm\Service\Accounting::round((float)$arRow['PRICE'], Crm\Service\Container::getInstance()->getAccounting()->getPricePrecision())
				: $default
		;
	}

	public static function GetQuantity($arRow, $default = 0)
	{
		return
			isset($arRow['QUANTITY'])
				? Crm\Service\Accounting::round((float)$arRow['QUANTITY'], Crm\Service\Accounting::getQuantityPrecision())
				: $default
		;
	}

	public static function GetRowSum($arRow)
	{
		return round(self::GetPrice($arRow) * self::GetQuantity($arRow), 2);
	}

	public static function ResolveExportRowSum(array $productRow, $fallback = '')
	{
		return empty($productRow)
			? (string)$fallback
			: (string)self::GetRowSum($productRow)
		;
	}

	public static function ResolveExportRowSumWithCurrency(array $productRow, string $currencyId, $fallback = '')
	{
		return empty($productRow)
			? (string)$fallback
			: \Bitrix\Crm\Format\Money::format(self::GetRowSum($productRow), $currencyId)
		;
	}

	public static function RowsToString($arRows, $formatInfo = array('FORMAT' => '#NAME#', 'DELIMITER' => ', '))
	{
		if(!is_array($arRows) || count($arRows) == 0)
		{
			return '';
		}

		// Validation -->
		if(!is_array($formatInfo))
		{
			$formatInfo = array('FORMAT' => '#NAME#', 'DELIMITER' => ', ');
		}
		else
		{
			if(!isset($formatInfo['FORMAT']))
			{
				$formatInfo['FORMAT'] = '#NAME#';
			}

			if(!isset($formatInfo['DELIMITER']))
			{
				$formatInfo['DELIMITER'] = ', ';
			}
		}
		// <-- Validation

		$result = array();
		foreach($arRows as $row)
		{
			$result[] = str_replace(
				array(
					'#NAME#',
					'#PRICE#',
					'#QUANTITY#'
				),
				array(
					self::GetProductName($row),
					self::GetPrice($row),
					self::GetQuantity($row)
				),
				$formatInfo['FORMAT']
			);
		}

		return implode($formatInfo['DELIMITER'], $result);
	}

	public static function GetLastError()
	{
		return self::$LAST_ERROR;
	}
	public static function DeleteSettings($ownerType, $ownerID)
	{
		$ownerType = strval($ownerType);
		$ownerID = intval($ownerID);

		global $DB;
		$ownerType = $DB->ForSql($ownerType);

		$configTableName = CCrmProductRow::CONFIG_TABLE_NAME;
		$DB->Query(
			"DELETE FROM {$configTableName} WHERE OWNER_TYPE = '{$ownerType}' AND OWNER_ID = {$ownerID}");
	}
	public static function RebindSettings($oldOwnerType, $oldOwnerID, $newOwnerType, $newOwnerID)
	{
		if(!(is_string($oldOwnerType) && $oldOwnerType !== ''))
		{
			throw new \Bitrix\Main\ArgumentException('Must be not empty string.', 'oldOwnerType');
		}

		if(!(is_string($newOwnerType) && $newOwnerType !== ''))
		{
			throw new \Bitrix\Main\ArgumentException('Must be not empty string.', 'newOwnerType');
		}

		if(!is_int($oldOwnerID))
		{
			$oldOwnerID = (int)$oldOwnerID;
		}

		if($oldOwnerID <= 0)
		{
			throw new \Bitrix\Main\ArgumentException('Must be greater than zero.', 'oldOwnerID');
		}

		if(!is_int($newOwnerID))
		{
			$newOwnerID = (int)$newOwnerID;
		}

		if($newOwnerID <= 0)
		{
			throw new \Bitrix\Main\ArgumentException('Must be greater than zero.', 'newOwnerID');
		}

		$connection = \Bitrix\Main\Application::getInstance()->getConnection();

		$helper = $connection->getSqlHelper();
		$oldOwnerType = $helper->forSql($oldOwnerType);
		$newOwnerType = $helper->forSql($newOwnerType);

		$tableName = CCrmProductRow::CONFIG_TABLE_NAME;
		$connection->queryExecute(
			"DELETE FROM {$tableName} WHERE OWNER_TYPE = '{$newOwnerType}' AND OWNER_ID = {$newOwnerID}"
		);
		$connection->queryExecute(
			"UPDATE {$tableName} SET OWNER_TYPE = '{$newOwnerType}', OWNER_ID = {$newOwnerID}
					WHERE OWNER_TYPE = '{$oldOwnerType}' AND OWNER_ID = {$oldOwnerID}"
		);
	}
	public static function AreEquals(array $leftRows, array $rightRows)
	{
		if(count($leftRows) !== count($rightRows))
		{
			return false;
		}

		$comparer = new Crm\Comparer\ProductRowComparer();
		for($i = 0, $length = count($leftRows); $i < $length; $i++)
		{
			if(!$comparer->areEquals($leftRows[$i], $rightRows[$i]))
			{
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array[][] $from - array of arrays with product row arrays (3-dimensions deep)
	 * @param array[][] $to - array of arrays with product row arrays (3-dimensions deep)
	 * @return array[] - array of product row arrays (2-dimensions deep)
	 */
	public static function GetDiff(array $from, array $to)
	{
		$map = array();
		foreach($from as $fromRows)
		{
			foreach($fromRows as $row)
			{
				unset($row['ID']);

				$row['QUANTITY'] = isset($row['QUANTITY']) ? (float)$row['QUANTITY'] : 0.0;
				if($row['QUANTITY'] <= 0.0)
				{
					continue;
				}

				$ID = $row['PRODUCT_ID'] ?? 0;
				$name = $row['PRODUCT_NAME'] ?? '';
				$price = isset($row['PRICE']) ? number_format($row['PRICE'], 4) : '0';
				$key = md5($ID > 0 ? "{$ID}_{$price}" : "{$name}_{$price}");

				if(!isset($map[$key]))
				{
					$map[$key] = $row;
				}
				else
				{
					$map[$key]['QUANTITY'] += $row['QUANTITY'];
				}
			}
		}

		foreach($to as $toRows)
		{
			foreach($toRows as $row)
			{
				$quantity = isset($row['QUANTITY']) ? (float)$row['QUANTITY'] : 0.0;
				if($quantity <= 0.0)
				{
					continue;
				}

				$ID = $row['PRODUCT_ID'] ?? 0;
				$name = $row['PRODUCT_NAME'] ?? '';
				$price = isset($row['PRICE']) ? number_format($row['PRICE'], 4) : '0';
				$key = md5($ID > 0 ? "{$ID}_{$price}" : "{$name}_{$price}");

				if(!isset($map[$key]))
				{
					continue;
				}

				if($map[$key]['QUANTITY'] > $quantity)
				{
					$map[$key]['QUANTITY'] -= $quantity;
				}
				else
				{
					unset($map[$key]);
				}
			}
		}
		return array_values($map);
	}
	public static function Merge(array &$seedProductRows, array &$targProductRows)
	{
		$diffProductRows = self::GetDiff(array($seedProductRows), array($targProductRows));
		if(!empty($diffProductRows))
		{
			$productRowMaxSort = 0;
			$productRowCount = count($targProductRows);
			if($productRowCount > 0 && isset($targProductRows[$productRowCount - 1]['SORT']))
			{
				$productRowMaxSort = (int)$targProductRows[$productRowCount - 1]['SORT'];
			}

			foreach($diffProductRows as $productRow)
			{
				$productRow['SORT'] = ($productRowMaxSort += 10);
				$targProductRows[] = $productRow;
			}
		}
	}
	public static function Rebind($oldOwnerType, $oldOwnerID, $newOwnerType, $newOwnerID)
	{
		if(!(is_string($oldOwnerType) && $oldOwnerType !== ''))
		{
			throw new \Bitrix\Main\ArgumentException('Must be not empty string.', 'oldOwnerType');
		}

		if(!(is_string($newOwnerType) && $newOwnerType !== ''))
		{
			throw new \Bitrix\Main\ArgumentException('Must be not empty string.', 'newOwnerType');
		}

		if(!is_int($oldOwnerID))
		{
			$oldOwnerID = (int)$oldOwnerID;
		}

		if($oldOwnerID <= 0)
		{
			throw new \Bitrix\Main\ArgumentException('Must be greater than zero.', 'oldOwnerID');
		}

		if(!is_int($newOwnerID))
		{
			$newOwnerID = (int)$newOwnerID;
		}

		if($newOwnerID <= 0)
		{
			throw new \Bitrix\Main\ArgumentException('Must be greater than zero.', 'newOwnerID');
		}

		$connection = \Bitrix\Main\Application::getInstance()->getConnection();

		$tableName = CCrmProductRow::TABLE_NAME;

		$helper = $connection->getSqlHelper();
		$oldOwnerType = $helper->forSql($oldOwnerType);
		$newOwnerType = $helper->forSql($newOwnerType);
		$connection->queryExecute("
			UPDATE {$tableName} SET OWNER_TYPE = '{$newOwnerType}', OWNER_ID = {$newOwnerID}
				WHERE OWNER_TYPE = '{$oldOwnerType}' AND OWNER_ID = {$oldOwnerID}
		");
	}
	// <-- Contract

	public static function getOwnerData(string $ownerType, $ownerID, array $selectFields, $bCheckPerms = false): ?array
	{
		$owner = null;

		if($ownerType === CCrmOwnerTypeAbbr::Deal)
		{
			$owner = CCrmDeal::GetListEx([], ['ID' => $ownerID, 'CHECK_PERMISSIONS' => $bCheckPerms ? 'Y' : 'N'], false, false, $selectFields)->Fetch();
		}
		elseif($ownerType === CCrmOwnerTypeAbbr::Quote)
		{
			$owner = CCrmQuote::GetList([], ['ID' => $ownerID, 'CHECK_PERMISSIONS' => $bCheckPerms ? 'Y' : 'N'], false, false, $selectFields)->Fetch();
		}
		elseif($ownerType === CCrmOwnerTypeAbbr::Lead)
		{
			$owner = CCrmLead::GetListEx([], ['ID' => $ownerID, 'CHECK_PERMISSIONS' => $bCheckPerms ? 'Y' : 'N'], false, false, $selectFields)->Fetch();
		}

		return is_array($owner) ? $owner : null;
	}
}
