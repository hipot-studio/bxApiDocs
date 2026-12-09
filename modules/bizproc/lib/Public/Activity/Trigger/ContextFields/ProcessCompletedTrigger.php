<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

/**
 * Contract of the node «Процесс завершён» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, its condition «Длительность» and the fields it returns.
 */
final class ProcessCompletedTrigger
{
	public const TYPE = 'ProcessCompletedTrigger';

	public const PROPERTY_DURATION_MODE = 'DurationMode';
	public const PROPERTY_DURATION_VALUE = 'DurationValue';
	public const PROPERTY_DURATION_UNIT = 'DurationUnit';

	public const MODE_ANY = 'any';
	public const MODE_MORE = 'more';
	public const MODE_LESS = 'less';

	public const UNIT_MINUTES = 'minutes';
	public const UNIT_HOURS = 'hours';
	public const UNIT_DAYS = 'days';

	public const DURATION_VALUE_MIN = 1;
	public const DURATION_VALUE_MAX = 999;

	public const FIELD_DURATION = 'Duration';
	public const FIELD_DURATION_TEXT = 'DurationText';

	/**
	 * @return list<string>
	 */
	public static function getModes(): array
	{
		return [self::MODE_ANY, self::MODE_MORE, self::MODE_LESS];
	}

	/**
	 * @return list<string>
	 */
	public static function getUnits(): array
	{
		return [self::UNIT_MINUTES, self::UNIT_HOURS, self::UNIT_DAYS];
	}
}
