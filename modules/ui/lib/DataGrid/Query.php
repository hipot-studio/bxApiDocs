<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class Query
{
	public const DEFAULT_PAGE_SIZE = 50;
	public const MAX_PAGE_SIZE = 100;
	/** The deepest row a page may start at: an offset past it scans and sorts the whole list for nothing. */
	public const MAX_OFFSET = 100000;
	/** The most groups of a page of them: a group is its value and its count, the rows of each come apart. */
	public const MAX_GROUPS_PAGE_SIZE = 500;

	/** @var array<string, true>|null */
	private ?array $columnIndex;

	/**
	 * @param string[]|null $columns ids of the columns the client shows, null for all of them
	 * @param array<string, scalar> $params parameters of the page the grid is on, such as the entity it is embedded in
	 * @param bool $withTotal the client needs the number of rows of the list: on its first page and after a change
	 *   of the filter, the sort or the rows, not on every next page. Without it a source may skip the count
	 *   and tell whether there is more ({@see Page::fromRows()}).
	 * @param Sort|null $grouping the groupable field the rows are grouped by and the order of the groups
	 *   ({@see GroupedDataSource})
	 * @param string|null $group the key of the group whose rows are asked for ({@see Group::$key})
	 * @param bool $tree the rows as a tree: the rows at its top, or the children of $parentId, each with the count
	 *   of its children ({@see Row::$childCount})
	 */
	public function __construct(
		public readonly int $page,
		public readonly int $pageSize,
		public readonly ?Sort $sort = null,
		public readonly ?array $columns = null,
		public readonly array $params = [],
		public readonly bool $withTotal = true,
		public readonly ?Sort $grouping = null,
		public readonly ?string $group = null,
		public readonly bool $tree = false,
		public readonly int|string|null $parentId = null,
	)
	{
		$this->columnIndex = $columns === null ? null : array_fill_keys($columns, true);
	}

	/**
	 * Builds a query from client input: the sort is accepted only for a sortable field of the schema
	 * and the columns are the ones it knows. A page that starts deeper than {@see MAX_OFFSET} is refused
	 * with a message for the user: the rows of another page in its place would pass for the ones asked for.
	 *
	 * @throws ArgumentException
	 */
	public static function fromArray(array $data, FieldLookup $schema, array $params = []): self
	{
		$pageSize = (int)($data['pageSize'] ?? self::DEFAULT_PAGE_SIZE);
		if ($pageSize < 1 || $pageSize > self::MAX_PAGE_SIZE)
		{
			throw new ArgumentException('Page size must be between 1 and ' . self::MAX_PAGE_SIZE, 'pageSize');
		}

		$page = max(1, (int)($data['page'] ?? 1));
		if ($page > self::getMaxPage($pageSize))
		{
			throw new ArgumentException((string)Loc::getMessage('UI_DATA_GRID_PAGE_TOO_DEEP'), 'page');
		}

		$grouping = self::parseGrouping($data['grouping'] ?? null, $schema);
		$group = $data['group'] ?? null;
		$parentId = $data['parentId'] ?? null;

		return new self(
			$page,
			$pageSize,
			self::parseSort($data['sort'] ?? null, $schema),
			self::parseColumns($data['columns'] ?? null, $schema),
			self::parseParams($params),
			ValueNormalizer::parseFlag($data['withTotal'] ?? null) ?? true,
			$grouping,
			$grouping !== null && (is_string($group) || is_int($group)) ? (string)$group : null,
			ValueNormalizer::parseFlag($data['tree'] ?? null) ?? false,
			is_string($parentId) || is_int($parentId) ? RowId::normalize($parentId) : null,
		);
	}

	/**
	 * The groups of the rows of a query: a page of them by its own size, which may be larger than that of the rows.
	 *
	 * @throws ArgumentException
	 */
	public static function forGroups(array $data, FieldLookup $schema, array $params = []): self
	{
		$query = self::fromArray(['pageSize' => 1] + $data, $schema, $params);
		if ($query->grouping === null)
		{
			throw new ArgumentException('The groups are asked for without a grouping', 'grouping');
		}

		$pageSize = (int)($data['pageSize'] ?? self::DEFAULT_PAGE_SIZE);
		if ($pageSize < 1 || $pageSize > self::MAX_GROUPS_PAGE_SIZE)
		{
			throw new ArgumentException('Page size must be between 1 and ' . self::MAX_GROUPS_PAGE_SIZE, 'pageSize');
		}

		return new self(
			$query->page,
			$pageSize,
			$query->sort,
			$query->columns,
			$query->params,
			true,
			$query->grouping,
			null,
			$query->tree,
		);
	}

	/**
	 * The grouping of the client, accepted for a groupable field of the schema only.
	 *
	 * @throws ArgumentException
	 */
	private static function parseGrouping(mixed $grouping, FieldLookup $schema): ?Sort
	{
		if (!is_array($grouping) || empty($grouping['columnId']))
		{
			return null;
		}

		$field = $schema->getField((string)$grouping['columnId']);
		if ($field === null || !$field->groupable)
		{
			throw new ArgumentException('Grouping by this column is not supported', 'grouping');
		}

		$direction = SortDirection::tryFrom((string)($grouping['direction'] ?? ''));
		if ($direction === null)
		{
			throw new ArgumentException('Unknown grouping direction', 'grouping');
		}

		return new Sort($field->id, $direction);
	}

	/**
	 * The columns and the parameters of a row the client asks for, changes or runs an action in
	 * outside a page: the ones of its last list.
	 */
	public static function forRow(mixed $columns, FieldLookup $schema, array $params = []): self
	{
		return new self(1, self::DEFAULT_PAGE_SIZE, null, self::parseColumns($columns, $schema), self::parseParams($params));
	}

	public function getOffset(): int
	{
		return ($this->page - 1) * $this->pageSize;
	}

	/**
	 * The rows a source fetches for the page: one past it tells that there is more without a count.
	 */
	public function getFetchLimit(): int
	{
		return $this->pageSize + 1;
	}

	public function hasColumn(string $id): bool
	{
		return $this->columnIndex === null || isset($this->columnIndex[$id]);
	}

	public function getParam(string $name): string|int|float|bool|null
	{
		return $this->params[$name] ?? null;
	}

	/**
	 * The deepest page of the size a client may ask for: the one that starts no deeper than {@see MAX_OFFSET}.
	 */
	private static function getMaxPage(int $pageSize): int
	{
		return intdiv(self::MAX_OFFSET, $pageSize) + 1;
	}

	/**
	 * @return string[]|null the known columns in the order the client gave them; null, all of them, for none
	 */
	private static function parseColumns(mixed $columns, FieldLookup $schema): ?array
	{
		if (!is_array($columns))
		{
			return null;
		}

		$ids = [];
		foreach ($columns as $id)
		{
			if (is_string($id) && $schema->getField($id) !== null)
			{
				$ids[$id] = $id;
			}
		}

		return empty($ids) ? null : array_values($ids);
	}

	/**
	 * Form data brings a boolean of the client as the string true or false; it comes back a boolean,
	 * since the string "false" is truthy.
	 */
	private static function parseParams(array $params): array
	{
		$params = array_filter(
			$params,
			static fn($value, $name) => is_string($name) && is_scalar($value),
			ARRAY_FILTER_USE_BOTH,
		);

		return array_map(
			static fn($value) => match ($value)
			{
				'true' => true,
				'false' => false,
				default => $value,
			},
			$params,
		);
	}

	private static function parseSort(mixed $sort, FieldLookup $schema): ?Sort
	{
		if (!is_array($sort) || empty($sort['columnId']))
		{
			return null;
		}

		$field = $schema->getField((string)$sort['columnId']);
		if ($field === null || !$field->sortable)
		{
			throw new ArgumentException('Sorting by this column is not supported', 'sort');
		}

		$direction = SortDirection::tryFrom((string)($sort['direction'] ?? ''));
		if ($direction === null)
		{
			throw new ArgumentException('Unknown sort direction', 'sort');
		}

		return new Sort($field->id, $direction);
	}
}
