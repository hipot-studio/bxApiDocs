<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

final class QueuedOptimizationMessage extends AbstractMessage
{
	public const QUEUE = 'stafftrack_delivery_route_optimization';

	public function __construct(public readonly int $optimizationId)
	{
	}
}
