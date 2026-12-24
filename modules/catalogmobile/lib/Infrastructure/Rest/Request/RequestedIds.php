<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\CatalogMobile\Infrastructure\Rest\ProductBatchLimits;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;

Loc::loadMessages(__FILE__);

/**
 * The ids a listing is narrowed down to.
 *
 * The size of the page says nothing about how many ids the caller may name, so the number is capped here
 * instead. An oversized set is refused rather than cut short: a page built out of part of the ids looks
 * exactly like a page built out of all of them, and the caller would have no way of telling the two apart.
 * A value that is no id at all is refused for the same reason - cast to a whole number it would silently
 * become another id, or a zero matching nothing, and the answer would still look like a complete one.
 * Repeats are dropped on the way in - naming an id twice asks for the same row twice and only widens the
 * condition of the query.
 */
trait RequestedIds
{
	/**
	 * Ids of the rows to list, to refresh the ones the caller already holds. Held here rather than in the
	 * request classes so that a class using the trait cannot forget it. Taken through
	 * {@see self::getRequestedIds()} rather than read straight off.
	 *
	 * @var mixed[]
	 */
	public array $ids = [];

	/**
	 * @return int[] the ids as the query takes them: whole numbers, each of them once
	 *
	 * @throws RequestValidationException
	 */
	public function getRequestedIds(): array
	{
		foreach ($this->ids as $id)
		{
			if (!self::isId($id))
			{
				throw self::refuse('CATALOGMOBILE_INFRASTRUCTURE_REST_REQUEST_REQUESTED_IDS_ERROR_NOT_ID');
			}
		}

		$ids = array_values(array_unique(array_map(static fn($id): int => (int)$id, $this->ids)));

		if (count($ids) > ProductBatchLimits::MAX_ITEMS)
		{
			throw self::refuse(
				'CATALOGMOBILE_INFRASTRUCTURE_REST_REQUEST_REQUESTED_IDS_ERROR_TOO_MANY',
				['#LIMIT#' => ProductBatchLimits::MAX_ITEMS],
			);
		}

		return $ids;
	}

	/**
	 * A whole positive number, either as a number or as the digits of one: everything the transports of the
	 * layer can carry an id as. A float is left out even when it has no fraction - a sum of a document is
	 * a float, an id is not.
	 */
	private static function isId(mixed $id): bool
	{
		if (is_int($id))
		{
			return $id > 0;
		}

		return is_string($id) && preg_match('/^[1-9]\d*$/', $id) === 1;
	}

	private static function refuse(string $code, array $replace = []): RequestValidationException
	{
		return new RequestValidationException([
			new Error((string)Loc::getMessage($code, $replace), 'ids'),
		]);
	}
}
