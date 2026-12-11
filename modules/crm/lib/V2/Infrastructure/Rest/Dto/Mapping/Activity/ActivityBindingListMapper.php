<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\ActivityBindingDto;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * The set of the bindings of one activity as `crm.activity.binding.*` answers it.
 *
 * The order stays the one the provider reads the rows in; nothing here sorts or deduplicates.
 */
final class ActivityBindingListMapper
{
	/**
	 * @param ActivityBinding[] $bindings
	 * @return DtoCollection<ActivityBindingDto>
	 */
	public function map(array $bindings): DtoCollection
	{
		$collection = new DtoCollection(ActivityBindingDto::class);
		foreach ($bindings as $binding)
		{
			$dto = new ActivityBindingDto();
			$dto->entityTypeId = $binding->getOwnerType()->getId();
			$dto->entityId = $binding->getOwnerId();

			$collection->add($dto);
		}

		return $collection;
	}
}
