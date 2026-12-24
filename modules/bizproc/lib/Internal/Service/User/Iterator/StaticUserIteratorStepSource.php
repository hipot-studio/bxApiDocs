<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User\Iterator;

use Bitrix\Bizproc\BaseType\Value\UserIteratorStep;

/**
 * Steps known in advance, `rules['steps']` - a list of lists of user ids.
 */
final class StaticUserIteratorStepSource implements UserIteratorStepSource
{
	public function steps(array $rules, array $issued): \Generator
	{
		$steps = is_array($rules['steps'] ?? null) ? array_values($rules['steps']) : [];

		foreach (array_slice($steps, count($issued)) as $step)
		{
			yield new UserIteratorStep(is_array($step) ? array_map(intval(...), array_values($step)) : []);
		}
	}
}
