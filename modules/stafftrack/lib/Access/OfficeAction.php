<?php

namespace Bitrix\StaffTrack\Access;

class OfficeAction
{
	public const ADD = 'office_add';
	public const UPDATE = 'office_update';
	public const DELETE = 'office_delete';

	/** Reading and changing who sees the staff of an office: the mode, the requests and the accesses. */
	public const MANAGE_ACCESS = 'office_manage_access';
}
