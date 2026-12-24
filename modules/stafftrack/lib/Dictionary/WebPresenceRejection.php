<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Dictionary;

enum WebPresenceRejection: string
{
	case NOT_ALLOWED = 'not_allowed';
	case NO_CONSENT = 'no_consent';
	case OUTSIDE_WORK_DAY = 'outside_work_day';
	case INVALID_POINT = 'invalid_point';
	case ACCURACY = 'accuracy';
	case MOBILE_FRESH = 'mobile_fresh';
	case RATE_LIMIT = 'rate_limit';
	case STORAGE = 'storage';
	case NETWORK_MISS = 'network_miss';

	public static function isPlaceRecorded(?self $rejection): bool
	{
		return $rejection === null || $rejection === self::RATE_LIMIT;
	}
}
