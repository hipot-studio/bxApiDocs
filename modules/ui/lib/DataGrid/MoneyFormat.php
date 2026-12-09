<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Loader;

/**
 * A sum as the currency module writes it, given to the client in pieces: the amount and the sign of its
 * currency, which the cell draws quieter. The pieces come from the template of the currency, not from
 * parsing the formatted text, so they hold in any culture.
 */
final class MoneyFormat
{
	public static function toValue(float $amount, string $currency): array
	{
		if ($currency === '' || !Loader::includeModule('currency'))
		{
			return Value::money($amount, $currency, $amount . ($currency !== '' ? ' ' . $currency : ''));
		}

		$text = self::decode(\CCurrencyLang::CurrencyFormat($amount, $currency, true));
		$format = \CCurrencyLang::GetFormatDescription($currency);
		$template = $format['TEMPLATE']['PARTS'] ?? [];
		$index = (int)($format['TEMPLATE']['VALUE_INDEX'] ?? 0);
		if (($template[$index] ?? null) !== '#')
		{
			return Value::money($amount, $currency, $text);
		}

		$before = self::decode(implode('', array_slice($template, 0, $index)));
		$after = self::decode(implode('', array_slice($template, $index + 1)));
		$number = self::decode(\CCurrencyLang::formatValue($amount, $format, false));

		// A handler of the CurrencyFormat event may write the sum its own way: then it stays whole.
		if ($before . $number . $after !== $text)
		{
			return Value::money($amount, $currency, $text);
		}

		$parts = array_values(array_filter(
			[
				['text' => $before, 'currency' => true],
				['text' => $number],
				['text' => $after, 'currency' => true],
			],
			static fn(array $part): bool => $part['text'] !== '',
		));

		return Value::money($amount, $currency, $text, $parts);
	}

	private static function decode(string $html): string
	{
		return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}
