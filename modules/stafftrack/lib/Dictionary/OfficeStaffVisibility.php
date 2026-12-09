<?php

namespace Bitrix\StaffTrack\Dictionary;

/**
 * Who sees the staff of an office: every employee of the intranet, or only the ones the request rule lets in -
 * the assigned, the circle of custody and the granted.
 */
enum OfficeStaffVisibility: string
{
	case ALL = 'all';
	case REQUEST = 'request';
}
