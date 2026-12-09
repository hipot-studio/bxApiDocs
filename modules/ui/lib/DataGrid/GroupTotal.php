<?php

namespace Bitrix\UI\DataGrid;

/**
 * The totals of a group a column of the aggregate {@see Aggregate::People} or {@see Aggregate::Distribution} shows
 * under it, for {@see Group::$aggregates}. A sum is a value as a cell of its column shows it.
 */
final class GroupTotal
{
	/**
	 * @param array[] $users the people the header shows photos of, the busiest first, as {@see Value::user()} gives
	 *   them; the grid shows three
	 * @param int $count how many different people the rows of the group have in all
	 */
	public static function people(array $users, int $count): array
	{
		return [
			'users' => array_values($users),
			'count' => max($count, count($users)),
		];
	}

	/**
	 * @param array<int, array{0: EnumOption, 1: int}> $items each value of the list and the rows of the group that
	 *   have it, in the order of the options; a value no row has is left out
	 */
	public static function distribution(array $items): array
	{
		$result = [];
		foreach ($items as [$option, $count])
		{
			if ($count > 0)
			{
				$result[] = [...$option->toArray(), 'count' => $count];
			}
		}

		return ['items' => $result];
	}
}
