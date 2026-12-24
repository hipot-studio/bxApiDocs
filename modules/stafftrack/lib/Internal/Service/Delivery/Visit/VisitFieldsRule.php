<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Error;
use Bitrix\Main\ObjectException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * Reads the fields of a new visit from the form: the date (today or later, ERR-003), the window, the address with
 * a text (ERR-001) and optional coordinates, the comment and the chosen product rows with their quantities. A wrong
 * field gives {@see DeliveryErrorCode::FIELD_INVALID} with the name of the field in `customData.field`.
 *
 * @phpstan-type VisitFields array{
 *     date: Date,
 *     window: array{from: ?int, to: ?int},
 *     address: array{text: string, latitude: ?float, longitude: ?float},
 *     comment: string,
 *     products: list<array{productRowId: int, quantity: float}>,
 * }
 */
class VisitFieldsRule
{
	public const FIELD_DATE = 'date';
	public const FIELD_WINDOW = 'window';
	public const FIELD_ADDRESS = 'address';
	public const FIELD_COMMENT = 'comment';
	public const FIELD_PRODUCTS = 'products';

	private const DATE_FORMAT = 'Y-m-d';
	private const MINUTES_IN_DAY = 1440;
	private const ADDRESS_LENGTH = 500;
	private const COMMENT_LENGTH = 1000;
	private const LATITUDE_LIMIT = 90;
	private const LONGITUDE_LIMIT = 180;

	/**
	 * @param Date $today the date of the author
	 * @return Result data `fields`: VisitFields
	 */
	public function read(array $fields, Date $today): Result
	{
		$result = new Result();

		$date = $this->readDate($fields[self::FIELD_DATE] ?? null, $today);
		if ($date === null)
		{
			return $result->addError($this->invalid(self::FIELD_DATE));
		}

		$window = $this->readWindow($fields[self::FIELD_WINDOW] ?? ['from' => null, 'to' => null]);
		if ($window === null)
		{
			return $result->addError($this->invalid(self::FIELD_WINDOW));
		}

		$address = $this->readAddress($fields[self::FIELD_ADDRESS] ?? null);
		if ($address === null)
		{
			return $result->addError($this->invalid(self::FIELD_ADDRESS));
		}

		$comment = $fields[self::FIELD_COMMENT] ?? '';
		if (!is_string($comment) || mb_strlen($comment) > self::COMMENT_LENGTH)
		{
			return $result->addError($this->invalid(self::FIELD_COMMENT));
		}

		$products = $this->readProducts($fields[self::FIELD_PRODUCTS] ?? []);
		if ($products === null)
		{
			return $result->addError($this->invalid(self::FIELD_PRODUCTS));
		}

		return $result->setData([
			'fields' => [
				'date' => $date,
				'window' => $window,
				'address' => $address,
				'comment' => $comment,
				'products' => $products,
			],
		]);
	}

	public function invalid(string $field): Error
	{
		return new Error('The field of the visit is invalid', DeliveryErrorCode::FIELD_INVALID, ['field' => $field]);
	}

	private function readDate(mixed $value, Date $today): ?Date
	{
		if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value))
		{
			return null;
		}

		try
		{
			$date = new Date($value, self::DATE_FORMAT);
		}
		catch (ObjectException)
		{
			return null;
		}

		if ($date->format(self::DATE_FORMAT) !== $value)
		{
			return null;
		}

		return $value < $today->format(self::DATE_FORMAT) ? null : $date;
	}

	/**
	 * @return array{from: ?int, to: ?int}|null
	 */
	private function readWindow(mixed $value): ?array
	{
		if (!is_array($value))
		{
			return null;
		}

		$from = $this->readMinute($value['from'] ?? null);
		$to = $this->readMinute($value['to'] ?? null);
		if ($from === false || $to === false)
		{
			return null;
		}

		if ($from !== null && $to !== null && $from > $to)
		{
			return null;
		}

		return ['from' => $from, 'to' => $to];
	}

	private function readMinute(mixed $value): int|null|false
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		if (is_string($value) && preg_match('/^\d+$/', $value))
		{
			$value = (int)$value;
		}

		if (!is_int($value) || $value < 0 || $value > self::MINUTES_IN_DAY)
		{
			return false;
		}

		return $value;
	}

	/**
	 * @return array{text: string, latitude: ?float, longitude: ?float}|null
	 */
	private function readAddress(mixed $value): ?array
	{
		if (!is_array($value) || !is_string($value['text'] ?? null))
		{
			return null;
		}

		$text = trim($value['text']);
		if ($text === '' || mb_strlen($text) > self::ADDRESS_LENGTH)
		{
			return null;
		}

		$latitude = $this->readCoordinate($value['latitude'] ?? null, self::LATITUDE_LIMIT);
		$longitude = $this->readCoordinate($value['longitude'] ?? null, self::LONGITUDE_LIMIT);
		if ($latitude === false || $longitude === false || (($latitude === null) !== ($longitude === null)))
		{
			return null;
		}

		return ['text' => $text, 'latitude' => $latitude, 'longitude' => $longitude];
	}

	private function readCoordinate(mixed $value, int $limit): float|null|false
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value)))
		{
			return false;
		}

		$coordinate = (float)$value;
		if (!is_finite($coordinate) || $coordinate < -$limit || $coordinate > $limit)
		{
			return false;
		}

		return $coordinate;
	}

	/**
	 * @return list<array{productRowId: int, quantity: float}>|null null when a row is wrong or repeated
	 */
	private function readProducts(mixed $value): ?array
	{
		if (!is_array($value))
		{
			return null;
		}

		$products = [];
		foreach ($value as $product)
		{
			$rowId = is_array($product) ? $this->readPositiveInt($product['productRowId'] ?? null) : null;
			$quantity = is_array($product) ? ($product['quantity'] ?? null) : null;
			if ($rowId === null || isset($products[$rowId]) || !is_numeric($quantity))
			{
				return null;
			}

			$quantity = (float)$quantity;
			if (!is_finite($quantity) || $quantity <= 0)
			{
				return null;
			}

			$products[$rowId] = ['productRowId' => $rowId, 'quantity' => $quantity];
		}

		return array_values($products);
	}

	private function readPositiveInt(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^\d+$/', $value))
		{
			$value = (int)$value;
		}

		return is_int($value) && $value > 0 ? $value : null;
	}
}
