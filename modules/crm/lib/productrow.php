<?php

namespace Bitrix\Crm;

use Bitrix\Crm\Comparer\ProductRowComparer;
use Bitrix\Crm\Service\Accounting;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\FieldTypeMask;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\ORM\Objectify\Values;
use Bitrix\Main\Result;
use Bitrix\Main\Loader;
use Bitrix\Catalog\ProductTable;
use Bitrix\Catalog\VatTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

class ProductRow extends EO_ProductRow implements \JsonSerializable
{
	public const ERROR_CODE_NORMALIZATION_MEASURE_INVALID = 'CRM_PRODUCTROW_NORMALIZATION_MEASURE_INVALID';
	public const ERROR_CODE_NORMALIZATION_DISCOUNT_RATE_REQUIRED = 'CRM_PRODUCTROW_NORMALIZATION_DISCOUNT_RATE_REQUIRED';
	public const ERROR_CODE_NORMALIZATION_DISCOUNT_SUM_REQUIRED = 'CRM_PRODUCTROW_NORMALIZATION_DISCOUNT_SUM_REQUIRED';
	public const ERROR_CODE_NORMALIZATION_COMMON_ERROR = 'CRM_PRODUCTROW_NORMALIZATION_CODE_NORMALIZATION_COMMON_ERROR';
	public const ERROR_CODE_TAX_RATE_INVALID = 'CRM_PRODUCTROW_TAX_RATE_INVALID';

	protected const REFERENCE_FIELD_NAME = 'IBLOCK_ELEMENT';
	public const REFERENCE_PRODUCT_ROW_RESERVATION_NAME = 'PRODUCT_ROW_RESERVATION';

	/** @var IBlockElementProxyTable */
	protected static $referenceDataClass = IBlockElementProxyTable::class;

	/** @var EO_IBlockElementProxy */
	protected $reference;

	protected ?Reservation\ProductRowReservation $productRowReservation = null;

	/**
	 * Factory method for creation of a new instance of ProductRow
	 *
	 * @param array $productRow
	 *
	 * @return ProductRow
	 */
	public static function createFromArray(array $productRow): ProductRow
	{
		$filteredValues = array_filter(
			$productRow,
			static function (string $fieldName): bool {
				return in_array($fieldName, static::getScalarFieldNames(), true);
			},
			ARRAY_FILTER_USE_KEY
		);

		// Workaround. If we explicitly set ID = 0 on a new EntityObject,
		// it will break \Bitrix\Main\ORM\Objectify\Collection logic
		if (isset($filteredValues['ID']) && ($filteredValues['ID'] <= 0))
		{
			unset($filteredValues['ID']);
		}

		$productRowObject = new static($filteredValues);
		$productRowObject->set(
			self::REFERENCE_PRODUCT_ROW_RESERVATION_NAME,
			$productRowObject->createProductReservation($productRow)
		);

		return $productRowObject;
	}

	protected static function getScalarFieldNames(): array
	{
		$entity = ProductRowTable::getEntity();

		$result = [];
		foreach ($entity->getScalarFields() as $scalarField)
		{
			$result[] = $scalarField->getName();
		}

		return $result;
	}

	/**
	 * Get an array with data from this EntityObject
	 *
	 * @return array Compatible with CCrmProductRow
	 */
	public function toArray($valuesType = Values::ALL): array
	{
		$result = $this->collectValues($valuesType, FieldTypeMask::SCALAR);

		foreach ($result as &$value)
		{
			if (is_bool($value))
			{
				$value = $value ? 'Y' : 'N';
			}
		}
		unset($value);

		// product name is a special field and its correct value can't be collected with collectValues
		$result['PRODUCT_NAME'] = $this->getProductName();

		// append reservations fields
		$productReservation = $this->getProductRowReservation();
		if ($productReservation)
		{
			$result += $productReservation->toArray();
		}

		return $result;
	}

	public function jsonSerialize(): array
	{
		return Container::getInstance()->getProductRowConverter()->toJson($this);
	}

	public function isNew(): bool
	{
		return (!($this->getId() > 0));
	}

