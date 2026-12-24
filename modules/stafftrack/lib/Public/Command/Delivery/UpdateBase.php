<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;

/**
 * Changes the fields of a base that came, and the zones it serves when two bases or more are stored: the given zones
 * move to it from whichever base they had, its zones that are not given are left without one. The issued routes keep
 * the base as it was at the issue.
 *
 * @phpstan-import-type BaseItem from \Bitrix\StaffTrack\Public\Provider\Delivery\BaseProvider
 */
class UpdateBase extends AbstractBaseCommand
{
	/**
	 * @param array $base the keys of {@see AddBase::execute()}; the ones that did not come are left as stored
	 * @return Result data `base` — the stored {@see BaseItem}; errors
	 *     {@see DeliveryErrorCode::BASE_NOT_FOUND}, {@see DeliveryErrorCode::BASE_INVALID},
	 *     {@see DeliveryErrorCode::ZONE_NOT_FOUND}, {@see DeliveryErrorCode::BASE_FAR_FROM_ROAD} and the codes of
	 *     the routing when the road cannot be asked
	 */
	public function execute(int $id, array $base): Result
	{
		$result = new Result();

		$mode = $this->routingMode();
		$stored = $this->baseRepository()->byIds([$id])[$id] ?? null;
		if ($stored === null)
		{
			return $result->addError(new Error('The base is not found', DeliveryErrorCode::BASE_NOT_FOUND));
		}

		$fields = $this->parseFields($base);
		$zoneIds = $this->parseZoneIds($base);
		if ($fields === null || $zoneIds === null)
		{
			return $this->invalid();
		}

		if (!$this->zonesExist($zoneIds))
		{
			return $result->addError(new Error('The zone is not found', DeliveryErrorCode::ZONE_NOT_FOUND));
		}

		$point = [$fields['latitude'] ?? $stored['latitude'], $fields['longitude'] ?? $stored['longitude']];
		$isMoved = $point !== [$stored['latitude'], $stored['longitude']];
		if ($isMoved && $mode === RoutingMode::Roads)
		{
			$road = $this->checkRoad(...$point);
			if (!$road->isSuccess())
			{
				return $road;
			}
		}

		$updated = $this->writeUnderLock(function () use ($id, $fields, $zoneIds, $base, $mode, $point): bool|Error
		{
			$current = $this->baseRepository()->byIds([$id])[$id] ?? null;
			if ($current === null)
			{
				return new Error('The base is not found', DeliveryErrorCode::BASE_NOT_FOUND);
			}
			if (
				$mode === RoutingMode::Roads
				&& (isset($fields['latitude']) || isset($fields['longitude']))
				&& $point !== [$fields['latitude'] ?? $current['latitude'], $fields['longitude'] ?? $current['longitude']]
			)
			{
				return false;
			}

			$this->baseRepository()->update($id, $fields);

			// The only base serves every zone, so there is nothing to bind
			if (array_key_exists('zoneIds', $base) && count($this->baseRepository()->listAll()) > 1)
			{
				$this->zoneRepository()->bindBase($id, $zoneIds);
			}

			return true;
		});
		if ($updated instanceof Error)
		{
			return $result->addError($updated);
		}
		if (!$updated)
		{
			return $this->busy();
		}

		$this->notifyAllDates();

		return $result->setData(['base' => $this->provider()->get($id)]);
	}
}
