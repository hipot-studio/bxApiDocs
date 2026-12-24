<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\Record;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * The place a work day is started from. Only a located place carries a point; the accuracy of the point
 * is in meters and stays null when the client does not know it.
 */
final readonly class StartLocation implements Arrayable
{
	private const MAX_LATITUDE = 90.0;
	private const MAX_LONGITUDE = 180.0;

	public function __construct(
		public StartLocationStatus $status,
		public ?float $latitude = null,
		public ?float $longitude = null,
		public ?float $accuracy = null,
	)
	{
	}

	/**
	 * Takes the place from the raw request value: an array of status, latitude, longitude and accuracy.
	 * Returns null when the value is not a valid place, so the start goes on as if no place was sent.
	 */
	public static function fromRequest(mixed $raw): ?self
	{
		if (!is_array($raw) || !is_string($raw['status'] ?? null))
		{
			return null;
		}

		$status = StartLocationStatus::tryFrom($raw['status']);
		if ($status === null)
		{
			return null;
		}

		if ($status !== StartLocationStatus::Located)
		{
			return new self($status);
		}

		$latitude = self::toFloat($raw['latitude'] ?? null);
		$longitude = self::toFloat($raw['longitude'] ?? null);
		if (
			$latitude === null
			|| $longitude === null
			|| abs($latitude) > self::MAX_LATITUDE
			|| abs($longitude) > self::MAX_LONGITUDE
			|| ($latitude === 0.0 && $longitude === 0.0)
		)
		{
			return null;
		}

		$rawAccuracy = $raw['accuracy'] ?? null;
		$accuracy = null;
		if ($rawAccuracy !== null && $rawAccuracy !== '')
		{
			$accuracy = self::toFloat($rawAccuracy);
			if ($accuracy === null || $accuracy <= 0.0)
			{
				return null;
			}
		}

		return new self($status, $latitude, $longitude, $accuracy);
	}

	/**
	 * @return array{status: string, latitude: ?float, longitude: ?float, accuracy: ?float}
	 */
	public function toArray(): array
	{
		return [
			'status' => $this->status->value,
			'latitude' => $this->latitude,
			'longitude' => $this->longitude,
			'accuracy' => $this->accuracy,
		];
	}

	private static function toFloat(mixed $value): ?float
	{
		if (is_string($value))
		{
			$value = trim($value);
			if (!is_numeric($value))
			{
				return null;
			}
		}
		elseif (!is_int($value) && !is_float($value))
		{
			return null;
		}

		$number = (float)$value;

		return is_finite($number) ? $number : null;
	}
}