	/**
	 * Returns true if this product row contains the same info as the $anotherProductRow.
	 * ID and reference to owner is not taken into account
	 *
	 * @param ProductRow $anotherProductRow
	 * @return bool
	 */
	public function isEqualTo(self $anotherProductRow): bool
	{
		$comparer = new ProductRowComparer();

		return $comparer->areEquals(
			$this->toArray(),
			$anotherProductRow->toArray(),
		);
	}

	/**
	 * Reset all scalar fields of this object
	 *
	 * @return $this
	 */
	public function resetAll(): self
	{
		foreach (static::getScalarFieldNames() as $fieldName)
		{
			$this->reset($fieldName);
		}

		return $this;
	}

	/**
	 * Normalize this product
	 *
	 * @param string $currencyId - id of a currency that set in an owner Item (quote, dynamic, etc.)
	 * @param float|null $exchRate - custom exchange rate from currencyId to crm base currency
	 *
	 * @return Result
	 */
	public function normalize(string $currencyId, ?float $exchRate = null): Result
	{
		$normalizationResult = new Result();

		if ($this->isNew() || $this->isChanged('TAX_RATE'))
		{
			$normalizationResult->addErrors(
				static::checkTaxRate($this->getTaxRate())->getErrors(),
			);
		}

		$this->normalizeTax();
		$this->normalizeMeasure($normalizationResult);
		$this->normalizePrices($normalizationResult, $currencyId, $exchRate);

		return $normalizationResult;
	}

	public static function checkTaxRate(?float $taxRate): Result
	{
		$result = new Result();
		if ($taxRate === null || $taxRate === 0.0)
		{
			return $result;
		}

		$taxRate = Accounting::round($taxRate, Accounting::getRatePrecision());
		if (Loader::includeModule('catalog'))
		{
			$vats = VatTable::getList([
				'select' => ['RATE'],
				'filter' => ['=EXCLUDE_VAT' => 'N'],
				'cache' => ['ttl' => 86400],
			]);
			while ($vat = $vats->fetch())
			{
				if (Accounting::round((float)$vat['RATE'], Accounting::getRatePrecision()) === $taxRate)
				{
					return $result;
				}
			}
		}

		Loc::loadMessages(__DIR__ . '/field.php');
		Loc::loadMessages(__DIR__ . '/../classes/general/crm_product_row.php');
		$result->addError(new Error(
			Loc::getMessage(Field::MESSAGE_FIELD_VALUE_NOT_VALID, [
				'#FIELD#' => Loc::getMessage('CRM_PRODUCT_ROW_FIELD_TAX_RATE'),
			]),
			static::ERROR_CODE_TAX_RATE_INVALID,
			['field' => 'taxRate'],
		));

		return $result;
	}

	protected function normalizeTax(): void
	{
		if (!$this->isChanged('TAX_RATE') && !$this->isNew() || $this->isChanged('TAX_NAME'))
		{
			return;
		}

		$catalogProductVat = $this->getCatalogProductVat();
		$taxRate = $this->get('TAX_RATE');
		if (
			$catalogProductVat
			&& $catalogProductVat['RATE'] === $taxRate
		)
		{
			$this->set('TAX_NAME', $catalogProductVat['NAME']);

			return;
		}

		$vat = $this->getVatByRate($taxRate);
		if ($vat)
		{
			$this->set('TAX_NAME', $vat['NAME']);
		}
	}

	private function getCatalogProductVat(): ?array
	{
		if (!Loader::includeModule('catalog'))
		{
			return null;
		}

		$productId = (int)($this->get('PRODUCT_ID') ?? 0);
		if ($productId <= 0)
		{
			return null;
		}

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

		if (!$catalogProductVat)
		{
			return null;
		}

		$catalogProductVat['RATE'] =
			$catalogProductVat['RATE'] !== null
				? (float)$catalogProductVat['RATE']
				: null
		;

		return $catalogProductVat;
	}

