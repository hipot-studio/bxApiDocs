<?php

namespace Bitrix\Crm\AutomatedSolution\Support;

/**
 * The snapshot of the workplaces a type form showed when it was opened: intranet custom section ids and titles.
 * With the snapshot the provided list of workplaces is not the whole set: only the workplaces of the snapshot
 * that were removed from the list are deleted and only the titles that differ from the snapshot are written.
 */
final class CustomSectionsSnapshot
{
	/**
	 * @return array<array{ID: int, TITLE: string}>|null null if the value is not a valid snapshot
	 */
	public static function normalize(mixed $value): ?array
	{
		if ($value === '' || $value === [])
		{
			return [];
		}

		if (!is_array($value) || !array_is_list($value))
		{
			return null;
		}

		$snapshot = [];
		foreach ($value as $item)
		{
			if (!is_array($item))
			{
				return null;
			}

			$id = self::normalizeId($item['ID'] ?? null);
			$title = $item['TITLE'] ?? null;
			if ($id === null || !is_string($title) || isset($snapshot[$id]))
			{
				return null;
			}

			$snapshot[$id] = [
				'ID' => $id,
				'TITLE' => $title,
			];
		}

		return array_values($snapshot);
	}

	/**
	 * @param array $provided provided custom sections, as the CUSTOM_SECTIONS field
	 * @param array<array{ID: int, TITLE: string}> $snapshot normalized snapshot
	 * @param int[] $existingIds ids of the existing intranet custom sections
	 *
	 * @return array{add: array[], update: array[], delete: int[]}
	 */
	public static function plan(array $provided, array $snapshot, array $existingIds): array
	{
		$snapshotTitles = array_column($snapshot, 'TITLE', 'ID');
		$existing = array_flip(array_map('intval', $existingIds));

		$add = [];
		$update = [];
		$providedIds = [];
		foreach ($provided as $section)
		{
			$id = is_array($section) ? ($section['ID'] ?? null) : null;
			if ($id === null || (is_string($id) && str_starts_with($id, 'new')))
			{
				$add[] = $section;

				continue;
			}

			$id = (int)$id;
			if ($id <= 0)
			{
				continue;
			}

			$providedIds[$id] = true;
			// a title that is not a scalar is not a title, so it is not a rename
			if (
				isset($snapshotTitles[$id], $existing[$id], $section['TITLE'])
				&& is_scalar($section['TITLE'])
				&& (string)$section['TITLE'] !== $snapshotTitles[$id]
			)
			{
				$update[] = $section;
			}
		}

		$delete = [];
		foreach (array_keys($snapshotTitles) as $id)
		{
			if (isset($existing[$id]) && !isset($providedIds[$id]))
			{
				$delete[] = $id;
			}
		}

		return [
			'add' => $add,
			'update' => $update,
			'delete' => $delete,
		];
	}

	private static function normalizeId(mixed $id): ?int
	{
		if (is_int($id))
		{
			return $id > 0 ? $id : null;
		}

		if (is_string($id) && preg_match('/^[1-9]\d*$/', $id))
		{
			return (int)$id;
		}

		return null;
	}
}
