<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tax;

use Bitrix\Catalog\Model\Vat;
use Bitrix\Catalog\VatTable;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

final class VatGridMutationService
{
	private const ALLOWED_FIELDS = ['NAME', 'RATE', 'ACTIVE', 'SORT', 'C_SORT'];

	public function updateSelectedRow(int $id, array $fields): Result
	{
		if ($id <= 0 || !Loader::includeModule('catalog') || $fields === [])
		{
			return $this->invalidFields();
		}

		foreach (array_keys($fields) as $field)
		{
			if (!in_array($field, self::ALLOWED_FIELDS, true))
			{
				return $this->invalidFields();
			}
		}

		if (array_key_exists('SORT', $fields) && array_key_exists('C_SORT', $fields))
		{
			return $this->invalidFields();
		}

		$current = VatTable::getRow([
			'select' => ['ID', 'EXCLUDE_VAT'],
			'filter' => ['=ID' => $id],
		]);
		if ($current === null)
		{
			return (new Result())->addError(new Error('VAT rate was not found.', 'VAT_NOT_FOUND'));
		}

		if ($current['EXCLUDE_VAT'] === 'Y' && array_key_exists('RATE', $fields))
		{
			return (new Result())->addError(new Error('Rate is unavailable for excluded VAT.', 'VAT_RATE_EXCLUDED'));
		}

		$normalized = [];
		foreach ($fields as $field => $value)
		{
			$field = $field === 'C_SORT' ? 'SORT' : $field;
			$normalizedValue = $this->normalizeField($field, $value);
			if ($normalizedValue === null)
			{
				return $this->invalidFields();
			}

			$normalized[$field] = $normalizedValue;
		}

		$result = Vat::update($id, $normalized);
		if (!$result->isSuccess())
		{
			return $result;
		}
		VatGridCache::clear();

		return (new Result())->setData(['updatedId' => $id]);
	}

	private function normalizeField(string $field, mixed $value): string|int|float|null
	{
		if ($field === 'NAME')
		{
			if (!is_string($value))
			{
				return null;
			}

			$name = trim($value);

			return $name !== '' && mb_strlen($name) <= 50 ? $name : null;
		}

		if ($field === 'ACTIVE')
		{
			return in_array($value, ['Y', 'N'], true) ? $value : null;
		}

		if ($field === 'SORT')
		{
			return $this->normalizeSort($value);
		}

		if ($field === 'RATE')
		{
			if (is_string($value))
			{
				$value = trim($value);
			}

			if (!is_numeric($value))
			{
				return null;
			}

			$rate = (float)$value;

			return is_finite($rate) && $rate >= 0 ? $rate : null;
		}

		return null;
	}

	private function normalizeSort(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= -2147483648 && $value <= 2147483647 ? $value : null;
		}

		if (!is_string($value))
		{
			return null;
		}

		$value = trim($value);
		if (preg_match('/^[+-]?[0-9]+$/D', $value) !== 1)
		{
			return null;
		}

		$isNegative = $value[0] === '-';
		$digits = ltrim(ltrim($value, '+-'), '0');
		if ($digits === '')
		{
			return 0;
		}

		$maximum = $isNegative ? '2147483648' : '2147483647';
		if (
			strlen($digits) > strlen($maximum)
			|| (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)
		)
		{
			return null;
		}

		return (int)($isNegative ? '-' . $digits : $digits);
	}

	private function invalidFields(): Result
	{
		return (new Result())->addError(new Error('Invalid VAT rate fields.', 'INVALID_VAT_FIELDS'));
	}
}
