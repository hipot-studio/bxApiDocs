<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Source;

final class DeliveryActivitySourceFactory
{
	public static function create(): DeliveryActivitySource
	{
		return new VisitActivitySource();
	}
}
