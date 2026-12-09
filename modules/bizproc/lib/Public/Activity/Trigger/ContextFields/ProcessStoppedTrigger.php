<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowFinishReason;

/**
 * Contract of the node «Процесс остановлен» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, its conditions «Причина» and «Кто остановил» and the fields it returns.
 */
final class ProcessStoppedTrigger
{
	public const TYPE = 'ProcessStoppedTrigger';

	/** The condition «Причина»: the codes of the reasons of a stop ({@see self::getStopReasons()}). */
	public const PROPERTY_STOP_REASONS = 'StopReasons';
	/** The condition «Кто остановил»: users, empty - anyone; it filters only a stop by hand. */
	public const PROPERTY_STOPPED_BY_USERS = 'StoppedByUsers';

	public const FIELD_STOP_REASON = 'StopReason';
	public const FIELD_STOP_REASON_NAME = 'StopReasonName';
	public const FIELD_STOPPED_BY = 'StoppedBy';
	public const FIELD_STATE_TITLE = 'StateTitle';

	/**
	 * The reasons of a stop: every reason of the end of a run but an error and a completion.
	 *
	 * @return list<string>
	 */
	public static function getStopReasons(): array
	{
		$stopReasons = array_filter(
			WorkflowFinishReason::cases(),
			static fn(WorkflowFinishReason $reason): bool => !in_array(
				$reason,
				[WorkflowFinishReason::Error, WorkflowFinishReason::Completed],
				true,
			),
		);

		return array_values(array_map(static fn(WorkflowFinishReason $reason): string => $reason->value, $stopReasons));
	}

	/**
	 * The default of the condition «Причина»: every reason but the publication.
	 *
	 * @return list<string>
	 */
	public static function getDefaultStopReasons(): array
	{
		return array_values(array_diff(self::getStopReasons(), [WorkflowFinishReason::Publication->value]));
	}
}
