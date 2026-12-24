<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User\Iterator;

use Bitrix\Bizproc\BaseType\Value\UserIteratorStep;

/**
 * Builds the steps of a chain from its rules. The steps already given out are passed in, and the generator
 * continues after them: it never yields them again.
 */
interface UserIteratorStepSource
{
	/**
	 * @param list<list<int>> $issued
	 * @return \Generator<int, UserIteratorStep>
	 */
	public function steps(array $rules, array $issued): \Generator;
}
