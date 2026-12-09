<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\LastValues;

use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\FieldType;
use Bitrix\Main\ObjectException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

class ReplayValueNormalizer
{
	private const STORED_DATE_FORMAT = 'Y-m-d';
	private const OFFSET_PATTERN = '/\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?\s*(?:Z|[+-]\d{2}:?\d{2})$/i';
	private const USER_PATTERN = '/^(?:user_)?([1-9][0-9]*)$/D';
	private const GROUP_PATTERN = '/^group_[a-z0-9_]+$/iD';

	/**
	 * @throws \UnexpectedValueException
	 */
	public function normalize(mixed $value, string $baseType, bool $multiple): mixed
	{
		if ($multiple)
		{
			return $this->normalizeMultiple($value, $baseType);
		}
		if ($value === null || $value === '')
		{
			return $value;
		}
		if (is_array($value))
		{
			throw new \UnexpectedValueException('A single replay value cannot be an array');
		}

		$normalized = match ($baseType)
		{
			FieldType::BOOL => $this->normalizeBool($value),
			FieldType::DATETIME => $this->normalizeDateTime($value),
			FieldType::DATE => $this->normalizeDate($value),
			FieldType::INT => $this->normalizeInt($value),
			FieldType::DOUBLE => $this->normalizeDouble($value),
			FieldType::USER => $this->normalizeUser($value),
			FieldType::ENTITYSELECTOR => is_int($value) || is_string($value) ? $value : null,
			default => is_scalar($value) ? $value : null,
		};
		if ($normalized === null)
		{
			throw new \UnexpectedValueException('The replay value does not match its field type');
		}

		return $normalized;
	}

	/**
	 * @throws \UnexpectedValueException
	 */
	public function toFormValue(mixed $value, string $baseType, bool $multiple, bool $wallClock = false): mixed
	{
		$value = $this->normalize($value, $baseType, $multiple);
		if ($multiple)
		{
			return array_map(
				fn(mixed $item): mixed => $this->toSingleFormValue($item, $baseType, $wallClock),
				$value,
			);
		}

		return $value === null || $value === '' ? $value : $this->toSingleFormValue($value, $baseType, $wallClock);
	}

	private function normalizeMultiple(mixed $value, string $baseType): array
	{
		$items = is_array($value) ? array_values($value) : [$value];
		if ($baseType === FieldType::BOOL)
		{
			$items = array_map(fn(mixed $item): mixed => is_bool($item) ? $this->normalizeBool($item) : $item, $items);
		}
		$items = array_values(array_filter($items, static fn(mixed $item): bool => !\CBPHelper::isEmptyValue($item)));
		if ($baseType !== FieldType::USER)
		{
			return array_map(fn(mixed $item): mixed => $this->normalize($item, $baseType, false), $items);
		}

		$users = [];
		foreach ($items as $item)
		{
			$user = is_array($item) ? null : $this->normalizeUser($item);
			if ($user !== null)
			{
				$users[] = $user;
			}
		}
		if ($users === [] && $items !== [])
		{
			throw new \UnexpectedValueException('The replay value holds no user reference');
		}

		return $users;
	}

	private function normalizeBool(mixed $value): ?string
	{
		if (is_bool($value))
		{
			return $value ? 'Y' : 'N';
		}
		if (in_array($value, ['Y', 'y', '1', 1], true))
		{
			return 'Y';
		}

		return in_array($value, ['N', 'n', '0', 0], true) ? 'N' : null;
	}

	private function normalizeDateTime(mixed $value): ?string
	{
		$moment = match (true)
		{
			$value instanceof Value\Date, $value instanceof Date, $value instanceof \DateTimeInterface
				=> $value->getTimestamp(),
			is_string($value) => $this->parseMoment($value),
			default => null,
		};

		return $moment === null ? null : date(DATE_ATOM, $moment);
	}

	private function parseMoment(string $value): ?int
	{
		if (Value\Date::isSerialized($value))
		{
			return (new Value\DateTime($value))->getTimestamp();
		}
		if (preg_match(self::OFFSET_PATTERN, $value))
		{
			return $this->parseGeneral($value)?->getTimestamp();
		}

		try
		{
			return (new DateTime($value))->getTimestamp();
		}
		catch (ObjectException)
		{
			return $this->parseGeneral($value)?->getTimestamp();
		}
	}

	private function normalizeDate(mixed $value): ?string
	{
		if ($value instanceof Value\Date)
		{
			return $value->getTimestamp() === null
				? null
				: date(self::STORED_DATE_FORMAT, $value->getTimestamp() + (int)$value->getOffset())
			;
		}
		if ($value instanceof Date || $value instanceof \DateTimeInterface)
		{
			return $value->format(self::STORED_DATE_FORMAT);
		}
		if (!is_string($value))
		{
			return null;
		}
		if (Value\Date::isSerialized($value))
		{
			return $this->normalizeDate(new Value\Date($value));
		}
		$stored = \DateTimeImmutable::createFromFormat('!' . self::STORED_DATE_FORMAT, $value);
		if ($stored && $stored->format(self::STORED_DATE_FORMAT) === $value)
		{
			return $value;
		}

		try
		{
			return (new Date($value))->format(self::STORED_DATE_FORMAT);
		}
		catch (ObjectException)
		{
			return $this->parseGeneral($value)?->format(self::STORED_DATE_FORMAT);
		}
	}

	private function parseGeneral(string $value): ?\DateTimeImmutable
	{
		try
		{
			return new \DateTimeImmutable($value);
		}
		catch (\Exception)
		{
			return null;
		}
	}

	private function normalizeInt(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value;
		}
		if (!(is_string($value) || is_float($value)) || !is_numeric($value))
		{
			return null;
		}
		$number = (float)$value;

		return is_finite($number) && floor($number) === $number && abs($number) <= PHP_INT_MAX ? (int)$number : null;
	}

	private function normalizeDouble(mixed $value): ?float
	{
		if (is_string($value) && !is_numeric($value))
		{
			$value = str_replace(',', '.', $value);
		}
		if (!is_numeric($value) || !is_finite((float)$value))
		{
			return null;
		}

		return (float)$value;
	}

	private function normalizeUser(mixed $value): ?string
	{
		if (!is_int($value) && !is_string($value))
		{
			return null;
		}
		$value = trim((string)$value);
		if (preg_match(self::USER_PATTERN, $value, $match))
		{
			return 'user_' . $match[1];
		}

		return preg_match(self::GROUP_PATTERN, $value) ? $value : null;
	}

	private function toSingleFormValue(mixed $value, string $baseType, bool $wallClock): mixed
	{
		return match ($baseType)
		{
			FieldType::DATETIME => $this->toFormDateTime($value, $wallClock),
			FieldType::DATE => (new Date($value, self::STORED_DATE_FORMAT))->format(Date::getFormat()),
			default => $value,
		};
	}

	private function toFormDateTime(string $value, bool $wallClock): string
	{
		$moment = DateTime::createFromTimestamp((new \DateTimeImmutable($value))->getTimestamp());

		return ($wallClock ? $moment : $moment->toUserTime())->format(DateTime::getFormat());
	}
}
