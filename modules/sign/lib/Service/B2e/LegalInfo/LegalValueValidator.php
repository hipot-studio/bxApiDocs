<?php

namespace Bitrix\Sign\Service\B2e\LegalInfo;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Web\Uri;
use Bitrix\Sign\Helper\InnValidator;
use Bitrix\Sign\Helper\SnilsValidator;
use Bitrix\Sign\Item\B2e\LegalInfo\LegalFieldDescriptor;
use Bitrix\Sign\Item\B2e\LegalInfo\LegalValueCheckResult;
use Bitrix\Sign\Type\B2e\LegalInfo\FieldErrorCode;
use Bitrix\Sign\Type\B2e\LegalInfo\ValueFormat;
use Bitrix\Sign\Type\FieldType;

/**
 * Checks the values of the legal fields against the formats of the fields. Every field is judged on
 * its own, and an error names the field and the reason only, never the value.
 */
final class LegalValueValidator
{
	private const MAX_STRING_LENGTH = 2000;
	private const MAX_ADDRESS_PART_LENGTH = 500;
	private const ADDRESS_LINE_KEY = 'ADDRESS_2';
	// the address field stores "text|latitude;longitude|id" and splits the stored value by it
	private const STORED_ADDRESS_SEPARATOR = '|';

	/**
	 * @param array<string, mixed> $values
	 */
	public function check(array $values, LegalFieldCatalog $catalog): LegalValueCheckResult
	{
		$normalized = [];
		$errors = [];
		foreach ($values as $fieldCode => $value)
		{
			$fieldCode = (string)$fieldCode;
			$outcome = $this->checkValue($catalog->getByCode($fieldCode), $value);
			if ($outcome instanceof FieldErrorCode)
			{
				$errors[$fieldCode] = $outcome;
			}
			else
			{
				$normalized[$fieldCode] = $outcome;
			}
		}

		return new LegalValueCheckResult($normalized, $errors);
	}

	/**
	 * @return mixed|FieldErrorCode the value to store, or the reason it is refused
	 */
	private function checkValue(?LegalFieldDescriptor $descriptor, mixed $value): mixed
	{
		if ($descriptor === null)
		{
			return FieldErrorCode::UNKNOWN;
		}

		$format = $descriptor->format;
		if (!$descriptor->writable || $format === null || $format === ValueFormat::FULL_NAME)
		{
			return FieldErrorCode::READ_ONLY;
		}

		if ($value === null)
		{
			return FieldErrorCode::EMPTY;
		}

		if (!$this->hasAcceptedShape($format, $value))
		{
			return FieldErrorCode::INVALID_TYPE;
		}

		if ($this->isEmpty($value))
		{
			return FieldErrorCode::EMPTY;
		}

		return match ($format)
		{
			ValueFormat::STRING => $this->checkString($value),
			ValueFormat::URL => $this->checkUrl($value),
			ValueFormat::SNILS => $this->checkSnils($value),
			ValueFormat::INN => $this->checkInn($value),
			ValueFormat::DATE => $this->checkDate($value),
			ValueFormat::ADDRESS => $this->checkAddress($value),
			ValueFormat::ENUMERATION => $this->checkOption($value, $descriptor->options ?? []),
		};
	}

	private function hasAcceptedShape(ValueFormat $format, mixed $value): bool
	{
		return match ($format)
		{
			ValueFormat::ENUMERATION => is_int($value) || $this->isUtf8String($value),
			ValueFormat::ADDRESS => $this->isUtf8String($value) || (is_array($value) && $this->isUtf8Array($value)),
			default => $this->isUtf8String($value),
		};
	}

	private function isUtf8String(mixed $value): bool
	{
		return is_string($value) && mb_check_encoding($value, 'UTF-8');
	}

