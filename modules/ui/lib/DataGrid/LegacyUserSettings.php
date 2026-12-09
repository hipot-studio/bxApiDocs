<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\CurrentUser;

/**
 * What a user has set up in a grid of main.ui.grid, carried over to the {@see UserSettings} of the grid that
 * takes its place: the user does not find the new grid as the code has it.
 *
 * The view carried over is the one the old grid showed the user: the current view of the user, or the common view
 * of the grid where the user has no own one. Of it: the visible columns and their order, the sort and the page size.
 * The widths of the columns, the pinned columns, the names the user gave the columns and the filters are left
 * behind: the new grid has the widths of its own design.
 *
 * A column goes to the field of the same id, or to the one the map of columns names for it. The old grid keeps
 * its sort by the sort key of a column, which may differ from the id of the column: the map names fields for such
 * keys too. A column with no field in the new grid is left out, and so is a sort by a field that cannot sort.
 *
 * When to carry over. At the first open is enough for most pages: the grid does it itself with the legacyGrid
 * option, as it loads the settings of the user ({@see self::migrateColumns()}); once done for the user, it costs
 * a read of one user option. A page that renders the settings with it calls {@see self::migrate()} before it
 * reads them. A module that needs the settings before the users open the page, or that is to delete the settings
 * of the old grid, carries them over in a stepper of its own: the users in batches through UserTable,
 * {@see self::migrate()} for each.
 */
final class LegacyUserSettings
{
	/** The user options that tell a grid has had its settings carried over for the user. */
	public const MIGRATED_CATEGORY = 'ui.data-grid.migrated';
	public const MAX_COLUMN_MAP = 1000;

	private const LEGACY_CATEGORY = 'main.interface.grid';
	private const LEGACY_COMMON_CATEGORY = 'main.interface.grid.common';
	private const LEGACY_GRID_ID_PATTERN = '/^[A-Za-z0-9_.:\-]{1,255}$/';
	private const COLUMN_ID_MAX_LENGTH = 255;

	/**
	 * Carries the settings over once for a user and a grid. Settings the user already has in the new grid are
	 * kept as they are, and a user who later resets the new grid does not get the old view back.
	 *
	 * @param string $legacyGridId the id of the grid of main.ui.grid
	 * @param string $gridId the id of the new grid
	 * @param Schema $schema the fields of the new grid
	 * @param array<string, string> $columnMap ids and sort keys of the old columns => ids of the fields
	 * @param int|null $userId the current user by default
	 * @return array|null the settings saved, null when the user had none to carry over or it was done before
	 * @throws ArgumentException for an id the settings cannot be kept by
	 */
	public static function migrate(
		string $legacyGridId,
		string $gridId,
		Schema $schema,
		array $columnMap = [],
		?int $userId = null,
	): ?array
	{
		$userId ??= (int)CurrentUser::get()->getId();
		if ($userId <= 0 || $legacyGridId === '')
		{
			return null;
		}

		if (\CUserOptions::GetOption(self::MIGRATED_CATEGORY, $gridId, null, $userId) !== null)
		{
			return null;
		}

		$settings = UserSettings::get($gridId, $userId) === null
			? self::convert(self::read($legacyGridId, $userId), $schema, $columnMap)
			: []
		;
		if (!empty($settings))
		{
			$settings = UserSettings::save($gridId, $settings, $userId);
		}
		\CUserOptions::SetOption(self::MIGRATED_CATEGORY, $gridId, $legacyGridId, false, $userId);

		return empty($settings) ? null : $settings;
	}

