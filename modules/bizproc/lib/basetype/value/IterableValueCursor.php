<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\BaseType\Value;

/**
 * One walk over an {@see IterableValue}: the cursor keeps the position, the value keeps the items given out.
 *
 * Rules for an implementation, the cursor lives in the saved instance of a process:
 * - the class is final and is listed in {@see UnserializeAllowedClasses::ITERABLE_VALUES};
 * - it is serialized with a reference to its value and with scalars and arrays only;
 * - __unserialize and __wakeup call no method of the value: it may be not restored yet;
 *   restoring, __wakeup and __destruct have no side effects;
 * - broken data give an empty walk, never an exception.
 */
interface IterableValueCursor
{
	/**
	 * The next item of the walk; null means the walk is over, and every call after it gives null as well.
	 */
	public function next(): ?IterableValueItem;
}
