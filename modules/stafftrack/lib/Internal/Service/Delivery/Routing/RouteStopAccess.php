<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/** @phpstan-import-type PlaceOwner from StopRepository */
final class RouteStopAccess
{
	public function __construct(
		private readonly DealReader $deals = new DealReader(),
		private readonly ClientReader $clients = new ClientReader(),
	)
	{
	}

	/**
	 * A stop without a visit shows its registry place only to readers of both its deal and its client.
	 *
	 * @param array<int, PlaceOwner> $stops
	 * @return array<int, true> by stop id
	 */
	public function hiddenIds(int $userId, array $stops): array
	{
		$stops = array_values(array_filter($stops, static fn (array $stop): bool => $stop['visitId'] === null));
		if ($stops === [])
		{
			return [];
		}

		$deals = $this->deals->byIds($userId, array_values(array_unique(array_column($stops, 'dealId'))));
		$clientIds = [];
		$hiddenIds = [];
		foreach ($stops as $stop)
		{
			$deal = $deals[$stop['dealId']] ?? null;
			if ($deal !== null && !$deal['restricted'])
			{
				$clientIds[$stop['clientType']][$stop['clientId']] = $stop['clientId'];
			}
			else
			{
				$hiddenIds[$stop['id']] = true;
			}
		}

		$names = [];
		foreach ($clientIds as $type => $ids)
		{
			$names[$type] = $this->clients->names($userId, $type, array_values($ids));
		}

		foreach ($stops as $stop)
		{
			if (!isset($names[$stop['clientType']][$stop['clientId']]))
			{
				$hiddenIds[$stop['id']] = true;
			}
		}

		return $hiddenIds;
	}
}
