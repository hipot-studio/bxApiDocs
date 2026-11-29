<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Driver;
use Bitrix\Main\Grid\Options;

/**
 * Columns of the limits grid an administrator keeps visible.
 *
 * The setting lives in the options of the grid. The table the grid replaced kept it in a personal
 * option of its own, and what an administrator set there is moved over the first time they open the
 * page; the old option is gone after that opening, whether there was anything in it to move or not.
 */
final class QuotaTableSettings
{
	private const OPTION_NAME = 'quota_table';
	private const COLUMNS_VALUE_NAME = 'columns';

	/** Columns the old table let an administrator hide, and the columns of the grid they became. */
	private const GRID_COLUMNS = [
		QuotaListProvider::SORT_QUOTA => QuotaGridRows::COLUMN_QUOTA,
		QuotaListProvider::SORT_USED => QuotaGridRows::COLUMN_USED,
		QuotaListProvider::SORT_USAGE => QuotaGridRows::COLUMN_USAGE,
	];

	/**
	 * Brings the options of the grid up to date before the page is drawn: moves the old setting over
	 * and returns the employee column to a saved set that lost it. Writes nothing when nothing changes.
	 *
	 * @param int $userId Administrator the page is built for.
	 * @param Options $options Options of the grid of that administrator.
	 * @param string[] $allColumns Identifiers of the columns of the page.
	 * @return string[] Columns to show.
	 */
	public static function syncGridColumns(int $userId, Options $options, array $allColumns): array
	{
		$legacy = self::readLegacyOption($userId);
		if ($legacy !== null)
		{
			self::transferLegacyColumns($legacy, $options, $allColumns);
			\CUserOptions::deleteOption(Driver::INTERNAL_MODULE_ID, self::OPTION_NAME, false, $userId);
		}

		self::restoreEmployeeColumn($options);

		return $options->getUsedColumns($allColumns);
	}

	/**
	 * @return mixed The saved value, null where the administrator has none.
	 */
	private static function readLegacyOption(int $userId): mixed
	{
		if ($userId <= 0)
		{
			return null;
		}

		return \CUserOptions::getOption(Driver::INTERNAL_MODULE_ID, self::OPTION_NAME, null, $userId);
	}

	/**
	 * Columns the administrator could not hide in the old table are always part of the transferred set.
	 *
	 * @param mixed $legacy Value of the old option.
	 * @param string[] $allColumns
	 */
	private static function transferLegacyColumns(mixed $legacy, Options $options, array $allColumns): void
	{
		if ($options->getUsedColumns([]) !== [])
		{
			return;
		}

		$saved = self::readSavedColumns(is_array($legacy) ? ($legacy[self::COLUMNS_VALUE_NAME] ?? null) : null);
		$visible = array_intersect(array_keys(self::GRID_COLUMNS), $saved);
		if ($visible === [])
		{
			return;
		}

		$hidden = array_diff_key(self::GRID_COLUMNS, array_flip($visible));

		$options->setColumns(implode(',', array_diff($allColumns, $hidden)));
		$options->save();
	}

	private static function restoreEmployeeColumn(Options $options): void
	{
		$columns = $options->getUsedColumns([]);
		if ($columns === [] || in_array(QuotaGridRows::COLUMN_EMPLOYEE, $columns, true))
		{
			return;
		}

		array_unshift($columns, QuotaGridRows::COLUMN_EMPLOYEE);

		$options->setColumns(implode(',', $columns));
		$options->save();
	}

	/**
	 * The old interface kept a list of names as a list or as the comma separated line such lists are
	 * kept in across the product.
	 *
	 * @return string[]
	 */
	private static function readSavedColumns(mixed $columns): array
	{
		if (is_string($columns))
		{
			$columns = explode(',', $columns);
		}

		if (!is_array($columns))
		{
			return [];
		}

		$names = [];
		foreach ($columns as $column)
		{
			if (is_string($column))
			{
				$names[] = trim($column);
			}
		}

		return $names;
	}
}
