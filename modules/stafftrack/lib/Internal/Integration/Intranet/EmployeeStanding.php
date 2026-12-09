<?php

namespace Bitrix\StaffTrack\Internal\Integration\Intranet;

enum EmployeeStanding: string
{
	case Eligible = 'eligible';
	case Inactive = 'inactive';
	case External = 'external';
}
