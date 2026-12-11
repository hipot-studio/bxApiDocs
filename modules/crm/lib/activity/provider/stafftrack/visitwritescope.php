<?php

declare(strict_types=1);

namespace Bitrix\Crm\Activity\Provider\StaffTrack;

/**
 * The scope of a system write of the activity «Visit»: the module of visits writes its copy into CRM.
 *
 * Inside the scope the provider lets every field through and its hooks call nothing back in the module of visits,
 * so a write of the copy never comes back as a change of the visit. The scope is a flag of the hit because
 * `checkFields` and some hooks never see the options of the operation.
 */
final class VisitWriteScope
{
	private static int $depth = 0;

	/**
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 */
	public static function run(callable $write): mixed
	{
		self::$depth++;
		try
		{
			return $write();
		}
		finally
		{
			self::$depth--;
		}
	}

	public static function isActive(): bool
	{
		return self::$depth > 0;
	}
}
