<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowWaitType;

/**
 * Contract of the node «Процесс не продвигается» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, its conditions «Режим» and N, and the fields it returns. The values of
 * the conditions are kept in the rules of published nodes (APPLY_RULES).
 */
final class ProcessStallTrigger
{
	public const TYPE = 'ProcessStallTrigger';

	public const PROPERTY_MODE = 'Mode';
	public const PROPERTY_THRESHOLD = 'Threshold';
	public const PROPERTY_THRESHOLD_UNIT = 'ThresholdUnit';

	/** «Зависание»: the run is idle and waits for nothing that resumes it. */
	public const MODE_STALL = 'stall';
	/** «Любой простой»: the run is idle whatever it waits for. */
	public const MODE_ANY = 'any';
	public const DEFAULT_MODE = self::MODE_STALL;

	/** The moment of the last progress of the run (MODIFIED). */
	public const FIELD_LAST_PROGRESS_AT = 'LastProgressAt';
	public const FIELD_IDLE_SECONDS = 'IdleSeconds';
	public const FIELD_IDLE_TEXT = 'IdleText';
	/** A value of {@see WorkflowWaitType}. */
	public const FIELD_WAIT_TYPE = 'WaitType';
	public const FIELD_TASK_ID = 'TaskId';
	public const FIELD_TASK_NAME = 'TaskName';

	/** An unknown mode is the default one. */
	public static function normalizeMode(mixed $mode): string
	{
		return $mode === self::MODE_ANY ? self::MODE_ANY : self::DEFAULT_MODE;
	}
}
