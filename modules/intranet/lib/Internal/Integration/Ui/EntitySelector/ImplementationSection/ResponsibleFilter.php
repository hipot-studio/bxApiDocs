<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\UI\EntitySelector\ImplementationSection;

use Bitrix\Main\Loader;
use Bitrix\UI\EntitySelector\BaseFilter;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;

class ResponsibleFilter extends BaseFilter
{
	public function __construct()
	{
		parent::__construct();
	}

	public function isAvailable(): bool
	{
		return Loader::includeModule('ui');
	}

	public function apply(array $items, Dialog $dialog): void
	{
		foreach ($items as $item)
		{
			if (!$item instanceof Item)
			{
				continue;
			}

			if (
				in_array($item->getEntityType(), ['employee', 'integrator'], true)
				&& $item->getCustomData()->get('invited') !== true
			)
			{
				continue;
			}

			$item
				->setHidden(true)
				->setSearchable(false)
				->setAvailableInRecentTab(false)
			;
		}
	}
}