	private function getVatByRate($taxRate): ?array
	{
		if (!Loader::includeModule('catalog'))
		{
			return null;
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

		return VatTable::getRow([
			'select' => ['ID', 'NAME'],
			'filter' => $filter,
			'order' => [
				'SORT' => 'ASC',
				'ID' => 'ASC',
			],
			'cache' => ['ttl' => 86400],
		]);
	}

	protected function normalizeMeasure(Result $result): void
	{
		if ($this->tryNormalizeCurrentMeasure())
		{
			return;
		}

		if ($this->getProductId() > 0)
		{
			if ($this->trySetMeasureFromReference())
			{
				return;
			}
		}

		if ($this->trySetDefaultMeasure())
		{
			return;
		}

		$result->addError(new Error(
			"Invalid measure. Default measure and measure in reference were not found. ID = {$this->getId()}",
			static::ERROR_CODE_NORMALIZATION_MEASURE_INVALID,
		));
	}

	protected function tryNormalizeCurrentMeasure(): bool
	{
		if (empty($this->getMeasureCode()))
		{
			return false;
		}

		$currentMeasure = Measure::getMeasureByCode($this->getMeasureCode());
		if (empty($currentMeasure))
		{
			//measure with such a code not found, value is invalid
			return false;
		}

		//normalize measure name
		$this->setMeasureName($currentMeasure['SYMBOL']);

		return true;
	}

	protected function trySetMeasureFromReference(): bool
	{
		$arrayOfReferenceMeasures = Measure::getProductMeasures($this->getProductId())[$this->getProductId()] ?? [];
		$referenceMeasure = reset($arrayOfReferenceMeasures);

		if (empty($referenceMeasure))
		{
			return false;
		}

		$this->setMeasureCode($referenceMeasure['CODE']);
		$this->setMeasureName($referenceMeasure['SYMBOL']);

		return true;
	}

	protected function trySetDefaultMeasure(): bool
	{
		$defaultMeasure = Measure::getDefaultMeasure();
		if (empty($defaultMeasure))
		{
			return false;
		}

		$this->setMeasureCode($defaultMeasure['CODE']);
		$this->setMeasureName($defaultMeasure['SYMBOL']);

		return true;
	}

	protected function normalizePrices(Result $result, string $currencyId, ?float $exchRate): void
	{
		$calculationResult = Container::getInstance()->getAccounting()->recalculateProductRow(
			$this,
			[
				'CURRENCY_ID' => $currencyId,
				'EXCH_RATE' => $exchRate,
			],
		);

		if (!$calculationResult->isSuccess())
		{
			$result->addErrors($calculationResult->getErrors());

			return;
		}

		$result->setData($calculationResult->getData());
	}

	public function remindActualProductName(): ?string
	{
		return $this->resolveProductName(parent::remindActualProductName());
	}

	public function getProductName(): ?string
	{
		return $this->resolveProductName(parent::getProductName());
	}

	protected function resolveProductName(?string $productName): ?string
	{
		if (empty($productName) && $this->hasReference())
		{
			return $this->getProductNameFromReference();
		}

		return $productName;
	}

	protected function hasReference(): bool
	{
		return !is_null($this->getReference());
	}

	protected function getProductNameFromReference(): ?string
	{
		return ($this->getReference() ? $this->getReference()->getName() : null);
	}

	protected function getReference(): ?EntityObject
	{
		if ($this->getProductId() <= 0)
		{
			return null;
		}

		if (!is_null($this->get(static::REFERENCE_FIELD_NAME)))
		{
			return $this->get(static::REFERENCE_FIELD_NAME);
		}

		if (is_null($this->reference))
		{
			$this->reference = static::$referenceDataClass::getList([
				'select' => ['NAME'],
				'filter' => ['=ID' => $this->getProductId()],
			])->fetchObject();
		}

		return $this->reference;
	}

	/**
	 * @param array $fields
	 *
	 * @return Reservation\ProductRowReservation|null
	 */
	private function createProductReservation(array $fields): ?Reservation\ProductRowReservation
	{
		$productRowReservation = Reservation\ProductRowReservationFactory::createFromArray($this, $fields);
		if (!$productRowReservation)
		{
			return null;
		}

		// mark as remove if store set empty. Don't delete if not setted, may be it is partial update of reserve.
		if ($productRowReservation->hasStoreId() && empty($productRowReservation->getStoreId()))
		{
			if (!$productRowReservation->isNew())
			{
				$productRowReservation->delete();
			}

			return null;
		}

		if ($productRowReservation->isNew())
		{
			$productRowReservation->set(Reservation\ProductRowReservation::PRODUCT_ROW_NAME, $this);
		}

		return $productRowReservation;
	}
}
