<?php

namespace Bitrix\Crm\Export;

use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\ExportCellProtection;
use Bitrix\Crm\Import\Collection\FieldCollection;
use Bitrix\Crm\Import\Contract\ImportEntityFieldInterface;
use Bitrix\Crm\Import\File\Header;
use Bitrix\Crm\Import\File\Row;
use Bitrix\Crm\Import\File\RowValue;
use Bitrix\Crm\Import\ImportEntityFields\FactoryBasedField;
use Bitrix\Crm\Import\ImportEntityFields\Product;
use Bitrix\Crm\Import\ImportEntityFields\UserField;

final class ImportCellMetadata
{
	private array $fieldKinds = [];
	private array $columnKinds = [];

	/** Returns metadata for the values accepted by the configured import fields. */
	public static function forFields(FieldCollection $fields): self
	{
		$metadata = new self();
		foreach ($fields->getAll() as $field)
		{
			$metadata->fieldKinds[$field->getId()] = self::getImportFieldKind($field);
		}

		return $metadata;
	}

	/** Returns raw CRM and user-field metadata for legacy import columns. */
	public static function forLegacy(int $entityTypeId, \CCrmUserType $userType): self
	{
		$metadata = new self();
		$class = match ($entityTypeId) {
			\CCrmOwnerType::Lead => \CCrmLead::class,
			\CCrmOwnerType::Deal => \CCrmDeal::class,
			\CCrmOwnerType::Contact => \CCrmContact::class,
			\CCrmOwnerType::Company => \CCrmCompany::class,
			default => null,
		};
		if ($class !== null)
		{
			foreach ($class::GetFieldsInfo() as $fieldId => $field)
			{
				$isMultiple = in_array(\CCrmFieldInfoAttr::Multiple, $field['ATTRIBUTES'] ?? [], true);
				$metadata->fieldKinds[$fieldId] = self::resolveKind($field['TYPE'] ?? '', $isMultiple);
			}
		}
		foreach ($userType->GetAbstractFields() as $fieldId => $field)
		{
			$metadata->fieldKinds[$fieldId] = self::getUserFieldKind($field);
		}
		foreach (['ADDRESS_LOC_ADDR_ID', 'REG_ADDRESS_LOC_ADDR_ID'] as $fieldId)
		{
			$metadata->fieldKinds[$fieldId] = CellKind::Text;
		}
		$metadata->fieldKinds['PRODUCT_PRICE'] = CellKind::Number;
		$metadata->fieldKinds['PRODUCT_QUANTITY'] = CellKind::Number;

		return $metadata;
	}

	/** Maps field metadata to source columns, treating ambiguous bindings as text; unbound fields are skipped. */
	public function setFieldBindings(array $fieldIdColumnIndexMap): self
	{
		$this->columnKinds = [];
		foreach ($fieldIdColumnIndexMap as $fieldId => $columnIndex)
		{
			if (!is_int($columnIndex) || $columnIndex < 0)
			{
				continue;
			}
			$this->setColumnField($columnIndex, (string)$fieldId);
		}

		return $this;
	}

	/** Adds one source column binding without losing repeated fields in legacy imports. */
	public function setColumnField(int $columnIndex, string $fieldId): self
	{
		$kind = $this->getFieldKind($fieldId);
		$previousKind = $this->columnKinds[$columnIndex] ?? $kind;
		$this->columnKinds[$columnIndex] = $previousKind === $kind ? $kind : CellKind::Text;

		return $this;
	}

	/** Returns the semantic kind of a configured import field. */
	public function getFieldKind(string $fieldId): CellKind
	{
		return $this->fieldKinds[$fieldId] ?? CellKind::Text;
	}

	/** Returns the semantic kind of an original source column. */
	public function getColumnKind(int $columnIndex): CellKind
	{
		return $this->columnKinds[$columnIndex] ?? CellKind::Text;
	}

	/** Creates protected header copies without changing the reader's headers. */
	public function protectHeaders(array $headers): array
	{
		if (!Feature::enabled(ExportCellProtection::class))
		{
			return $headers;
		}

		return array_map(
			static function (Header $header): Header {
				$title = $header->getTitle();
				if ($header->getColumnIndex() === 0 && str_starts_with($title, "\xEF\xBB\xBF"))
				{
					// CSVWriter emits the file BOM separately from the first cell.
					$title = substr($title, 3);
				}

				return new Header(
					$header->getColumnIndex(),
					CellPolicy::protectCsvCell($title, CellKind::Text),
				);
			},
			$headers,
		);
	}

	/** Creates a protected output row without changing the source row or its values. */
	public function protectRow(Row $row): Row
	{
		if (!Feature::enabled(ExportCellProtection::class))
		{
			return $row;
		}

		$safeRow = new Row($row->getIndex());
		foreach ($row->getValues() as $value)
		{
			$columnIndex = $value->getColumnIndex();
			$safeRow->setValue(new RowValue(
				$columnIndex,
				CellPolicy::protectCsvCell((string)$value->getValue(), $this->getColumnKind($columnIndex)),
			));
		}

		return $safeRow;
	}

	private static function getImportFieldKind(ImportEntityFieldInterface $field): CellKind
	{
		if ($field instanceof UserField)
		{
			return self::getUserFieldKind($field->getUserFieldInfo() ?? []);
		}

		return match (true) {
			$field instanceof FactoryBasedField\Id,
			$field instanceof FactoryBasedField\Opportunity,
			$field instanceof FactoryBasedField\Company\Revenue,
			$field instanceof FactoryBasedField\Deal\Probability,
			$field instanceof Product\ProductPrice,
			$field instanceof Product\ProductQuantity => CellKind::Number,
			default => CellKind::Text,
		};
	}

	private static function getUserFieldKind(array $field): CellKind
	{
		return self::resolveKind($field['USER_TYPE_ID'] ?? '', ($field['MULTIPLE'] ?? null) !== 'N');
	}

	private static function resolveKind(string $type, bool $isMultiple): CellKind
	{
		return !$isMultiple && in_array($type, ['integer', 'double'], true) ? CellKind::Number : CellKind::Text;
	}
}
