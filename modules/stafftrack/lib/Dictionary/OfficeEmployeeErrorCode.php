<?php

namespace Bitrix\StaffTrack\Dictionary;

/**
 * The wire codes of the staff of an office. They live apart from {@see OfficeErrorCode} because most of
 * them answer about a person rather than about the office: a reason per employee travels in the data of
 * the answer, not as an error of the call.
 */
final class OfficeEmployeeErrorCode
{
	public const NOT_FOUND = 'STAFFTRACK_OFFICE_EMPLOYEE_NOT_FOUND';
	public const NO_STRUCTURE = 'STAFFTRACK_OFFICE_EMPLOYEE_NO_STRUCTURE';
	public const SAVE_FAILED = 'STAFFTRACK_OFFICE_EMPLOYEE_SAVE_FAILED';
	public const TOO_MANY_CODES = 'STAFFTRACK_OFFICE_EMPLOYEE_TOO_MANY_CODES';
	public const UNSUPPORTED_CODE = 'STAFFTRACK_OFFICE_EMPLOYEE_UNSUPPORTED_CODE';
	public const TOO_MANY = 'STAFFTRACK_OFFICE_EMPLOYEE_TOO_MANY';
	public const MOVES_CHANGED = 'STAFFTRACK_OFFICE_EMPLOYEE_MOVES_CHANGED';
	public const SELECTION_TOO_LARGE = 'STAFFTRACK_OFFICE_EMPLOYEE_SELECTION_TOO_LARGE';

	/**
	 * The ceiling of the calls that take people by identifier rather than by code of the selector - the
	 * removal and the assignment of the chosen employees without an office: a code of the selector would
	 * report a limit these calls do not have.
	 */
	public const TOO_MANY_USER_IDS = 'STAFFTRACK_OFFICE_EMPLOYEE_TOO_MANY_USER_IDS';
}
