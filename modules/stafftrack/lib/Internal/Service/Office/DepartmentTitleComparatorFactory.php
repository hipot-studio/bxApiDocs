<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Public\Provider\Presence\PresenceIndex;

final class DepartmentTitleComparatorFactory
{
	public static function create(): DepartmentTitleComparator
	{
		try
		{
			$collator = PresenceIndex::collatorFor();
		}
		catch (\Throwable)
		{
			$collator = null;
		}

		return self::createFor($collator);
	}

	public static function createFor(?\Collator $collator): DepartmentTitleComparator
	{
		if ($collator === null)
		{
			return new MbstringDepartmentTitleComparator();
		}

		return new CollatorDepartmentTitleComparator($collator);
	}
}
