<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\BaseType\Value;

/**
 * A value its consumer walks one item at a time by a cursor.
 *
 * - An item given out by any cursor is kept in the value; the next cursor reads it from the memory as it was.
 * - The other items are computed at the moment of IterableValueCursor::next() and kept.
 * - The value holds no position of a walk: the position belongs to the cursor.
 * - A copy made by clone is walked independently of the original.
 * - The object is serialized with scalars and arrays only.
 * - Every implementation is listed in {@see UnserializeAllowedClasses::ITERABLE_VALUES}.
 */
interface IterableValue
{
	/**
	 * A new walk over this object from the first item, without a copy.
	 */
	public function cursor(): IterableValueCursor;

	/**
	 * The type of one item for the properties of the consumer, as setPropertiesTypes takes it.
	 *
	 * @return array{Type: string, Multiple: bool}
	 */
	public function itemType(): array;
}
