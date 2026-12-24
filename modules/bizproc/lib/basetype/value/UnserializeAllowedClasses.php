<?php

namespace Bitrix\Bizproc\BaseType\Value;

use Bitrix\Main;

final class UnserializeAllowedClasses
{
	public const DATE_VALUES = [
		Date::class,
		DateTime::class,
		Time::class,
		Main\Type\Date::class,
		Main\Type\DateTime::class,
		\DateTime::class,
		\DateTimeZone::class,
	];

	/** Every implementation of IterableValue and IterableValueCursor kept in the saved instance of a process. */
	public const ITERABLE_VALUES = [
		UserIterator::class,
		UserIteratorCursor::class,
	];
}
