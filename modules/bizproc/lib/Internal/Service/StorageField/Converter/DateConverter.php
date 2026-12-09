<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StorageField\Converter;

use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\FieldType;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

class DateConverter implements TypeConverterInterface
{
	protected const FORMAT = 'Y-m-d';
	// UTC+14 and UTC-12 are 26 hours apart, and the offset is the user time minus the server time
	private const MAX_USER_OFFSET = 26 * 3600;

	public static function getType(): string
	{
		return FieldType::DATE;
	}

	public function toStorage(mixed $value): mixed
	{
		if (!isset($value) || $value === '')
		{
			return $value;
		}

		$timestamp = $this->resolveTimestamp($value);

		if ($timestamp !== null)
		{
			return Date::createFromTimestamp($timestamp)->format(static::FORMAT);
		}

		return null;
	}

	public function fromStorage(mixed $value): mixed
	{
		if (!isset($value) || $value === '')
		{
			return $value;
		}

		if ($value instanceof Value\Date)
		{
			return $value;
		}

		if ($value instanceof Value\DateTime)
		{
			return $value;
		}

		if (!is_string($value))
		{
			return $value;
		}

		$ts = strtotime($value);
		if ($ts === false)
		{
			return $value;
		}

		$ts = $this->applyViewerOffset($ts);

		return $this->createValueObject($ts);
	}

	/**
	 * A pure date has no time-of-day (it is always 00:00:00 of the day), so the viewer
	 * timezone must not shift it onto an adjacent day. Overridden for datetime values.
	 */
	protected function applyViewerOffset(int $timestamp): int
	{
		return $timestamp;
	}

	protected function getViewerOffset(): int
	{
		return (int)\CTimeZone::GetOffset();
	}

	protected function createValueObject(int $timestamp): Value\Date
	{
		return new Value\Date($timestamp);
	}

	protected function resolveTimestamp(mixed $value): ?int
	{
		if ($value instanceof Value\DateTime)
		{
			return $value->getTimestamp();
		}

		if ($value instanceof Value\Date)
		{
			return $this->getWallDateTimestamp($value);
		}

		if (Value\Date::isSerialized($value))
		{
			$serialized = $this->normalizeSerialized($value);

			if ($this->hasTimeOfDay($serialized))
			{
				return (new Value\DateTime($serialized))->getTimestamp();
			}

			return $this->getWallDateTimestamp(new Value\Date($serialized));
		}

		return $this->resolvePlainStringTimestamp($value);
	}

	protected function resolvePlainStringTimestamp(mixed $value): ?int
	{
		if (is_string($value))
		{
			$ts = strtotime($value);

			return $ts !== false ? $ts : null;
		}

		return null;
	}

	/**
	 * Trims the date part of a serialized value. An offset beyond the widest pair of timezones is not
	 * a timezone offset and would overflow the timestamp arithmetic of the value objects, so it is rejected.
	 *
	 * @throws ArgumentOutOfRangeException
	 */
	protected function normalizeSerialized(string $value): string
	{
		preg_match(Value\Date::SERIALIZED_PATTERN, $value, $matches);
		// a cast saturates on overflow, so a huge offset is still rejected here before any arithmetic
		$offset = (int)$matches[2];

		if ($offset < -self::MAX_USER_OFFSET || $offset > self::MAX_USER_OFFSET)
		{
			throw new ArgumentOutOfRangeException('value', -self::MAX_USER_OFFSET, self::MAX_USER_OFFSET);
		}

		return trim($matches[1]) . ' [' . $offset . ']';
	}

	/**
	 * A serialized Value\DateTime names a moment, as the object does. The time of day is told by the
	 * datetime format, since Main\Type\Date takes a time after the date as tolerated trailing data.
	 */
	private function hasTimeOfDay(string $serialized): bool
	{
		preg_match(Value\Date::SERIALIZED_PATTERN, $serialized, $matches);

		return date_parse_from_format(DateTime::getFormat(), $matches[1])['hour'] !== false;
	}

	/**
	 * The offset of a serialized date is counted from the server, so the date the user sees
	 * is the server date of the moment shifted by that offset.
	 */
	private function getWallDateTimestamp(Value\Date $date): ?int
	{
		$timestamp = $date->getTimestamp();

		return $timestamp !== null ? $timestamp + (int)$date->getOffset() : null;
	}
}
