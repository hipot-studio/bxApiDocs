<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Dto;

use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarker;

enum CheckInMarkerKind: string
{
	case Manual = PeriodMarker::KIND_MANUAL;
	case Stay = PeriodMarker::KIND_STAY;
	case Merged = PeriodMarker::KIND_MERGED;
}