	/**
	 * Carries the settings over as {@see self::migrate()} does, for a grid that describes its fields by its columns:
	 * the client grid with the legacyGrid option, through ui.datagrid.settings.get. Only the settings of the user
	 * are read and written, so the columns may come from the client.
	 *
	 * @param string[] $columns the ids of the columns of the new grid in the order of the code
	 * @param string[] $sortable the ids of the columns that sort
	 * @param string[] $hidden the ids of the columns the code hides
	 * @param array<string, string> $columnMap ids and sort keys of the old columns => ids of the fields
	 * @return array|null the settings saved, null when the user had none to carry over or it was done before
	 * @throws ArgumentException for ids and lists of a wrong shape
	 */
	public static function migrateColumns(
		string $legacyGridId,
		string $gridId,
		array $columns,
		array $sortable = [],
		array $hidden = [],
		array $columnMap = [],
		?int $userId = null,
	): ?array
	{
		if (!preg_match(self::LEGACY_GRID_ID_PATTERN, $legacyGridId))
		{
			throw new ArgumentException('The id of the old grid is not valid', 'legacyGridId');
		}

		$columns = self::checkIds($columns, 'columns');
		if (empty($columns) || count($columns) > UserSettings::MAX_COLUMNS)
		{
			throw new ArgumentException('The columns of the grid are not valid', 'columns');
		}

		$sortable = array_flip(self::checkIds($sortable, 'sortable'));
		$hidden = array_flip(self::checkIds($hidden, 'hidden'));
		$fields = array_map(
			static fn(string $id): Field => new Field(
				$id,
				$id,
				CellType::Text,
				sortable: isset($sortable[$id]),
				hidden: isset($hidden[$id]),
			),
			array_values(array_unique($columns)),
		);

		return self::migrate(
			$legacyGridId,
			$gridId,
			new Schema(...$fields),
			self::checkColumnMap($columnMap),
			$userId,
		);
	}

	/**
	 * The settings of the new grid for the settings of the old one.
	 *
	 * @param array $options the settings of the old grid as it keeps them, as {@see \CGridOptions::GetOptions()}
	 *   gives them
	 * @param Schema $schema the fields of the new grid
	 * @param array<string, string> $columnMap ids and sort keys of the old columns => ids of the fields
	 * @return array the settings of {@see UserSettings}, empty for none
	 */
	public static function convert(array $options, Schema $schema, array $columnMap = []): array
	{
		$view = self::getCurrentView($options);
		$toFieldId = static function (mixed $id) use ($schema, $columnMap): ?string {
			if (!is_scalar($id))
			{
				return null;
			}

			$id = trim((string)$id);
			$fieldId = $columnMap[$id] ?? $id;

			return is_string($fieldId) && $schema->getField($fieldId) !== null ? $fieldId : null;
		};

		return UserSettings::normalize(array_merge(
			self::convertColumns($view, $schema, $toFieldId),
			self::convertSort($view, $schema, $toFieldId),
			self::convertPageSize($view),
		));
	}

	/**
	 * The settings of the user in the old grid, with the common view of the grid where the user has no own one,
	 * as the old grid takes them.
	 */
	private static function read(string $legacyGridId, int $userId): array
	{
		$options = \CUserOptions::GetOption(self::LEGACY_CATEGORY, $legacyGridId, null, $userId);
		$options = is_array($options) ? $options : [];
		if (!is_array($options['views'] ?? null))
		{
			$options['views'] = [];
		}

		$common = \CUserOptions::GetOption(self::LEGACY_COMMON_CATEGORY, $legacyGridId, null, $userId);
		if (!isset($options['views']['default']) && is_array($common['view'] ?? null))
		{
			$options['views']['default'] = $common['view'];
		}

		return $options;
	}

	private static function getCurrentView(array $options): array
	{
		$views = is_array($options['views'] ?? null) ? $options['views'] : [];
		$viewId = $options['current_view'] ?? null;
		$viewId = is_scalar($viewId) && isset($views[(string)$viewId]) ? (string)$viewId : 'default';
		$view = $views[$viewId] ?? null;

		return is_array($view) ? $view : [];
	}

