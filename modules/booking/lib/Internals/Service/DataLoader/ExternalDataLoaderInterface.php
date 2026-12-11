<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\DataLoader;

use Bitrix\Booking\Entity\BaseEntityCollection;

interface ExternalDataLoaderInterface
{
	public function loadForCollection(
		BaseEntityCollection $collection,
		int $userId,
		bool $checkPermissions = true,
	): void;
}
