<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Selection;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\ArgumentException;

/**
 * Splits the two read paths by the same flag the group-action framework already uses
 * (`crm/lib/controller/autorun/base.php`): `\CCrmOwnerType::isUseDynamicTypeBasedApproach()`.
 */
final class ItemSelectorFactory
{
	public function create(int $entityTypeId, array $select = ['ID']): ItemSelector
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			throw new ArgumentException('No factory for entity type ' . $entityTypeId);
		}

		return \CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId)
			? new FactoryItemSelector($factory, $select)
			: new LegacyItemSelector($factory, $select)
		;
	}
}