	/**
	 * The columns shown and their order. Settings with none of the columns the new grid has are no settings:
	 * the grid shows the columns of the code rather than none.
	 *
	 * @param \Closure(mixed): ?string $toFieldId
	 */
	private static function convertColumns(array $view, Schema $schema, \Closure $toFieldId): array
	{
		$columns = is_string($view['columns'] ?? null) ? explode(',', $view['columns']) : [];
		$shown = array_values(array_unique(array_filter(
			array_map($toFieldId, $columns),
			static fn(?string $id): bool => $id !== null,
		)));
		if (empty($shown))
		{
			return [];
		}

		$result = [];
		$ids = [];
		foreach ($schema->getFields() as $field)
		{
			$ids[] = $field->id;
			$isShown = in_array($field->id, $shown, true);
			if ($isShown === $field->hidden)
			{
				$result['visible'][$field->id] = $isShown;
			}
		}

		$order = self::orderColumns($ids, $shown);
		if ($order !== $ids)
		{
			$result['order'] = $order;
		}

		return $result;
	}

	/**
	 * The order the grid gives the columns: the shown ones as the user had them, each of the others right after
	 * the column it follows in the code.
	 *
	 * @param string[] $ids
	 * @param string[] $shown
	 * @return string[]
	 */
	private static function orderColumns(array $ids, array $shown): array
	{
		$result = $shown;
		foreach ($ids as $index => $id)
		{
			if (in_array($id, $result, true))
			{
				continue;
			}

			$position = $index === 0 ? 0 : (int)array_search($ids[$index - 1], $result, true) + 1;
			array_splice($result, $position, 0, [$id]);
		}

		return $result;
	}

	/**
	 * The sort the user chose, or else the sort of the view. A sort the new grid cannot have leaves the sort
	 * of the code.
	 *
	 * @param \Closure(mixed): ?string $toFieldId
	 */
	private static function convertSort(array $view, Schema $schema, \Closure $toFieldId): array
	{
		foreach (['last_sort_by' => 'last_sort_order', 'sort_by' => 'sort_order'] as $byKey => $orderKey)
		{
			$by = $view[$byKey] ?? null;
			if (!is_scalar($by) || (string)$by === '')
			{
				continue;
			}

			$fieldId = $toFieldId($by);
			$order = $view[$orderKey] ?? null;
			$direction = is_string($order) ? SortDirection::tryFrom(strtolower($order)) : null;
			if ($fieldId === null || $direction === null || !$schema->getField($fieldId)?->sortable)
			{
				return [];
			}

			return ['sort' => ['columnId' => $fieldId, 'direction' => $direction->value]];
		}

		return [];
	}

	private static function convertPageSize(array $view): array
	{
		$pageSize = $view['page_size'] ?? null;

		return is_numeric($pageSize) && (int)$pageSize > 0 ? ['pageSize' => (int)$pageSize] : [];
	}

	/**
	 * @return string[]
	 * @throws ArgumentException
	 */
	private static function checkIds(array $ids, string $name): array
	{
		if (count($ids) > UserSettings::MAX_COLUMNS)
		{
			throw new ArgumentException("The list {$name} is too long", $name);
		}

		foreach ($ids as $id)
		{
			if (!self::isColumnId($id))
			{
				throw new ArgumentException("The list {$name} has an id that is not valid", $name);
			}
		}

		return array_values($ids);
	}

	/**
	 * @return array<string, string>
	 * @throws ArgumentException
	 */
	private static function checkColumnMap(array $columnMap): array
	{
		if (count($columnMap) > self::MAX_COLUMN_MAP)
		{
			throw new ArgumentException('The map of the columns is too long', 'columnMap');
		}

		foreach ($columnMap as $from => $to)
		{
			if (!self::isColumnId((string)$from) || !self::isColumnId($to))
			{
				throw new ArgumentException('The map of the columns has an id that is not valid', 'columnMap');
			}
		}

		return $columnMap;
	}

	private static function isColumnId(mixed $id): bool
	{
		return is_string($id) && $id !== '' && mb_strlen($id) <= self::COLUMN_ID_MAX_LENGTH;
	}
}
