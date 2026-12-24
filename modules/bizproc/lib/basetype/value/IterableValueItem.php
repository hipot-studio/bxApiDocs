<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\BaseType\Value;

/**
 * One item of an {@see IterableValue} walk.
 */
interface IterableValueItem
{
	/**
	 * The value of the iteration for the consumer.
	 */
	public function value(): mixed;
}
