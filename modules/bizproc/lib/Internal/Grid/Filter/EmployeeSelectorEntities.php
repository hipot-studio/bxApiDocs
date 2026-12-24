<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Grid\Filter;

/**
 * Entities of the employee fields of the bizproc filters.
 */
final class EmployeeSelectorEntities
{
	private const EMPLOYEE_OPTIONS = [
		'intranetUsersOnly' => true,
		'inviteEmployeeLink' => false,
	];

	/**
	 * The provider ignores intranetUsersOnly for inactive users, and the option only lets service accounts
	 * (e.g. the anonymous shop user) in, so dismissed ones are narrowed by account kinds instead.
	 */
	private const DISMISSED_OPTIONS = [
		'inviteEmployeeLink' => false,
		'emailUsers' => false,
		'networkUsers' => false,
	];

	/**
	 * The user entity lists active employees only, so dismissed ones come from fired-user, as in
	 * Main\Filter\EntityDataProvider: their processes and templates must stay findable.
	 * Both keep the user id as the value, so the filter is read the same way.
	 */
	public static function get(): array
	{
		return [
			['id' => 'user', 'options' => self::EMPLOYEE_OPTIONS],
			['id' => 'fired-user', 'options' => self::DISMISSED_OPTIONS],
		];
	}
}
