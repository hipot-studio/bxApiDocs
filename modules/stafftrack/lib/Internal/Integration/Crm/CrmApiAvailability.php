<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\Activity\Entity\ToDo;
use Bitrix\Crm\V2\Public\Provider\Activity\ActivityProvider;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListFilter;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListSort;
use Bitrix\Crm\V2\Public\Provider\Category\CategoryProvider;
use Bitrix\Crm\V2\Public\Provider\Category\StageProvider;
use Bitrix\Crm\V2\Public\Provider\Item\CompanyProvider;
use Bitrix\Crm\V2\Public\Provider\Item\ContactProvider;
use Bitrix\Crm\V2\Public\Provider\Item\DealProvider;
use Bitrix\Main\Loader;

/**
 * Whether the installed crm has every API the deliveries section reads deals, clients and stages through, creates
 * the activity with and looks the activity of a stop up in the activities of its deal with. crm is not a dependency
 * of the stafftrack install, and an older crm may lack the V2 providers or the list of the activities of a deal, so
 * the presence of the module alone does not answer it.
 */
class CrmApiAvailability
{
	private const REQUIRED_CLASSES = [
		DealProvider::class,
		CompanyProvider::class,
		ContactProvider::class,
		CategoryProvider::class,
		StageProvider::class,
		ToDo::class,
		ActivityProvider::class,
		ActivityListFilter::class,
		ActivityListSort::class,
	];

	/** Methods an older crm lacks while it has their classes: class => names of the methods. */
	private const REQUIRED_METHODS = [
		// The activity provider came to crm before its list of the activities of a deal.
		ActivityProvider::class => ['getListInContext'],
	];

	public function isAvailable(): bool
	{
		if (!Loader::includeModule('crm'))
		{
			return false;
		}

		foreach (self::REQUIRED_CLASSES as $className)
		{
			if (!class_exists($className))
			{
				return false;
			}
		}

		foreach (self::REQUIRED_METHODS as $className => $methods)
		{
			foreach ($methods as $method)
			{
				if (!method_exists($className, $method))
				{
					return false;
				}
			}
		}

		return true;
	}
}
