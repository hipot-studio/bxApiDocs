<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\ArgumentException;

/**
 * The rows a group action runs on: the ids the user has checked, or all the rows of the current
 * filter of the page when every page is selected. Grouped, whole groups may be selected besides the ids:
 * the rows of the filter in those groups, loaded on the page or not.
 */
final class GroupSelection
{
	/**
	 * The most ids a selection takes: the client sends them with every step and the step sorts them;
	 * more rows go as a selection of all the rows of the filter.
	 */
	public const MAX_IDS = 5000;
	/** The most groups selected whole: a source finds their rows by the keys in one condition. */
	public const MAX_GROUPS = 500;

	/**
	 * @param array<int|string> $ids unique, in ascending order; empty for all the rows
	 * @param string[] $groups the keys of the groups selected whole ({@see Group::$key})
	 * @param string|null $groupingFieldId the field the rows are grouped by, which the keys of the groups are of
	 */
	private function __construct(
		public readonly bool $all,
		public readonly array $ids = [],
		public readonly array $groups = [],
		public readonly ?string $groupingFieldId = null,
	)
	{
	}

	/**
	 * The rows are found by the filter of the page: all of them, or those of the groups selected whole with the
	 * ids checked besides them. A source goes through them by their ids, step by step, as through all the rows.
	 */
	public function isByFilter(): bool
	{
		return $this->all || !empty($this->groups);
	}

	public static function all(): self
	{
		return new self(true);
	}

	/**
	 * @param array<int|string> $ids
	 */
	public static function ids(array $ids): self
	{
		$unique = [];
		foreach ($ids as $id)
		{
			$id = RowId::normalize($id);
			$unique[(is_int($id) ? 'i' : 's') . $id] = $id;
		}

		$ids = array_values($unique);
		usort($ids, self::compare(...));

		return new self(false, $ids);
	}

	/**
	 * Builds a selection from client input: `all` set to Y, or a list of `ids`.
	 *
	 * @throws ArgumentException
	 */
	public static function fromArray(array $data): self
	{
		$all = $data['all'] ?? null;
		if ($all === true || (is_string($all) && in_array(strtoupper($all), ['Y', '1', 'TRUE'], true)))
		{
			return self::all();
		}

		$ids = array_filter(
			(array)($data['ids'] ?? []),
			static fn($id) => is_int($id) || (is_string($id) && $id !== ''),
		);
		[$groups, $groupingFieldId] = self::parseGroups($data);

		if (empty($ids) && empty($groups))
		{
			throw new ArgumentException('Nothing is selected', 'selection');
		}

		if (count($ids) > self::MAX_IDS)
		{
			throw new ArgumentException('No more than ' . self::MAX_IDS . ' rows can be selected one by one', 'selection');
		}

		$selection = self::ids($ids);

		return empty($groups) ? $selection : new self(false, $selection->ids, $groups, $groupingFieldId);
	}

	/**
	 * The keys of the groups selected whole and the field they are of; none without the field.
	 *
	 * @return array{0: string[], 1: string|null}
	 * @throws ArgumentException
	 */
	private static function parseGroups(array $data): array
	{
		$fieldId = $data['grouping'] ?? null;
		$groups = $data['groups'] ?? null;
		if (!is_string($fieldId) || $fieldId === '' || !is_array($groups))
		{
			return [[], null];
		}

		$keys = array_values(array_unique(array_map(
			'strval',
			array_filter($groups, static fn($key) => is_string($key) || is_int($key)),
		)));
		if (count($keys) > self::MAX_GROUPS)
		{
			throw new ArgumentException('No more than ' . self::MAX_GROUPS . ' groups can be selected', 'selection');
		}

		return [$keys, empty($keys) ? null : $fieldId];
	}

	/**
	 * Ids come in ascending order, numbers by value and before the string ids, so that a step goes on
	 * after the last id it has done. The order has to be total: comparing a number with a string as two
	 * strings would give 9 < 10 < "1a" < 9, and the steps would never end.
	 */
	public static function compare(int|string $first, int|string $second): int
	{
		if (is_int($first) !== is_int($second))
		{
			return is_int($first) ? -1 : 1;
		}

		return is_int($first) ? $first <=> $second : strcmp($first, $second);
	}
}
