<?php

declare(strict_types=1);

namespace Bitrix\Booking\Provider\Trait;

use Bitrix\Booking\Entity\BaseEntityCollection;
use Bitrix\Booking\Internals\Container;

trait ClientTrait
{
	public function withClientsData(
		BaseEntityCollection $entityCollection,
		int $userId,
		bool $checkPermissions = true,
	): self
	{
		$clientCollections = [];

		foreach ($entityCollection as $entity)
		{
			$clientCollections[] = $entity->getClientCollection();
		}

		Container::getCrmClientDataLoader()->loadDataForCollection($userId, $checkPermissions, ...$clientCollections);

		return $this;
	}
}
