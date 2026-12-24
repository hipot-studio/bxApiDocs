<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BaseMode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;

/**
 * Adds a base the zones send their drivers from. By roads the place must lie near one: a place that cannot be snapped
 * to a road is refused. A base far from its zones is saved without a warning.
 *
 * The first base serves every zone. When a second one appears, the zones that had no base stay with the first and
 * the given zones go to the new one.
 *
 * @phpstan-import-type BaseItem from \Bitrix\StaffTrack\Public\Provider\Delivery\BaseProvider
 */
class AddBase extends AbstractBaseCommand
{
	/**
	 * @param array $base {title, address?, latitude, longitude, mode?: 'N'|'S'|'F', zoneIds?: list<int>}
	 * @return Result data `base` — the stored {@see BaseItem}; errors
	 *     {@see DeliveryErrorCode::BASE_INVALID}, {@see DeliveryErrorCode::ZONE_NOT_FOUND},
	 *     {@see DeliveryErrorCode::BASE_FAR_FROM_ROAD}, {@see DeliveryErrorCode::BUSY} while another base is being
	 *     created, and the codes of the routing when the road cannot be asked
	 */
	public function execute(array $base): Result
	{
		$result = new Result();

		$mode = $this->routingMode();
		$given = $this->parseFields($base);
		$zoneIds = $this->parseZoneIds($base);
		if (
			$given === null
			|| $zoneIds === null
			|| !isset($given['title'], $given['latitude'], $given['longitude'])
		)
		{
			return $this->invalid();
		}

		$fields = [
			'title' => $given['title'],
			'address' => $given['address'] ?? null,
			'latitude' => $given['latitude'],
			'longitude' => $given['longitude'],
			'mode' => $given['mode'] ?? BaseMode::Start,
		];

		if (!$this->zonesExist($zoneIds))
		{
			return $result->addError(new Error('The zone is not found', DeliveryErrorCode::ZONE_NOT_FOUND));
		}

		if ($mode === RoutingMode::Roads)
		{
			$road = $this->checkRoad($fields['latitude'], $fields['longitude']);
			if (!$road->isSuccess())
			{
				return $road;
			}
		}

		$id = $this->writeUnderLock(function () use ($fields, $zoneIds): int
		{
			$before = array_keys($this->baseRepository()->listAll());
			$id = $this->baseRepository()->add(
				$fields['title'],
				$fields['address'],
				$fields['latitude'],
				$fields['longitude'],
				$fields['mode'],
				$this->userId,
			);

			if (count($before) === 1)
			{
				$this->zoneRepository()->bindUnbound($before[0]);
			}
			if ($before !== [])
			{
				$this->zoneRepository()->bindBase($id, $zoneIds);
			}

			return $id;
		});

		if ($id === null)
		{
			return $this->busy();
		}

		$this->notifyAllDates();

		return $result->setData(['base' => $this->provider()->get($id)]);
	}
}
