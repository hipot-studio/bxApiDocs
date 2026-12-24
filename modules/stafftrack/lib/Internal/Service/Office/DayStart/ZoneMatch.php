<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\DayStart;

/**
 * Where a point stands against the zone of an office, the accuracy of the point taken into account.
 */
enum ZoneMatch
{
	/** In the zone, with an accuracy no wider than the zone. */
	case Inside;
	/** Far enough from the zone that the circle of accuracy does not touch it. */
	case Outside;
	/** The circle of accuracy touches the zone, but the point cannot be told to be in it. */
	case Uncertain;
	/** There is no office to weigh the point against. */
	case NoOffice;
}
