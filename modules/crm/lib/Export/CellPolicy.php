<?php

namespace Bitrix\Crm\Export;

use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\ExportCellProtection;

final class CellPolicy
{
	/**
	 * Protects a final value before the existing CSV writer quotes it.
	 *
	 * @param string $value
	 * @param CellKind $kind
	 * @param FormattedMoneyContext|null $money
	 * @return string
	 */
	public static function protectCsvCell(
		string $value,
		CellKind $kind,
		?FormattedMoneyContext $money = null,
	): string
	{
		if (!Feature::enabled(ExportCellProtection::class))
		{
			return $value;
		}

		return self::needsMarker($value, $kind, $money) ? "'" . $value : $value;
	}

	/**
	 * Protects existing safe HTML without changing its escaping or markup.
	 *
	 * @param string $value
	 * @param CellKind $kind
	 * @param FormattedMoneyContext|null $money
	 * @param bool $isHeader
	 * @param bool $formatAsText
	 * @param bool $useTextFormatForProtection
	 * @return array{value: string, textStyle: bool}
	 */
	public static function prepareHtmlCell(
		string $value,
		CellKind $kind,
		?FormattedMoneyContext $money = null,
		bool $isHeader = false,
		bool $formatAsText = false,
		bool $useTextFormatForProtection = false,
	): array
	{
		if (!Feature::enabled(ExportCellProtection::class))
		{
			return ['value' => $value, 'textStyle' => false];
		}

		$visibleValue = self::getVisibleHtml($value);
		$needsMarker = self::needsMarker($visibleValue, $isHeader ? CellKind::Text : $kind, $money);

		return [
			'value' => $needsMarker && !$useTextFormatForProtection ? "'" . $value : $value,
			'textStyle' => $isHeader || $needsMarker || self::hasProtectedPrefix($visibleValue) || $formatAsText,
		];
	}

	private static function needsMarker(string $value, CellKind $kind, ?FormattedMoneyContext $money): bool
	{
		if (
			($kind === CellKind::Number && self::isNumber($value))
			|| ($kind === CellKind::FormattedMoney && self::isFormattedMoney($value, $money))
		)
		{
			return false;
		}

		return self::hasDangerousPrefix($value);
	}

	private static function hasDangerousPrefix(string $value): bool
	{
		if ($value === '' || $value[0] === "'")
		{
			return false;
		}

		return ord($value[0]) < 32
			|| preg_match('/\A[\x00-\x20]*(?:[=+\-@]|＝|＋|－|＠)/', $value) === 1;
	}

	private static function hasProtectedPrefix(string $value): bool
	{
		return str_starts_with($value, "'") && self::hasDangerousPrefix(substr($value, 1));
	}

	private static function getVisibleHtml(string $value): string
	{
		return html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private static function isNumber(string $value): bool
	{
		if (preg_match('/\A[+-]?(?:[0-9]+(?:[.,][0-9]+)?|[.,][0-9]+)(?:[eE][+-]?[0-9]+)?\z/', $value) === 1)
		{
			return true;
		}

		foreach ([' ', "\u{00A0}", "\u{202F}", "'", '.', ','] as $separator)
		{
			$group = preg_quote($separator, '/');
			$decimal = match ($separator) {
				'.' => ',',
				',' => '\.',
				default => '[.,]',
			};
			$pattern = '/\A[+-]?[0-9]{1,3}(?:' . $group . '[0-9]{3})+(?:' . $decimal . '[0-9]+)?\z/';
			if (preg_match($pattern, $value) === 1)
			{
				return true;
			}
		}

		return false;
	}

	private static function isFormattedMoney(string $value, ?FormattedMoneyContext $money): bool
	{
		if ($money === null || !is_finite($money->amount) || !class_exists(\CCurrencyLang::class))
		{
			return false;
		}

		$format = $money->formatSnapshot;
		if (
			$money->currencyId === ''
			|| ($format['CURRENCY'] ?? null) !== $money->currencyId
			|| !is_string($format['FORMAT_STRING'] ?? null)
			|| !is_string($format['DEC_POINT'] ?? null)
			|| !is_string($format['THOUSANDS_SEP'] ?? null)
			|| !in_array($format['HIDE_ZERO'] ?? null, ['Y', 'N'], true)
		)
		{
			return false;
		}

		$template = self::getVisibleHtml($format['FORMAT_STRING']);
		$decimalPoint = html_entity_decode($format['DEC_POINT'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$thousandsSeparator = html_entity_decode($format['THOUSANDS_SEP'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$templateChars = '[\p{L}\p{M}\p{Sc}. \x{00A0}\x{202F}]*';
		if (
			substr_count($template, '#') !== 1
			|| preg_match('/\A' . $templateChars . '#' . $templateChars . '\z/u', $template) !== 1
			|| !in_array($decimalPoint, ['.', ','], true)
			|| !in_array($thousandsSeparator, ['', '.', ',', ' ', "\u{00A0}", "\u{202F}", "'"], true)
			|| $decimalPoint === $thousandsSeparator
		)
		{
			return false;
		}

		$decimals = $format['DECIMALS'] ?? null;
		if (!is_int($decimals) && !(is_string($decimals) && preg_match('/\A[0-9]+\z/', $decimals) === 1))
		{
			return false;
		}
		if ($decimals < 0 || $decimals > PHP_INT_MAX)
		{
			return false;
		}

		$decimals = (int)$decimals;
		if ($format['HIDE_ZERO'] === 'Y' && round($money->amount, $decimals) === round($money->amount, 0))
		{
			$decimals = 0;
		}
		if ($decimals > strlen($value))
		{
			return false;
		}

		// Resolve hide-zero locally so the policy never changes the global formatter mode.
		$format['DECIMALS'] = $decimals;
		$format['HIDE_ZERO'] = 'N';
		$formattedNumber = \CCurrencyLang::formatValue($money->amount, $format, false);
		$number = html_entity_decode($formattedNumber, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		if (!self::isMoneyNumber($number, $decimalPoint, $thousandsSeparator, $money->currencyId))
		{
			return false;
		}

		$expectedValue = str_replace('#', $number, $template);
		if ($value === $expectedValue)
		{
			return true;
		}

		$formattedValue = strip_tags(\CCurrencyLang::applyTemplate($formattedNumber, $format['FORMAT_STRING']));

		return $value === $formattedValue && self::getVisibleHtml($formattedValue) === $expectedValue;
	}

	private static function isMoneyNumber(
		string $value,
		string $decimalPoint,
		string $thousandsSeparator,
		string $currencyId,
	): bool
	{
		$integer = '[0-9]+';
		if ($thousandsSeparator !== '')
		{
			$separator = preg_quote($thousandsSeparator, '/');
			$grouped = '[0-9]{1,3}(?:' . $separator . '[0-9]{3})+';
			if ($currencyId === 'INR')
			{
				$grouped .= '|[0-9]{1,2}(?:' . $separator . '[0-9]{2})*' . $separator . '[0-9]{3}';
			}
			$integer = '(?:[0-9]+|' . $grouped . ')';
		}

		return preg_match('/\A-?' . $integer . '(?:' . preg_quote($decimalPoint, '/') . '[0-9]+)?\z/', $value) === 1;
	}
}
