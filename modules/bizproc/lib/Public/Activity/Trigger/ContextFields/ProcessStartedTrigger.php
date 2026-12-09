<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunStartType;

/**
 * Contract of the node «Процесс запущен» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, its conditions «Тип запуска» and «Кто запустил»,
 * the fields it returns and the keys of the event payload.
 */
final class ProcessStartedTrigger
{
	public const TYPE = 'ProcessStartedTrigger';

	/** The condition «Тип запуска»: the values of {@see WorkflowRunStartType} the node starts on. */
	public const PROPERTY_RUN_START_TYPES = 'RunStartTypes';

	/** The condition «Кто запустил»: the users the node starts on, empty means anyone and no user. */
	public const PROPERTY_STARTED_BY_USERS = 'StartedByUsers';

	public const FIELD_RUN_START_TYPE = 'RunStartType';
	public const FIELD_PARENT_WORKFLOW_ID = 'ParentWorkflowId';

	public const PAYLOAD_RUN_START_TYPE = 'runStartType';
	public const PAYLOAD_PARENT_WORKFLOW_ID = 'parentWorkflowId';

	/**
	 * Every type of start, the default of the condition.
	 *
	 * @return list<string>
	 */
	public static function getRunStartTypes(): array
	{
		return array_map(
			static fn(WorkflowRunStartType $type): string => $type->value,
			WorkflowRunStartType::cases(),
		);
	}
}
