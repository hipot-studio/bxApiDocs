<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The saved state of a legacy list - the conditions of a preset of the filter and the saved sorting -
 * applied without the system fields closed to the reader (API-61, decision 56).
 *
 * The state is cut where it is applied and never on the disk. A condition can be saved past the
 * interface, so cleaning the storage guarantees nothing, while the storage keeps no history: a field
 * given back to the reader would find its conditions already erased. So both methods only answer and
 * write nothing; the only writer of the saved state in the whole set is the cleaning of the columns
 * ({@see SavedColumnsCleaner}), and it is called by the lists, not from here.
 *
 * Both methods are idempotent, throw nothing and return their input untouched where nothing is closed -
 * the SQL of the lists does not change for a reader the settings do not concern.
 *
 * @internal
 */
final class LegacyListStateGuard
{
	private const ID_KEY = 'ID';
	private const DEFAULT_DIRECTION = 'desc';

	private readonly ListRequestSanitizer $sanitizer;

	public function __construct(?ListRequestSanitizer $sanitizer = null)
	{
		$this->sanitizer = $sanitizer ?? ServiceLocator::getInstance()->get(ListRequestSanitizer::class);
	}

	/**
	 * The values of the conditions without the ones addressing a closed field; the service keys of the
	 * answer of the filter are kept.
	 *
	 * @param int[]|null $categoryIds the pipelines of the list; null - every pipeline of the entity type
	 */
	public function applyToFilterValues(
		array $values,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		return $this->sanitizer->sanitizeFilter($values, $entityType, $categoryIds, $readerId);
	}

	/**
	 * The sorting without the keys of a closed field, by ALG-61. A sorting cut to nothing is not left
	 * empty - a page ordered by whatever the database returns repeats and skips rows between pages - but
	 * replaced by the default one of the list, or by the identifier where the default names a closed
	 * field itself. The identifier closes a cut sorting in any case, so the order of the rows is total.
	 *
	 * @param int[]|null $categoryIds the pipelines of the list; null - every pipeline of the entity type
	 * @param array<string, string> $defaultOrder the default sorting of this list
	 */
	public function applyToOrder(
		array $order,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		array $defaultOrder,
	): array
	{
		$sanitized = $this->sanitizer->sanitizeOrder($order, $entityType, $categoryIds, $readerId);
		if (count($sanitized) === count($order))
		{
			return $order;
		}

		if ($sanitized === [])
		{
			$sanitizedDefault = $this->sanitizer->sanitizeOrder($defaultOrder, $entityType, $categoryIds, $readerId);
			$sanitized = count($sanitizedDefault) === count($defaultOrder) && $defaultOrder !== []
				? $defaultOrder
				: [self::idKeyOf($defaultOrder + $order) => self::DEFAULT_DIRECTION]
			;
		}

		if (!self::hasIdKey($sanitized))
		{
			$sanitized[self::idKeyOf($sanitized)] = (string)end($sanitized);
		}

		return $sanitized;
	}

	private static function hasIdKey(array $order): bool
	{
		foreach (array_keys($order) as $key)
		{
			if (mb_strtoupper((string)$key) === self::ID_KEY)
			{
				return true;
			}
		}

		return false;
	}

	/** The identifier spelled the way the keys of the list are: the legacy lists sort by lower case keys. */
	private static function idKeyOf(array $order): string
	{
		$key = (string)array_key_last($order);

		return $key !== '' && $key === mb_strtolower($key) ? mb_strtolower(self::ID_KEY) : self::ID_KEY;
	}
}
