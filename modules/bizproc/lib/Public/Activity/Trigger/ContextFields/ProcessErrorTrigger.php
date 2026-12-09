<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowFaultType;

/**
 * Contract of the node «Ошибка выполнения процесса» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, its condition «Тип ошибки» and the fields it returns.
 */
final class ProcessErrorTrigger
{
	public const TYPE = 'ProcessErrorTrigger';

	/** The condition «Тип ошибки»: the values of {@see WorkflowFaultType} the node starts on. */
	public const PROPERTY_ERROR_TYPES = 'ErrorTypes';

	public const FIELD_ERROR_TEXT = 'ErrorText';
	public const FIELD_ERROR_NODE_TITLE = 'ErrorNodeTitle';
	public const FIELD_ERROR_TYPE = 'ErrorType';

	/**
	 * Every type of error, the default of the condition.
	 *
	 * @return list<string>
	 */
	public static function getErrorTypes(): array
	{
		return array_map(static fn(WorkflowFaultType $type): string => $type->value, WorkflowFaultType::cases());
	}
}
