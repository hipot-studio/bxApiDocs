<?php

namespace Bitrix\Location\Routing;

use Bitrix\Location\Geometry\Type\Point;

final class Waypoint
{
	public function __construct(private readonly Point $point)
	{
	}

	public function getPoint(): Point
	{
		return $this->point;
	}
}
