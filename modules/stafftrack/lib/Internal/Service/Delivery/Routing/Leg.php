<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The way from one place to another in the direction of the drive.
 */
final class Leg
{
	/**
	 * @param int $seconds the time of the way with the reserve
	 * @param int|null $meters by roads; null by the straight line, where the km are not shown
	 */
	public function __construct(
		public readonly int $seconds,
		public readonly ?int $meters,
	)
	{
	}
}
