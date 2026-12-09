<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\CurrentUser;

/**
 * What a user has set up in a grid, kept per user and grid: the order, the widths, the visibility, the pinning
 * and the wrapping of the columns, the sort, the page size, the grouping of the rows with the groups collapsed
 * in it, and the tree. Only what the user changed is kept, as overrides
 * of the grid the code describes: a column the code adds later comes in as the code has it.
 *
 * The client sends the settings as it reads them from the grid; they are checked here by shape only, the grid
 * leaves out what names a column it does not have.
 */
final class UserSettings
{
	public const CATEGORY = 'ui.data-grid';
	public const MAX_COLUMNS = 500;
	public const MIN_WIDTH = 40;
	public const MAX_WIDTH = 4000;
	public const MAX_PAGE_SIZE = 500;
	public const MAX_COLLAPSED_GROUPS = 200;

	private const GRID_ID_PATTERN = '/^[A-Za-z0-9_.:\-]{1,100}$/';
	private const COLUMN_ID_MAX_LENGTH = 255;

	/**
	 * @throws ArgumentException for an id the settings cannot be kept by
	 */
	public static function get(string $gridId, ?int $userId = null): ?array
	{
		self::checkGridId($gridId);
		$value = \CUserOptions::GetOption(self::CATEGORY, $gridId, null, self::getUserId($userId));

		return is_array($value) ? self::normalize($value) : null;
	}

	/**
	 * @throws ArgumentException
	 */
	public static function save(string $gridId, array $settings, ?int $userId = null): array
	{
		self::checkGridId($gridId);
		$settings = self::normalize($settings);
		$userId = self::getUserId($userId);
		if (empty($settings))
		{
			\CUserOptions::DeleteOption(self::CATEGORY, $gridId, false, $userId);
		}
		else
		{
			\CUserOptions::SetOption(self::CATEGORY, $gridId, $settings, false, $userId);
		}

		return $settings;
	}

	/**
	 * @throws ArgumentException
	 */
	public static function reset(string $gridId, ?int $userId = null): void
	{
		self::checkGridId($gridId);
		\CUserOptions::DeleteOption(self::CATEGORY, $gridId, false, self::getUserId($userId));
	}

	/**
	 * The settings in their shape, with anything else left out.
	 */
	public static function normalize(array $settings): array
	{
		$result = [];

		$order = self::normalizeIds($settings['order'] ?? null);
		if (!empty($order))
		{
			$result['order'] = $order;
		}

		$pinned = self::normalizeIds($settings['pinned'] ?? null);
		if ($pinned !== null)
		{
			$result['pinned'] = $pinned;
		}

		foreach (['visible', 'wrap'] as $key)
		{
			$flags = self::normalizeMap($settings[$key] ?? null, static fn(mixed $value): ?bool => is_bool($value) ? $value : null);
			if (!empty($flags))
			{
				$result[$key] = $flags;
			}
		}

		$widths = self::normalizeMap(
			$settings['widths'] ?? null,
			static fn(mixed $value): ?int => is_int($value) || is_float($value)
				? max(self::MIN_WIDTH, min(self::MAX_WIDTH, (int)round($value)))
				: null,
		);
		if (!empty($widths))
		{
			$result['widths'] = $widths;
		}

		if (array_key_exists('sort', $settings))
		{
			$sort = self::normalizeSort($settings['sort']);
			if ($sort !== false)
			{
				$result['sort'] = $sort;
			}
		}

		$pageSize = $settings['pageSize'] ?? null;
		if (is_int($pageSize) && $pageSize > 0 && $pageSize <= self::MAX_PAGE_SIZE)
		{
			$result['pageSize'] = $pageSize;
		}

		return array_merge($result, self::normalizeStructure($settings));
	}

	/**
	 * The grouping of the rows, the keys of the groups collapsed in it and the tree.
	 */
	private static function normalizeStructure(array $settings): array
	{
		$result = [];
		if (array_key_exists('grouping', $settings))
		{
			$grouping = self::normalizeSort($settings['grouping']);
			if ($grouping !== false)
			{
				$result['grouping'] = $grouping;
			}
		}

		$collapsed = $settings['collapsed'] ?? null;
		if (is_array($collapsed) && array_is_list($collapsed))
		{
			$keys = array_filter(
				$collapsed,
				static fn(mixed $key): bool => is_string($key) && strlen($key) <= self::COLUMN_ID_MAX_LENGTH,
			);
			$keys = array_slice(array_values(array_unique($keys)), 0, self::MAX_COLLAPSED_GROUPS);
			if (!empty($keys))
			{
				$result['collapsed'] = $keys;
			}
		}

		if (is_bool($settings['tree'] ?? null))
		{
			$result['tree'] = $settings['tree'];
		}

		return $result;
	}

	private static function checkGridId(string $gridId): void
	{
		if (!preg_match(self::GRID_ID_PATTERN, $gridId))
		{
			throw new ArgumentException('The id of a grid is 1 to 100 letters, digits and the signs _ . : -', 'gridId');
		}
	}

	private static function getUserId(?int $userId): int|false
	{
		$userId ??= (int)CurrentUser::get()->getId();

		return $userId > 0 ? $userId : false;
	}

	private static function isColumnId(mixed $id): bool
	{
		return is_string($id) && $id !== '' && strlen($id) <= self::COLUMN_ID_MAX_LENGTH;
	}

	/**
	 * @return string[]|null null for a value that is no list
	 */
	private static function normalizeIds(mixed $ids): ?array
	{
		if (!is_array($ids) || !array_is_list($ids))
		{
			return null;
		}

		return array_slice(array_values(array_unique(array_filter($ids, self::isColumnId(...)))), 0, self::MAX_COLUMNS);
	}

	/**
	 * @param \Closure(mixed): mixed $normalizeValue null for a value left out
	 */
	private static function normalizeMap(mixed $map, \Closure $normalizeValue): array
	{
		if (!is_array($map) || array_is_list($map) && !empty($map))
		{
			return [];
		}

		$result = [];
		foreach ($map as $id => $value)
		{
			$id = (string)$id;
			$value = $normalizeValue($value);
			if ($value !== null && self::isColumnId($id))
			{
				$result[$id] = $value;
			}

			if (count($result) >= self::MAX_COLUMNS)
			{
				break;
			}
		}

		return $result;
	}

	/**
	 * @return array{columnId: string, direction: string}|null|false null for no sort, false for a value left out
	 */
	private static function normalizeSort(mixed $sort): array|null|false
	{
		if ($sort === null)
		{
			return null;
		}

		if (
			!is_array($sort)
			|| !self::isColumnId($sort['columnId'] ?? null)
			|| SortDirection::tryFrom((string)($sort['direction'] ?? '')) === null
		)
		{
			return false;
		}

		return ['columnId' => $sort['columnId'], 'direction' => $sort['direction']];
	}
}
