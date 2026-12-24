<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\ObjectException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;

/**
 * Reads a change of a visit from the stop of the logist or from the card of the manager: the changed groups and the
 * value of each of them the author saw (Р62). Every changed group needs its expected value. The date is today or
 * later; the products are the whole new list of the rows of the visit with their quantities.
 *
 * @phpstan-import-type StopChanges from DeliveryActivitySource
 * @phpstan-type StopFieldsExpected array{
 *     date?: string,
 *     window?: array{from: ?int, to: ?int},
 *     address?: string|array{text: string, latitude: ?float, longitude: ?float},
 *     comment?: string,
 *     products?: array<int, float>,
 * }
 */
class StopFieldsRule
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
	 * @param Date $today the date of the author: an earlier date is refused
	 * @return Result data `changes`: StopChanges, `expected`: StopFieldsExpected; products of `expected` are
	 *     quantities by product row identifier
	 */
	public function read(array $changes, array $expected, Date $today): Result
	{
		$result = new Result();
		$readChanges = [];
		$readExpected = [];

		if (array_key_exists(self::FIELD_DATE, $changes))
		{
			$date = $this->readDate($changes[self::FIELD_DATE]);
			$expectedDate = $this->readDate($expected[self::FIELD_DATE] ?? null);
			if (
				$date === null
				|| $expectedDate === null
				|| $date->format(self::DATE_FORMAT) < $today->format(self::DATE_FORMAT)
			)
			{
				return $result->addError($this->invalid(self::FIELD_DATE));
			}

			$readChanges[self::FIELD_DATE] = $date;
			$readExpected[self::FIELD_DATE] = $expectedDate->format(self::DATE_FORMAT);
		}

		if (array_key_exists(self::FIELD_WINDOW, $changes))
		{
			$window = $this->readWindow($changes[self::FIELD_WINDOW], true);
			$expectedWindow = $this->readWindow($expected[self::FIELD_WINDOW] ?? null, false);
			if ($window === null || $expectedWindow === null)
			{
				return $result->addError($this->invalid(self::FIELD_WINDOW));
			}

			$readChanges[self::FIELD_WINDOW] = $window;
			$readExpected[self::FIELD_WINDOW] = $expectedWindow;
		}

		if (array_key_exists(self::FIELD_ADDRESS, $changes))
		{
			$address = $this->readAddress($changes[self::FIELD_ADDRESS]);
			$seen = $expected[self::FIELD_ADDRESS] ?? null;
			$expectedAddress = is_array($seen) ? $this->readAddress($seen, false) : $this->readText($seen, false);
			if ($address === null || $expectedAddress === null)
			{
				return $result->addError($this->invalid(self::FIELD_ADDRESS));
			}

			$readChanges[self::FIELD_ADDRESS] = $address;
			$readExpected[self::FIELD_ADDRESS] = $expectedAddress;
		}

		if (array_key_exists(self::FIELD_COMMENT, $changes))
		{
			$comment = $this->readText($changes[self::FIELD_COMMENT], true);
			$expectedComment = array_key_exists(self::FIELD_COMMENT, $expected)
				? $this->readText($expected[self::FIELD_COMMENT], true)
				: null
			;
			if ($comment === null || mb_strlen($comment) > self::COMMENT_LENGTH || $expectedComment === null)
			{
				return $result->addError($this->invalid(self::FIELD_COMMENT));
			}

			$readChanges[self::FIELD_COMMENT] = $comment;
			$readExpected[self::FIELD_COMMENT] = $expectedComment;
		}

		if (array_key_exists(self::FIELD_PRODUCTS, $changes))
		{
			$products = $this->readProducts($changes[self::FIELD_PRODUCTS]);
			$expectedProducts = $this->readProducts($expected[self::FIELD_PRODUCTS] ?? null);
			if ($products === null || $expectedProducts === null)
			{
				return $result->addError($this->invalid(self::FIELD_PRODUCTS));
			}

			$readChanges[self::FIELD_PRODUCTS] = $products;
			$readExpected[self::FIELD_PRODUCTS] = array_column($expectedProducts, 'quantity', 'productRowId');
		}

		if ($readChanges === [])
		{
			return $result->addError($this->invalid(''));
		}

		return $result->setData(['changes' => $readChanges, 'expected' => $readExpected]);
	}

	public function invalid(string $field): Error
	{
		return new Error('The field of the stop is invalid', DeliveryErrorCode::FIELD_INVALID, ['field' => $field]);
	}

	private function readDate(mixed $value): ?Date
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

		return $date->format(self::DATE_FORMAT) === $value ? $date : null;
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

	/**
	 * @return array{from: ?int, to: ?int}|null
	 */
	private function readWindow(mixed $value, bool $isChecked): ?array
	{
		if (!is_array($value) || !array_key_exists('from', $value) || !array_key_exists('to', $value))
		{
			return null;
		}

		$from = $this->readMinute($value['from']);
		$to = $this->readMinute($value['to']);
		if ($from === false || $to === false)
		{
			return null;
		}

		if (!$isChecked)
		{
			return ['from' => $from, 'to' => $to];
		}

		foreach ([$from, $to] as $minute)
		{
			if ($minute !== null && ($minute < 0 || $minute > self::MINUTES_IN_DAY))
			{
				return null;
			}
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

		if (is_int($value))
		{
			return $value;
		}

		if (is_string($value) && preg_match('/^-?\d+$/', $value))
		{
			return (int)$value;
		}

		return false;
	}

	/**
	 * @return array{text: string, latitude: ?float, longitude: ?float}|null
	 */
	private function readAddress(mixed $value, bool $isChecked = true): ?array
	{
		if (!is_array($value))
		{
			return null;
		}

		$text = $this->readText($value['text'] ?? null, false);
		if ($text === null)
		{
			return null;
		}

		if ($isChecked)
		{
			$text = trim($text);
			if ($text === '' || mb_strlen($text) > self::ADDRESS_LENGTH)
			{
				return null;
			}
		}
		elseif (!array_key_exists('latitude', $value) || !array_key_exists('longitude', $value))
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

	private function readText(mixed $value, bool $isNullEmpty): ?string
	{
		if ($value === null)
		{
			return $isNullEmpty ? '' : null;
		}

		if (is_string($value))
		{
			return $value;
		}

		return null;
	}
}
