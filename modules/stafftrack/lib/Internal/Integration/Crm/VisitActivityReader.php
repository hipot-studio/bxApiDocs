<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Provider\Activity\ActivityProvider;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListFilter;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListSort;
use Bitrix\Main\DB\Order;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Result;
use Bitrix\Recyclebin\Recyclebin;

class VisitActivityReader
{
	private const LEGACY_ACTIVITY_CLASS = 'CCrmActivity';
	private const LEGACY_LIST_ACCESS_DENIED = 'CRM_ACTIVITY_ACCESS_DENIED';

	/**
	 * The section can show completion of its linked visit activities regardless of access to the deal.
	 *
	 * @param list<int> $activityIds activity IDs from stored visits
	 * @return array<int, true> IDs of completed visit activities
	 */
	public function closedVisitIds(int $userId, array $activityIds): array
	{
		if ($activityIds === [])
		{
			return [];
		}

		$list = [$this->provider($userId), 'getList'];
		if (!is_callable($list))
		{
			throw new VisitActivityCompletionUnavailable();
		}

		$activityIds = array_values(array_unique($activityIds));
		$closed = [];
		foreach (array_chunk($activityIds, ActivityProvider::MAX_LIMIT) as $portion)
		{
			/** @var Result $result */
			$result = $list(
				new ActivityListFilter(
					conditions: (new ConditionTree())
						->whereIn('id', $portion)
						->where('providerId', VisitActivityGateway::PROVIDER_ID)
						->where('isCompleted', true),
				),
				new ActivityListSort(['id' => Order::Asc]),
				new Pager(count($portion)),
				['id'],
			);
			if (!$result->isSuccess() && $result->getError()?->getCode() === self::LEGACY_LIST_ACCESS_DENIED)
			{
				// Older CRM versions expose the V2 batch list only to portal administrators.
				return $this->closedVisitIdsInLegacyCrm($activityIds);
			}

			foreach ($this->activityItems($result) as $item)
			{
				$closed[$item[ActivityProvider::DATA_ACTIVITY]->getId()] = true;
			}
		}

		return $closed;
	}

	/**
	 * Visit activities inherit read access from their CRM bindings. The caller has checked read access
	 * to each expected deal; this verifies that the live activity is a visit still bound to that deal.
	 *
	 * @param array<int, int> $readableDealByActivity activity ID => expected readable deal ID
	 * @return array<int, true> IDs of visits in those deals
	 */
	public function linkedVisitIds(array $readableDealByActivity): array
	{
		if ($readableDealByActivity === [])
		{
			return [];
		}

		$linked = [];
		foreach ($this->legacyVisitRows(
			array_keys($readableDealByActivity),
			['=BINDING_OWNER_TYPE_ID' => EntityType::DEAL],
			['ID', 'BINDING_OWNER_ID'],
		) as $row)
		{
			$activityId = (int)$row['ID'];
			if (($readableDealByActivity[$activityId] ?? null) === (int)$row['BINDING_OWNER_ID'])
			{
				$linked[$activityId] = true;
			}
		}

		return $linked;
	}

	/**
	 * @param list<int> $activityIds
	 * @return array<int, true>
	 */
	private function closedVisitIdsInLegacyCrm(array $activityIds): array
	{
		$closed = [];
		foreach ($this->legacyVisitRows($activityIds, ['=COMPLETED' => 'Y'], ['ID']) as $row)
		{
			$closed[(int)$row['ID']] = true;
		}

		return $closed;
	}

	/**
	 * @param list<int> $activityIds
	 * @param list<string> $select
	 * @return iterable<array>
	 */
	protected function legacyVisitRows(array $activityIds, array $conditions, array $select): iterable
	{
		$list = [self::LEGACY_ACTIVITY_CLASS, 'GetList'];
		if (!Loader::includeModule('crm') || !is_callable($list))
		{
			throw new VisitActivityCompletionUnavailable();
		}

		foreach (array_chunk($activityIds, ActivityProvider::MAX_LIMIT) as $portion)
		{
			$rows = $list(
				[],
				[
					'@ID' => $portion,
					'=PROVIDER_ID' => VisitActivityGateway::PROVIDER_ID,
					'CHECK_PERMISSIONS' => 'N',
				] + $conditions,
				false,
				false,
				$select,
			);
			$fetch = [$rows, 'Fetch'];
			if (!is_callable($fetch))
			{
				throw new VisitActivityCompletionUnavailable();
			}

			while (is_array($row = $fetch()))
			{
				yield $row;
			}
		}
	}

	/**
	 * The caller checks the right to the owning deal before passing its activity.
	 *
	 * @param list<int> $activityIds
	 * @return array<int, true> original IDs confirmed in the CRM recycle bin
	 */
	public function recycledByIds(array $activityIds): array
	{
		if ($activityIds === [] || !Loader::includeModule('recyclebin') || !class_exists(Recyclebin::class))
		{
			return [];
		}

		if (in_array('findIds', get_class_methods(Recyclebin::class), true))
		{
			return array_fill_keys(array_map('intval', Recyclebin::findIds('crm', 'crm_activity', $activityIds)), true);
		}

		return array_fill_keys(
			array_filter($activityIds, static fn (int $id): bool => Recyclebin::findId('crm', 'crm_activity', $id) > 0),
			true,
		);
	}

	private function activityItems(Result $result): array
	{
		$items = $result->getData()[ActivityProvider::DATA_ITEMS] ?? null;
		if (!$result->isSuccess() || !is_array($items))
		{
			throw new VisitActivityCompletionUnavailable();
		}

		return $items;
	}

	protected function provider(int $userId): ?object
	{
		return Loader::includeModule('crm') && class_exists(ActivityProvider::class)
			? new ActivityProvider($userId)
			: null;
	}
}
