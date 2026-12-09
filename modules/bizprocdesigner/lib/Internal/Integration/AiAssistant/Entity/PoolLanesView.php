<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity;

/**
 * Read-only projection of the lanes of a pool that the external agent reads: `[{id, title, activityIds}]` in the
 * order of the template, the members of a lane in the order of its composition. Heights and the lane fields the
 * server does not know stay out of it. The read and the comparison of what the agent sends back share this one
 * formula, so an unchanged re-send compares equal.
 */
final class PoolLanesView
{
	public const FIELD = 'poolLanes';

	private const ID_KEY = 'id';
	private const TITLE_KEY = 'title';
	private const ACTIVITY_IDS_KEY = 'activityIds';

	/**
	 * @param mixed $poolLanes the saved `node.poolLanes` of the pool
	 * @param array<string, true> $readIds ids of the blocks of the read scheme
	 * @return list<array{id: string, title: string, activityIds: list<string>}>
	 */
	public static function fromSavedLanes(mixed $poolLanes, array $readIds): array
	{
		if (!is_array($poolLanes))
		{
			return [];
		}

		$lanes = [];
		foreach ($poolLanes as $lane)
		{
			if (is_array($lane))
			{
				$lanes[] = self::lane($lane, $readIds);
			}
		}

		return $lanes;
	}

	/**
	 * The lanes the agent sent, normalized like the read; false when they are not a list of lanes.
	 *
	 * @return list<array{id: string, title: string, activityIds: list<string>}>|false
	 */
	public static function readSent(mixed $sent): array|false
	{
		if (!is_array($sent) || !array_is_list($sent))
		{
			return false;
		}

		$lanes = [];
		foreach ($sent as $lane)
		{
			if (!is_array($lane))
			{
				return false;
			}

			$lanes[] = self::lane($lane, null);
		}

		return $lanes;
	}

	/**
	 * @param list<array{id: string, title: string, activityIds: list<string>}> $lanes
	 * @param array<string, true> $presentIds
	 * @return list<array{id: string, title: string, activityIds: list<string>}>
	 */
	public static function prunedTo(array $lanes, array $presentIds): array
	{
		$pruned = [];
		foreach ($lanes as $lane)
		{
			$lane[self::ACTIVITY_IDS_KEY] = array_values(array_filter(
				$lane[self::ACTIVITY_IDS_KEY],
				static fn (string $activityId): bool => isset($presentIds[$activityId]),
			));
			$pruned[] = $lane;
		}

		return $pruned;
	}

	/**
	 * @param list<array{id: string, title: string, activityIds: list<string>}> $a
	 * @param list<array{id: string, title: string, activityIds: list<string>}> $b
	 */
	public static function same(array $a, array $b): bool
	{
		return $a === $b;
	}

	/**
	 * @param array<string, true>|null $readIds null keeps every string member
	 * @return array{id: string, title: string, activityIds: list<string>}
	 */
	private static function lane(array $lane, ?array $readIds): array
	{
		$id = $lane[self::ID_KEY] ?? null;
		$title = $lane[self::TITLE_KEY] ?? null;

		return [
			self::ID_KEY => is_string($id) ? $id : (is_int($id) ? (string)$id : ''),
			self::TITLE_KEY => is_string($title) ? $title : '',
			self::ACTIVITY_IDS_KEY => self::activityIds($lane[self::ACTIVITY_IDS_KEY] ?? null, $readIds),
		];
	}

	/**
	 * @param array<string, true>|null $readIds
	 * @return list<string>
	 */
	private static function activityIds(mixed $activityIds, ?array $readIds): array
	{
		if (!is_array($activityIds))
		{
			return [];
		}

		$ids = [];
		foreach ($activityIds as $activityId)
		{
			if (is_string($activityId) && ($readIds === null || isset($readIds[$activityId])))
			{
				$ids[$activityId] = $activityId;
			}
		}

		return array_values($ids);
	}
}
