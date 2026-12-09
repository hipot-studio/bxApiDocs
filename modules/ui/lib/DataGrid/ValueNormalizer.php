<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Brings a value the client sent for a cell to the type of its field, or rejects it with
 * a message for the user. Form data arrives as strings, so numbers, flags and dates are
 * accepted in their string forms too.
 */
final class ValueNormalizer
{
	private const MAX_TEXT_LENGTH = 255;
	private const PHONE_PATTERN = '/^\+?[\d\s()\-]{3,32}$/';
	/** 1000-01-01 and 9999-12-31 23:59:59 UTC, the range a DATETIME column keeps. */
	private const MIN_TIMESTAMP = -30610224000;
	private const MAX_TIMESTAMP = 253402300799;

	/**
	 * @throws InvalidValueException
	 */
	public function normalize(Field $field, mixed $value): mixed
	{
		return match ($field->type)
		{
			CellType::Text => $this->text($value, false),
			CellType::Title => $this->text($value, true),
			CellType::Phone => $this->phone($value),
			CellType::Email => $this->email($value),
			CellType::Number => $this->number($value),
			CellType::Percent => $this->percent($value),
			CellType::Money => $this->money($field, $value),
			CellType::Date, CellType::DateTime, CellType::Deadline => $this->timestamp($value),
			CellType::Boolean, CellType::Switch => $this->boolean($value),
			CellType::Enum, CellType::Stage => $this->option($field, $value),
			CellType::User => $this->userId($value),
			default => throw $this->error('UI_DATA_GRID_FIELD_NOT_EDITABLE'),
		};
	}

	private function text(mixed $value, bool $required): string
	{
		if (!is_scalar($value) && $value !== null)
		{
			throw $this->error('UI_DATA_GRID_VALUE_INVALID');
		}

		$text = trim((string)$value);
		if ($required && $text === '')
		{
			throw $this->error('UI_DATA_GRID_VALUE_REQUIRED');
		}

		if (mb_strlen($text) > self::MAX_TEXT_LENGTH)
		{
			throw $this->error('UI_DATA_GRID_VALUE_TOO_LONG', ['#MAX#' => self::MAX_TEXT_LENGTH]);
		}

		return $text;
	}

	private function phone(mixed $value): string
	{
		$phone = $this->text($value, false);
		if ($phone !== '' && !preg_match(self::PHONE_PATTERN, $phone))
		{
			throw $this->error('UI_DATA_GRID_VALUE_PHONE');
		}

		return $phone;
	}

	private function email(mixed $value): string
	{
		$email = $this->text($value, false);
		if ($email !== '' && !check_email($email))
		{
			throw $this->error('UI_DATA_GRID_VALUE_EMAIL');
		}

		return $email;
	}

	private function number(mixed $value): ?float
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		if (is_string($value))
		{
			$value = str_replace([' ', ','], ['', '.'], $value);
		}

		if (!is_numeric($value) || !is_finite((float)$value))
		{
			throw $this->error('UI_DATA_GRID_VALUE_NUMBER');
		}

		return (float)$value;
	}

	private function percent(mixed $value): ?float
	{
		try
		{
			$percent = $this->number($value);
		}
		catch (InvalidValueException)
		{
			throw $this->error('UI_DATA_GRID_VALUE_PERCENT');
		}

		if ($percent !== null && ($percent < 0 || $percent > 100))
		{
			throw $this->error('UI_DATA_GRID_VALUE_PERCENT');
		}

		return $percent;
	}

	/**
	 * @return array{amount: float, currency: string}
	 */
	private function money(Field $field, mixed $value): array
	{
		if (!is_array($value))
		{
			throw $this->error('UI_DATA_GRID_VALUE_NUMBER');
		}

		$amount = $this->number($value['amount'] ?? null);
		if ($amount === null)
		{
			throw $this->error('UI_DATA_GRID_VALUE_NUMBER');
		}

		$currency = is_string($value['currency'] ?? null) ? $value['currency'] : '';
		if (!$field->acceptsCurrency($currency))
		{
			throw $this->error('UI_DATA_GRID_VALUE_CURRENCY');
		}

		return [
			'amount' => $amount,
			'currency' => $currency,
		];
	}

	/**
	 * A moment the client sends as a Unix timestamp, negative before 1970.
	 *
	 * @return int|null null for a value that is not one
	 */
	public static function parseTimestamp(mixed $value): ?int
	{
		$timestamp = match (true)
		{
			is_int($value) => $value,
			is_string($value) && preg_match('/^-?\d{1,12}$/', $value) === 1 => (int)$value,
			default => null,
		};

		return $timestamp !== null && $timestamp >= self::MIN_TIMESTAMP && $timestamp <= self::MAX_TIMESTAMP
			? $timestamp
			: null;
	}

	private function timestamp(mixed $value): ?int
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		return self::parseTimestamp($value) ?? throw $this->error('UI_DATA_GRID_VALUE_DATE');
	}

	/**
	 * A flag in any of the forms the client sends it: a boolean, 1/0, Y/N or true/false.
	 *
	 * @return bool|null null for a value that is not a flag
	 */
	public static function parseFlag(mixed $value): ?bool
	{
		if (is_bool($value))
		{
			return $value;
		}

		return match (is_scalar($value) ? strtolower((string)$value) : null)
		{
			'1', 'y', 'true' => true,
			'0', 'n', 'false' => false,
			default => null,
		};
	}

	private function boolean(mixed $value): bool
	{
		return self::parseFlag($value) ?? throw $this->error('UI_DATA_GRID_VALUE_INVALID');
	}

	private function option(Field $field, mixed $value): string
	{
		$id = is_scalar($value) ? (string)$value : '';
		if ($field->getOption($id) === null)
		{
			throw $this->error('UI_DATA_GRID_VALUE_OPTION');
		}

		return $id;
	}

	private function userId(mixed $value): int
	{
		$id = is_numeric($value) ? (int)$value : 0;
		if ($id <= 0 || (string)$id !== trim((string)$value))
		{
			throw $this->error('UI_DATA_GRID_VALUE_USER');
		}

		return $id;
	}

	/**
	 * A message of the grid for the user, for data sources that reject a value on their own.
	 */
	public static function message(string $code, array $replacements = []): string
	{
		return (string)Loc::getMessage($code, $replacements);
	}

	private function error(string $code, array $replacements = []): InvalidValueException
	{
		return new InvalidValueException(self::message($code, $replacements));
	}
}
