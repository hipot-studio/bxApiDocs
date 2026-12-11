<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

interface ValueUsageProvider
{
	/** @param list<int> $objectIds Saved positive object identifiers. */
	public function get(int $bindingId, array $objectIds): ValueUsageSnapshot;
}
