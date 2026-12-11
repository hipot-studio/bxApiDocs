<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

interface SearchStorageSchemaInterface
{
	public function isTypeAvailable(int $typeId): bool;

	public function exists(int $typeId): bool;
}
