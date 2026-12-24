<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office;

use Bitrix\StaffTrack\Dictionary\OfficeEmployeeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\ResultErrorMap;
use Bitrix\StaffTrack\Public\Command\Office\OfficeDto;
use Bitrix\StaffTrack\Public\Provider\EmployeeOfficeProvider;

final class OfficeResultErrorMap
{
	public const REASON_CREATE = 'OFFICE_CREATE';
	public const REASON_UPDATE = 'OFFICE_UPDATE';
	public const REASON_DELETE = 'OFFICE_DELETE';
	public const REASON_PROFILE = 'EMPLOYEE_PROFILE';
	public const REASON_DEPARTMENT = 'DEPARTMENT_LOCATIONS';

	private const NOT_FOUND_CODES = [
		OfficeErrorCode::NOT_FOUND,
		EmployeeOfficeProvider::ERROR_USER_NOT_FOUND,
	];

	private const ACCESS_DENIED_CODES = [
		OfficeErrorCode::ACCESS_DENIED,
	];

	private const VALIDATION_FIELD_BY_CODE = [
		OfficeDto::ERROR_INVALID_TITLE => 'fields.title',
		OfficeDto::ERROR_INVALID_COORDS => 'fields.address',
		OfficeDto::ERROR_INVALID_RADIUS => 'fields.geoRadius',
		OfficeDto::ERROR_INVALID_ADDRESS => 'fields.address.value',
		OfficeDto::ERROR_INVALID_WORK_TIME => 'fields.workingHours',
		OfficeDto::ERROR_INVALID_DESCRIPTION => 'fields.description',
		OfficeDto::ERROR_INVALID_WORK_DAYS => 'fields.workingDays',
		OfficeErrorCode::OFFICE_MANAGER_INACTIVE => 'fields.officeManager.id',
		OfficeErrorCode::OFFICE_MANAGER_EXTERNAL => 'fields.officeManager.id',
		OfficeErrorCode::INVALID_PHOTO_FILE => 'file',
		OfficeErrorCode::TRANSFER_TARGET_NOT_FOUND => 'targetOfficeId',
		OfficeErrorCode::INVALID_TRANSFER_TARGET => 'targetOfficeId',
		OfficeEmployeeErrorCode::TOO_MANY_CODES => '',
		OfficeEmployeeErrorCode::UNSUPPORTED_CODE => '',
		OfficeEmployeeErrorCode::SELECTION_TOO_LARGE => '',
		OfficeEmployeeErrorCode::TOO_MANY => '',
	];

	private const CONFLICT_CODES = [
		OfficeErrorCode::GEO_ZONE_OVERLAP,
		OfficeEmployeeErrorCode::MOVES_CHANGED,
		OfficeErrorCode::PHOTO_LIMIT_REACHED,
		OfficeErrorCode::BUSY,
		OfficeErrorCode::VERSION_CONFLICT,
	];

	/**
	 * @param array<string, string> $fieldOverrides
	 */
	public static function create(array $fieldOverrides = []): ResultErrorMap
	{
		return new ResultErrorMap(
			notFoundCodes: self::NOT_FOUND_CODES,
			accessDeniedCodes: self::ACCESS_DENIED_CODES,
			validationFieldByCode: array_replace(self::VALIDATION_FIELD_BY_CODE, $fieldOverrides),
			conflictCodes: self::CONFLICT_CODES,
		);
	}
}
