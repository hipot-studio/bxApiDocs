<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Filter;

use Bitrix\Main\Application;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\StaffTrack\Internal\Model\Delivery\FilterUserOptionTable;

final class FilterPresetSynchronizer
{
	private const CATEGORY = 'main.ui.filter';
	private const COMMON_CATEGORY = 'main.ui.filter.common';
	private const OFFERED_CATEGORY = 'stafftrack';
	private const OFFERED_PREFIX = 'filter_offered_values_';

	/**
	 * @param list<string> $retiredPresetIds
	 * @param array<string, array<string, list<string>>> $additions preset id => field => the values a stored preset
	 *     gets once: the ones the user was not offered yet, {@see self::withMissingValues()}
	 */
	public static function synchronize(
		int $userId,
		string $filterId,
		array $defaults,
		array $retiredPresetIds,
		array $additions = [],
	): void
	{
		if ($userId <= 0)
		{
			return;
		}

		$offered = self::offered($userId, $filterId);
		$additions = self::notOffered($additions, $offered);
		$retire = static fn(array $stored): array => self::withoutRetiredPresets($stored, $retiredPresetIds);
		self::migrateOption(0, $filterId, $retire);
		self::migrateOption(
			$userId,
			$filterId,
			static fn(array $stored): array => self::withMissingValues(
				self::withMissingPresets($retire($stored), $defaults),
				$additions,
			),
		);
		if ($additions !== [])
		{
			\CUserOptions::SetOption(
				self::OFFERED_CATEGORY,
				self::OFFERED_PREFIX . mb_strtolower($filterId),
				self::withOffered($offered, $additions),
				false,
				$userId,
			);
		}
	}

	/**
	 * @return array<string, array<string, list<string>>> preset id => field => the values already offered
	 */
	private static function offered(int $userId, string $filterId): array
	{
		$offered = \CUserOptions::GetOption(
			self::OFFERED_CATEGORY,
			self::OFFERED_PREFIX . mb_strtolower($filterId),
			[],
			$userId,
		);

		return is_array($offered) ? $offered : [];
	}

	/**
	 * @param array<string, array<string, list<string>>> $additions
	 * @param array<string, array<string, list<string>>> $offered
	 * @return array<string, array<string, list<string>>> the additions the user was not offered yet
	 */
	private static function notOffered(array $additions, array $offered): array
	{
		$left = [];
		foreach ($additions as $presetId => $fields)
		{
			foreach ($fields as $field => $values)
			{
				$new = array_values(array_diff($values, (array)($offered[$presetId][$field] ?? [])));
				if ($new !== [])
				{
					$left[$presetId][$field] = $new;
				}
			}
		}

		return $left;
	}

	/**
	 * @param array<string, array<string, list<string>>> $offered
	 * @param array<string, array<string, list<string>>> $additions
	 * @return array<string, array<string, list<string>>>
	 */
	private static function withOffered(array $offered, array $additions): array
	{
		foreach ($additions as $presetId => $fields)
		{
			foreach ($fields as $field => $values)
			{
				$offered[$presetId][$field] = array_values(
					array_unique([...(array)($offered[$presetId][$field] ?? []), ...$values]),
				);
			}
		}

		return $offered;
	}

	/** @param \Closure(array): array $migrate */
	private static function migrateOption(int $userId, string $filterId, \Closure $migrate): void
	{
		$isCommon = $userId === 0;
		$category = $isCommon ? self::COMMON_CATEGORY : self::CATEGORY;
		$stored = \CUserOptions::GetOption($category, $filterId, [], $userId);
		if (!is_array($stored) || $migrate($stored) === $stored)
		{
			return;
		}

		$app = Application::getInstance();
		$pool = $app->getConnectionPool();
		$connection = Application::getConnection();
		$query = FilterUserOptionTable::query()
			->setSelect(['VALUE'])
			->where('USER_ID', $userId)
			->where('CATEGORY', $category)
			->where('NAME', mb_strtolower($filterId))
			->where('COMMON', $isCommon ? 'Y' : 'N')
		;

		$connection->startTransaction();
		try
		{
			// The filter editor saves the entire option. Only migrate an existing row locked on the master.
			$pool->useMasterOnly(true);
			try
			{
				$row = $connection->query($query->getQuery() . ' FOR UPDATE')->fetch();
			}
			finally
			{
				$pool->useMasterOnly(false);
			}

			$value = $row['VALUE'] ?? null;
			$stored = is_string($value) ? unserialize($value, ['allowed_classes' => false]) : null;
			$written = false;
			if (is_array($stored))
			{
				$updated = $migrate($stored);
				if ($updated !== $stored)
				{
					$written = \CUserOptions::SetOption($category, $filterId, $updated, $isCommon, $userId);
				}
			}
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
		$connection->commitTransaction();

		if ($written)
		{
			// SetOption invalidates the cache before commit; another request may have read the old row since then.
			$cache = $app->getManagedCache();
			if ($isCommon)
			{
				$cache->cleanDir('user_option');
			}
			else
			{
				$cache->clean('user_option:' . $userId . ':' . $category, 'user_option');
			}
		}
	}

	/** Append to the stored list without running the default/current preset normalization of Options. */
	public static function withMissingPresets(array $stored, array $defaults): array
	{
		$saved = $stored['filters'] ?? null;
		if (!is_array($saved))
		{
			return $stored;
		}

		$deleted = (array)($stored['deleted_presets'] ?? []);
		$missing = array_diff_key($defaults, $saved, $deleted);
		$lastSort = max([0, ...array_map('intval', array_column($saved, 'sort'))]);
		foreach ($missing as $id => $preset)
		{
			$preset['sort'] = ++$lastSort;
			$stored['filters'][$id] = $preset;
		}

		return $stored;
	}

	/**
	 * Appends the values of a field a stored preset lacks. The caller passes only the values the user was not offered
	 * yet ({@see self::notOffered()}), so a value the user removed later is not put back.
	 *
	 * @param array<string, array<string, list<string>>> $additions preset id => field => values
	 */
	public static function withMissingValues(array $stored, array $additions): array
	{
		foreach ($additions as $presetId => $fields)
		{
			foreach ($fields as $field => $values)
			{
				$current = $stored['filters'][$presetId]['fields'][$field] ?? null;
				$missing = is_array($current) ? array_values(array_diff($values, $current)) : [];
				if ($missing !== [])
				{
					$stored['filters'][$presetId]['fields'][$field] = [...array_values($current), ...$missing];
				}
			}
		}

		return $stored;
	}

	/** @param list<string> $presetIds */
	public static function withoutRetiredPresets(array $options, array $presetIds): array
	{
		if (is_array($options['filters'] ?? null))
		{
			$options['filters'] = array_diff_key($options['filters'], array_fill_keys($presetIds, true));
		}

		foreach (['default', 'filter'] as $key)
		{
			if (in_array($options[$key] ?? null, $presetIds, true))
			{
				$options[$key] = Options::DEFAULT_FILTER;
			}
		}

		return $options;
	}
}
