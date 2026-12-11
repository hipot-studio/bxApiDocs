<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;

/** Temporary adapter for slice 1/6, before the value storage is introduced in 3/6. */
final class NullValueUsageProvider implements ValueUsageProvider
{
	public function get(int $bindingId, array $objectIds): ValueUsageSnapshot
	{
		if ($bindingId <= 0)
		{
			throw new RuleViolation('VALUES_UNAVAILABLE');
		}
		$presence = [];
		$counts = [];
		foreach ($objectIds as $id)
		{
			if (!is_int($id))
			{
				throw new \TypeError('Expected a saved object identifier.');
			}
			if ($id <= 0)
			{
				throw new RuleViolation('VALUES_UNAVAILABLE');
			}
			$presence[$id] = false;
			$counts[$id] = [];
		}

		return new ValueUsageSnapshot(false, $presence, $counts);
	}
}
