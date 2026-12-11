<?php

namespace Bitrix\Crm\Service\Timeline\OriginActivity;

use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Timeline\Entity\TimelineBindingTable;
use Bitrix\Crm\Timeline\Entity\TimelineTable;
use Bitrix\Crm\Timeline\TimelineType;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use CCrmOwnerType;

/**
 * Tells whether a record of the activity can be in the timeline of the owner card.
 */
final class BindingResolver
{
	private const BATCH_SIZE = 500;

	/** @var array<string, bool> */
	private array $cache = [];

	public function isBoundToOwner(int $ownerTypeId, int $ownerId, int $activityId): bool
	{
		if ($activityId <= 0 || $ownerId <= 0)
		{
			return false;
		}

		$key = "{$ownerTypeId}:{$ownerId}:{$activityId}";
		if (!array_key_exists($key, $this->cache))
		{
			$this->cache[$key] = $this->queryIsBound($ownerTypeId, $ownerId, $activityId);
		}

		return $this->cache[$key];
	}

	public function preload(int $ownerTypeId, int $ownerId, array $activityIds): void
	{
		if ($ownerId <= 0)
		{
			return;
		}

		$missingIds = [];
		foreach ($activityIds as $activityId)
		{
			$activityId = (int)$activityId;
			$key = "{$ownerTypeId}:{$ownerId}:{$activityId}";
			if ($activityId > 0 && !array_key_exists($key, $this->cache))
			{
				$missingIds[$activityId] = $activityId;
			}
		}

		foreach (array_chunk($missingIds, self::BATCH_SIZE) as $chunk)
		{
			$result = $this->createBindingQuery($ownerTypeId, $ownerId)
				->whereIn('ID', $chunk)
				->setDistinct()
				->exec()
			;
			$boundIds = [];
			while ($row = $result->fetch())
			{
				$boundIds[(int)$row['ID']] = true;
			}
			foreach ($chunk as $activityId)
			{
				$this->cache["{$ownerTypeId}:{$ownerId}:{$activityId}"] = isset($boundIds[$activityId]);
			}
		}
	}

	private function queryIsBound(int $ownerTypeId, int $ownerId, int $activityId): bool
	{
		return $this->createBindingQuery($ownerTypeId, $ownerId)
			->where('ID', $activityId)
			->setLimit(1)
			->fetch() !== false
		;
	}

	private function createBindingQuery(int $ownerTypeId, int $ownerId): Query
	{
		return ActivityTable::query()
			->setSelect(['ID'])
			->registerRuntimeField(
				new Reference(
					'ORIGIN_ACT_BIND',
					ActivityBindingTable::class,
					Join::on('this.ID', 'ref.ACTIVITY_ID')
						->where('ref.OWNER_TYPE_ID', $ownerTypeId)
						->where('ref.OWNER_ID', $ownerId),
					['join_type' => Join::TYPE_LEFT],
				),
			)
			->registerRuntimeField(
				new Reference(
					'ORIGIN_TIMELINE',
					TimelineTable::class,
					Join::on('this.ID', 'ref.ASSOCIATED_ENTITY_ID')
						->where('ref.ASSOCIATED_ENTITY_TYPE_ID', CCrmOwnerType::Activity)
						->whereIn('ref.TYPE_ID', [TimelineType::ACTIVITY, TimelineType::CREATION]),
					['join_type' => Join::TYPE_LEFT],
				),
			)
			->registerRuntimeField(
				new Reference(
					'ORIGIN_TIMELINE_BIND',
					TimelineBindingTable::class,
					Join::on('this.ORIGIN_TIMELINE.ID', 'ref.OWNER_ID')
						->where('ref.ENTITY_TYPE_ID', $ownerTypeId)
						->where('ref.ENTITY_ID', $ownerId),
					['join_type' => Join::TYPE_LEFT],
				),
			)
			->where(
				Query::filter()
					->logic('or')
					->where(
						Query::filter()
							->where('COMPLETED', false)
							->whereNotNull('ORIGIN_ACT_BIND.ID'),
					)
					->whereNotNull('ORIGIN_TIMELINE_BIND.OWNER_ID'),
			)
		;
	}
}
