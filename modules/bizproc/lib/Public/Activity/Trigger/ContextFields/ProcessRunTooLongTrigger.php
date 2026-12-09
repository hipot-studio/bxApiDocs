<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

/**
 * Contract of the node «Процесс выполняется дольше N» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, its condition N and the fields it returns. The values of the
 * condition are kept in the rules of published nodes (APPLY_RULES).
 */
final class ProcessRunTooLongTrigger
{
	public const TYPE = 'ProcessRunTooLongTrigger';

	public const PROPERTY_THRESHOLD = 'Threshold';
	public const PROPERTY_THRESHOLD_UNIT = 'ThresholdUnit';

	/** Whole seconds from the start of the run to the pass of the scanner. */
	public const FIELD_DURATION_SECONDS = 'DurationSeconds';
	/** The same duration as a short text, e.g. «1 ч 20 мин». */
	public const FIELD_DURATION = 'Duration';
	/** What the run waits for at the pass of the scanner: a value of WorkflowWaitType. */
	public const FIELD_CURRENT_WAIT = 'CurrentWait';
}
