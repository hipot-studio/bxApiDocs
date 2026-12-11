<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Entity\Binding\Binding;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;

final class ValueProtection
{
	public function validate(?Binding $old, ?Binding $next, ValueUsageSnapshot $usage): void
	{
		if ($old === null)
		{
			return;
		}
		$usage->assertComplete(array_column($old->objects, 'id'));
		if ($next === null)
		{
			if ($old->connectedTypes !== [])
			{
				throw new RuleViolation('CONNECTED');
			}
			if ($usage->bindingHasValues)
			{
				throw new RuleViolation('HAS_VALUES');
			}

			return;
		}
		$objects = [];
		foreach ($next->objects as $object)
		{
			if ($object->id !== null)
			{
				$objects[$object->id] = $object;
			}
		}
		foreach ($old->objects as $object)
		{
			$replacement = $objects[$object->id] ?? null;
			if ($usage->objectPresence[$object->id])
			{
				if ($replacement === null)
				{
					throw new RuleViolation('OBJECT_HAS_VALUES', ['OBJECT_CODE' => $object->code]);
				}
				if ($object->sourceTypeId !== $replacement->sourceTypeId)
				{
					throw new RuleViolation('SOURCE_HAS_VALUES', ['OBJECT_CODE' => $object->code]);
				}
			}
			if ($replacement !== null && $object->multiple && !$replacement->multiple)
			{
				foreach ($usage->ownerCounts[$object->id] as $owners)
				{
					if (in_array(2, $owners, true))
					{
						throw new RuleViolation('MULTIPLE_VALUES', ['OBJECT_CODE' => $object->code]);
					}
				}
			}
		}
	}
}
