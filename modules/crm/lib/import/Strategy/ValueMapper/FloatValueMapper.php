<?php

namespace Bitrix\Crm\Import\Strategy\ValueMapper;

use Bitrix\Crm\Import\Dto\Entity\FieldBindings;
use Bitrix\Crm\Import\Result\FieldProcessResult;

final class FloatValueMapper
{
	public function __construct(
		private readonly string $fieldId,
	)
	{
	}

	public function process(array &$importItemFields, FieldBindings $fieldBindings, array $row): FieldProcessResult
	{
		$columnIndex = $fieldBindings->getColumnIndexByFieldId($this->fieldId);
		if ($columnIndex === null)
		{
			return FieldProcessResult::skip();
		}

		$value = $row[$columnIndex] ?? null;
		if (empty($value))
		{
			return FieldProcessResult::skip();
		}

		$number = self::parse($value);
		if ($number === null)
		{
			return FieldProcessResult::skip();
		}

		$importItemFields[$this->fieldId] = $number;

		return FieldProcessResult::success();
	}

	/**
	 * Understands a decimal comma and thousands groups of three digits, separated by spaces ("1 234,56")
	 * or by a mark that differs from the last separator ("1.234,56", "1,234.56"). Anything else is not a number.
	 */
	public static function parse(mixed $value): ?float
	{
		if (!is_string($value) && !is_int($value) && !is_float($value))
		{
			return null;
		}

		if (is_numeric($value))
		{
			return (float)$value;
		}

		$value = trim(str_replace(["\u{00A0}", "\u{202F}", "\u{2009}"], ' ', (string)$value));

		if (preg_match('/^-?\d{1,3}( \d{3})+([.,]\d+)?$/', $value))
		{
			$value = str_replace(' ', '', $value);
		}

		if (preg_match('/^-?(\d*[.,])?\d+$/', $value))
		{
			return (float)str_replace(',', '.', $value);
		}

		if (preg_match('/^-?\d{1,3}(\.\d{3})+,\d+$/', $value))
		{
			return (float)str_replace(['.', ','], ['', '.'], $value);
		}

		if (preg_match('/^-?\d{1,3}(,\d{3})+\.\d+$/', $value))
		{
			return (float)str_replace(',', '', $value);
		}

		return null;
	}
}
