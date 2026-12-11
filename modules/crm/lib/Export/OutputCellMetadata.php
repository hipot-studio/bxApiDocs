<?php

namespace Bitrix\Crm\Export;

use Bitrix\Sale\Internals\OrderTable;

final class OutputCellMetadata
{
	private const ORDER_MONEY_FIELDS = [
		'SUM' => 'PRICE',
		'SUM_PAID' => 'SUM_PAID',
		'DISCOUNT_VALUE' => 'DISCOUNT_VALUE',
		'PRICE_DELIVERY' => 'PRICE_DELIVERY',
		'TAX_VALUE' => 'TAX_VALUE',
	];

	private array $kinds = [];
	private array $currencyFormats = [];

	/** Returns order metadata adjusted for the final list serializer branches. */
	public static function forOrder(array $userFields = []): self
	{
		$metadata = new self();
		foreach (OrderTable::getEntity()->getFields() as $field)
		{
			$metadata->kinds[$field->getName()] = self::resolveKind($field->getDataType());
		}
		$metadata->kinds['PERSON_TYPE_ID'] = CellKind::Number;
		foreach (self::ORDER_MONEY_FIELDS as $fieldName => $rawFieldName)
		{
			$metadata->kinds[$fieldName] = CellKind::FormattedMoney;
		}
		foreach ([
			'USER', 'CREATED_BY', 'EMP_PAYED_ID', 'EMP_CANCELED_ID', 'EMP_STATUS_ID',
			'EMP_ALLOW_DELIVERY_ID', 'EMP_DEDUCTED_ID', 'PAY_SYSTEM_ID', 'RESPONSIBLE_BY',
			'RESPONSIBLE', 'STATUS_ID', 'CURRENCY', 'ACTIVITY_ID', 'PROPS', 'BASKET', 'PAYMENT', 'SHIPMENT',
		] as $fieldName)
		{
			$metadata->kinds[$fieldName] = CellKind::Text;
		}
		foreach ($userFields as $fieldName => $field)
		{
			$metadata->kinds[$fieldName] = ($field['MULTIPLE'] ?? 'N') === 'Y'
				? CellKind::Text
				: self::resolveKind($field['USER_TYPE_ID'] ?? '');
		}

		return $metadata;
	}

	/** Returns the semantic kind of a final order column. */
	public function getKind(string $fieldName, bool $isHtml = false): CellKind
	{
		if ($isHtml && in_array($fieldName, [
			'EMP_PAYED_ID', 'EMP_CANCELED_ID', 'EMP_STATUS_ID', 'EMP_ALLOW_DELIVERY_ID',
		], true))
		{
			return CellKind::Number;
		}

		return $this->kinds[$fieldName] ?? CellKind::Text;
	}

	/** Captures only the selected monetary values before order formatting overwrites them. */
	public function getOrderMoneyContexts(array $rawValues, array $selectedFields): array
	{
		$contexts = [];
		foreach ($selectedFields as $fieldName)
		{
			if (isset(self::ORDER_MONEY_FIELDS[$fieldName]))
			{
				$contexts[$fieldName] = $this->getMoneyContext(
					$rawValues[self::ORDER_MONEY_FIELDS[$fieldName]] ?? null,
					(string)($rawValues['CURRENCY'] ?? ''),
				);
			}
			elseif ($this->getKind($fieldName) === CellKind::FormattedMoney)
			{
				$contexts[$fieldName] = $this->getStoredMoneyContext($rawValues[$fieldName] ?? null);
			}
		}

		return $contexts;
	}

	/** Builds a context from the typed money user field storage representation. */
	public function getStoredMoneyContext(mixed $value): ?FormattedMoneyContext
	{
		if (!is_string($value))
		{
			return null;
		}
		$parts = explode('|', $value);

		return count($parts) === 2 ? $this->getMoneyContext($parts[0], $parts[1], false) : null;
	}

	/** Builds provenance from a raw amount and the formatter's effective hide-zero mode. */
	public function getMoneyContext(
		mixed $amount,
		string $currencyId,
		bool $useHideZero = true,
	): ?FormattedMoneyContext
	{
		if (
			!is_int($amount) && !is_float($amount)
			&& !(is_string($amount) && preg_match('/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/', $amount) === 1)
		)
		{
			return null;
		}
		if ($currencyId === '')
		{
			return null;
		}
		if (!array_key_exists($currencyId, $this->currencyFormats))
		{
			$this->currencyFormats[$currencyId] = \CCrmCurrency::GetCurrencyFormatParams($currencyId);
		}
		$format = $this->currencyFormats[$currencyId];
		if (!$useHideZero)
		{
			$format['HIDE_ZERO'] = 'N';
		}

		return new FormattedMoneyContext((float)$amount, $currencyId, $format);
	}

	private static function resolveKind(string $type): CellKind
	{
		return match ($type) {
			'integer', 'float', 'double' => CellKind::Number,
			'money' => CellKind::FormattedMoney,
			default => CellKind::Text,
		};
	}
}
