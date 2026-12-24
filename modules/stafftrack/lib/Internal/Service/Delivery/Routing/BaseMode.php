<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * What a base does to the plan: nothing (N), the drivers of its zones start from it (S), or they start from it
 * and finish at it (F).
 */
enum BaseMode: string
{
	case Ignored = 'N';
	case Start = 'S';
	case StartFinish = 'F';

	public function isStart(): bool
	{
		return $this === self::Start || $this === self::StartFinish;
	}

	public function isFinish(): bool
	{
		return $this === self::StartFinish;
	}
}
