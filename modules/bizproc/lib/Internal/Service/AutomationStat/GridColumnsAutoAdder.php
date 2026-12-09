<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

/**
 * Adds new columns to the views of a grid a user saved, once in the life of the user per mark.
 *
 * A view with columns of its own shows exactly them, so a new default column would never reach a user who
 * once configured the grid. A view without columns of its own shows the default set, which holds the columns
 * already, and is left as it is. Once the mark is set the columns are the business of the user: a column
 * hidden afterwards is not brought back. Every addition has a mark of its own, so a user marked for an earlier
 * addition still gets the columns of a later one.
 *
 * The missing columns are inserted in a row right after the given column when the view holds it, otherwise
 * at the end of the view.
 *
 * Only the personal row of the user is read and written. CUserOptions::GetOption() would hand out the common
 * view of an administrator in place of an absent personal row, and writing it back would turn the common
 * view into a personal copy the administrator could no longer change for the user.
 */
final class GridColumnsAutoAdder
{
	private const MARK_CATEGORY = 'bizproc';
	private const MARK_VALUE = 'Y';
	private const GRID_CATEGORY = 'main.interface.grid';
	private const COLUMN_SEPARATOR = ',';

	/**
	 * @param list<string> $columnIds the columns to add, in the order they are inserted
	 */
	public function __construct(
		private readonly string $gridId,
		private readonly array $columnIds,
		private readonly string $markOption,
		private readonly ?string $afterColumnId = null,
	)
	{
	}

	public function addOnce(int $userId): void
	{
		if ($userId <= 0 || $this->isMarked($userId))
		{
			return;
		}

		$options = $this->readPersonalGridOptions($userId);
		if ($options !== null && $this->addColumns($options))
		{
			\CUserOptions::SetOption(self::GRID_CATEGORY, $this->gridId, $options, false, $userId);
		}

		\CUserOptions::SetOption(self::MARK_CATEGORY, $this->markOption, self::MARK_VALUE, false, $userId);
	}

	/**
	 * The mark is only ever written as a personal option, so the cached reading is enough: a common option
	 * of the same name is never made.
	 */
	private function isMarked(int $userId): bool
	{
		return \CUserOptions::GetOption(self::MARK_CATEGORY, $this->markOption, null, $userId) !== null;
	}

	private function readPersonalGridOptions(int $userId): ?array
	{
		$row = \CUserOptions::GetList(
			null,
			[
				'USER_ID' => $userId,
				'COMMON' => 'N',
				'CATEGORY' => self::GRID_CATEGORY,
				'NAME' => mb_strtolower($this->gridId),
			],
		)->Fetch();

		if (!$row)
		{
			return null;
		}

		$options = unserialize((string)$row['VALUE'], ['allowed_classes' => false]);

		return is_array($options) ? $options : null;
	}

	/**
	 * @return bool whether any view was changed
	 */
	private function addColumns(array &$options): bool
	{
		if (!isset($options['views']) || !is_array($options['views']))
		{
			return false;
		}

		$isChanged = false;
		foreach ($options['views'] as &$view)
		{
			$columns = is_array($view) ? ($view['columns'] ?? null) : null;
			if (!is_string($columns) || $columns === '')
			{
				continue;
			}

			$viewColumns = explode(self::COLUMN_SEPARATOR, $columns);
			$missingColumns = array_values(array_diff($this->columnIds, $viewColumns));
			if (empty($missingColumns))
			{
				continue;
			}

			$view['columns'] = implode(self::COLUMN_SEPARATOR, $this->insertColumns($viewColumns, $missingColumns));
			$isChanged = true;
		}
		unset($view);

		return $isChanged;
	}

	/**
	 * @param list<string> $viewColumns
	 * @param list<string> $missingColumns
	 * @return list<string>
	 */
	private function insertColumns(array $viewColumns, array $missingColumns): array
	{
		$afterPosition = $this->afterColumnId === null
			? false
			: array_search($this->afterColumnId, $viewColumns, true)
		;

		if ($afterPosition === false)
		{
			return array_merge($viewColumns, $missingColumns);
		}

		array_splice($viewColumns, $afterPosition + 1, 0, $missingColumns);

		return $viewColumns;
	}
}