	private function isUtf8Array(array $value): bool
	{
		foreach ($value as $key => $item)
		{
			if (is_string($key) && !mb_check_encoding($key, 'UTF-8'))
			{
				return false;
			}

			if (is_string($item) && !mb_check_encoding($item, 'UTF-8'))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * White space alone is no value; every format drops it at the edges and keeps it inside.
	 */
	private function isEmpty(mixed $value): bool
	{
		return (is_string($value) && $this->trimValue($value) === '') || $value === [];
	}

	private function trimValue(string $value): string
	{
		return preg_replace('/\A[\s\p{Z}\x{0085}\x{0000}]+|[\s\p{Z}\x{0085}\x{0000}]+\z/u', '', $value)
			?? trim($value)
		;
	}

	private function checkString(string $value): string|FieldErrorCode
	{
		$value = $this->trimValue($value);

		return mb_strlen($value) <= self::MAX_STRING_LENGTH ? $value : FieldErrorCode::INVALID_VALUE;
	}

	private function checkUrl(string $value): string|FieldErrorCode
	{
		$value = $this->trimValue($value);
		if (
			mb_strlen($value) > self::MAX_STRING_LENGTH
			|| !preg_match('/\Ahttps?:\/\/[^\s\p{Z}\p{Cc}]+\z/iu', $value)
		)
		{
			return FieldErrorCode::INVALID_URL;
		}

		$parts = parse_url($value);
		if ($parts === false || ($parts['host'] ?? '') === '')
		{
			return FieldErrorCode::INVALID_URL;
		}

		$normalized = $value;
		if (preg_match('/[^\x00-\x7F]/', $parts['host']))
		{
			if (preg_match('/(?:\A|\.)-|-(?:\.|\z)/', $parts['host']))
			{
				return FieldErrorCode::INVALID_URL;
			}

			$host = (new Uri($value))->convertToPunycode();
			if (!is_string($host))
			{
				return FieldErrorCode::INVALID_URL;
			}

			$hostOffset = strlen($parts['scheme']) + 3;
			if (isset($parts['user']))
			{
				$hostOffset += strlen($parts['user']) + 1;
				if (isset($parts['pass']))
				{
					$hostOffset += strlen($parts['pass']) + 1;
				}
			}
			$normalized = substr_replace($value, $host, $hostOffset, strlen($parts['host']));
		}

		// Encode Unicode only, preserving existing escapes and ASCII component delimiters.
		$encodeUnicode = static fn(array $matches): string => Uri::urnEncode($matches[0]);
		$normalized = preg_replace_callback(
			'/[^\x00-\x7F]+/u',
			$encodeUnicode,
			$normalized,
		);
		if ($normalized === null)
		{
			return FieldErrorCode::INVALID_URL;
		}

		$structuralValue = $normalized;
		$userInfo = ($parts['user'] ?? '') . (isset($parts['pass']) ? ':' . $parts['pass'] : '');
		if (preg_match('/[^\x00-\x7F]/', $userInfo))
		{
			$userInfo = preg_replace_callback('/[^\x00-\x7F]+/u', $encodeUnicode, $userInfo);
			if ($userInfo === null || !preg_match('/\A(?:[a-z0-9._~!$&\'()*+,;=:-]|%[a-f0-9]{2})*\z/i', $userInfo))
			{
				return FieldErrorCode::INVALID_URL;
			}

			// PHP's URL filter refuses escaped Unicode userinfo even though its URI syntax is valid.
			$structuralValue = substr_replace($normalized, '', strlen($parts['scheme']) + 3, strlen($userInfo) + 1);
		}
		if (filter_var($structuralValue, FILTER_VALIDATE_URL) === false)
		{
			return FieldErrorCode::INVALID_URL;
		}

		return $value;
	}

	private function checkSnils(string $value): string|FieldErrorCode
	{
		$value = $this->trimValue($value);
		$validator = new SnilsValidator($value);
		if (!preg_match('/\A[\d\s-]+\z/', $value) || !$validator->isValid())
		{
			return FieldErrorCode::INVALID_SNILS;
		}

		return $validator->getNormalizedValue();
	}

	private function checkInn(string $value): string|FieldErrorCode
	{
		$validator = new InnValidator($this->trimValue($value));

		return $validator->isValid() ? $validator->getNormalizedValue() : FieldErrorCode::INVALID_INN;
	}

	/**
	 * The date object is built from the checked parts only: its constructor quotes a value it can not
	 * parse in the text of its exception.
	 */
	private function checkDate(string $value): Date|FieldErrorCode
	{
		if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $this->trimValue($value), $matches))
		{
			return FieldErrorCode::INVALID_DATE;
		}

		[, $year, $month, $day] = array_map('intval', $matches);
		if (!checkdate($month, $day, $year))
		{
			return FieldErrorCode::INVALID_DATE;
		}

		return new Date(sprintf('%04d-%02d-%02d', $year, $month, $day), 'Y-m-d');
	}

	/**
	 * @return array<string, string>|FieldErrorCode parts of the address by the keys of FieldType::ADDRESS_SUBFIELD_MAP
	 */
	private function checkAddress(string|array $value): array|FieldErrorCode
	{
		if (is_string($value))
		{
			$value = $this->trimValue($value);

			return $this->isAddressPartStorable($value)
				? [self::ADDRESS_LINE_KEY => $value]
				: FieldErrorCode::INVALID_ADDRESS
			;
		}

		$parts = [];
		foreach ($value as $key => $part)
		{
			if (!is_string($key) || !isset(FieldType::ADDRESS_SUBFIELD_MAP[$key]) || !is_string($part))
			{
				return FieldErrorCode::INVALID_ADDRESS;
			}

			$part = $this->trimValue($part);
			if ($part === '')
			{
				continue;
			}

			if (!$this->isAddressPartStorable($part))
			{
				return FieldErrorCode::INVALID_ADDRESS;
			}

			$parts[$key] = $part;
		}

		return $parts === [] ? FieldErrorCode::INVALID_ADDRESS : $parts;
	}

	private function isAddressPartStorable(string $part): bool
	{
		return mb_strlen($part) <= self::MAX_ADDRESS_PART_LENGTH
			&& !str_contains($part, self::STORED_ADDRESS_SEPARATOR)
		;
	}

	/**
	 * @param list<array{id: int, value: string}> $options
	 */
	private function checkOption(int|string $value, array $options): int|FieldErrorCode
	{
		if (is_string($value))
		{
			$value = $this->trimValue($value);
			if (!preg_match('/\A\d{1,10}\z/', $value))
			{
				return FieldErrorCode::INVALID_OPTION;
			}

			$value = (int)$value;
		}

		return in_array($value, array_column($options, 'id'), true) ? $value : FieldErrorCode::INVALID_OPTION;
	}
}
