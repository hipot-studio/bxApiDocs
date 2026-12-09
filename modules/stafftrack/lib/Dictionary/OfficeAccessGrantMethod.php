<?php

namespace Bitrix\StaffTrack\Dictionary;

/**
 * How an access to the staff of an office was granted: a request of the employee was approved, or the access was
 * opened by hand with no request.
 */
enum OfficeAccessGrantMethod: string
{
	case REQUEST = 'request';
	case MANUAL = 'manual';
}
