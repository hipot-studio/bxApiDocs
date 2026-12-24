<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The time of the way between the places of a date. The way is directed: from A to B and from B to A by roads differ.
 */
interface TravelTimes
{
	/**
	 * @param string $key {@see PlaceKey}
	 * @return bool the source knows the place: by roads the matrix has its row, by the straight line its coordinates
	 */
	public function has(string $key): bool;

	/**
	 * @param string $fromKey {@see PlaceKey}
	 * @param string $toKey {@see PlaceKey}
	 * @return Leg|null null when the source has no time for the way; from a known place to itself the way is zero
	 */
	public function leg(string $fromKey, string $toKey): ?Leg;
}
