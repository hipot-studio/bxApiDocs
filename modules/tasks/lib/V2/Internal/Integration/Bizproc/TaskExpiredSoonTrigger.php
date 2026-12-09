<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Bizproc;

/**
 * Shared vocabulary of the TaskExpiredSoonTrigger node: the fields of its event and the settings its
 * properties keep in the trigger registry. The node keeps its own copies of the names it needs, because
 * the activity file is loaded outside the autoloader and outlives a rollback of this module.
 */
final class TaskExpiredSoonTrigger
{
	/** The code the node is registered under, and the TRIGGER_TYPE its row of the registry carries. */
	public const TRIGGER_TYPE = 'TaskExpiredSoonTrigger';

	public const FIELD_TASK_ID = 'TASK_ID';
	public const FIELD_DEADLINE = 'DEADLINE';

	/** Addresses one node of the template, the way the scheduled trigger of bizproc addresses it. */
	public const FIELD_TRIGGER_NAME = 'triggerName';

	public const PROPERTY_PERIOD = 'Period';
	public const PROPERTY_PERIOD_UNIT = 'PeriodUnit';

	public const UNIT_HOUR = 'hour';
	public const UNIT_DAY = 'day';

	public const MIN_PERIOD = 1;

	/** The range the node offers, per unit. Mirrored by CBPTaskExpiredSoonTrigger, pinned by its test. */
	public const MAX_PERIOD = [
		self::UNIT_HOUR => 48,
		self::UNIT_DAY => 30,
	];
}
