<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

use Bitrix\Main\Type\DateTime;

/**
 * Contract of the node «Задание без ответа» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, its condition N and the fields of the task it returns. The values of the
 * condition are kept in the rules of published nodes (APPLY_RULES).
 */
final class ProcessTaskUnansweredTrigger
{
	public const TYPE = 'ProcessTaskUnansweredTrigger';

	public const PROPERTY_THRESHOLD = 'Threshold';
	public const PROPERTY_THRESHOLD_UNIT = 'ThresholdUnit';

	public const FIELD_TASK_ID = 'TaskId';
	public const FIELD_TASK_NAME = 'TaskName';
	/** Built by the node on the hit of the handler, with the host of the portal: the payload has no link. */
	public const FIELD_TASK_URL = 'TaskUrl';
	public const FIELD_TASK_CREATED_AT = 'TaskCreatedAt';
	/** The current executors of the task, the answered ones included. */
	public const FIELD_TASK_EXECUTORS = 'TaskExecutors';
	/** The executors who have not answered yet. */
	public const FIELD_TASK_NOT_ANSWERED = 'TaskNotAnswered';

	/** The page of a task, relative to the host of the portal. */
	public const TASK_URL_TEMPLATE = '/company/personal/bizproc/%d/';

	/**
	 * @return list<string> the fields of the task the node returns after the common ones, in their order
	 */
	public static function getOwnFieldNames(): array
	{
		return [
			self::FIELD_TASK_ID,
			self::FIELD_TASK_NAME,
			self::FIELD_TASK_URL,
			self::FIELD_TASK_CREATED_AT,
			self::FIELD_TASK_EXECUTORS,
			self::FIELD_TASK_NOT_ANSWERED,
		];
	}

	/**
	 * The data of the event the handler is started with: plain values only, the moment of the creation as a Unix
	 * timestamp ({@see ProcessControlTrigger::FIELD_STARTED_AT}) - the queue of the starts carries the data as JSON.
	 *
	 * @param list<int> $executors
	 * @param list<int> $notAnswered
	 */
	public static function toPayload(
		int $taskId,
		string $name,
		DateTime $createdAt,
		array $executors,
		array $notAnswered,
	): array
	{
		return [
			self::FIELD_TASK_ID => $taskId,
			self::FIELD_TASK_NAME => $name,
			self::FIELD_TASK_CREATED_AT => $createdAt->getTimestamp(),
			self::FIELD_TASK_EXECUTORS => array_values(array_map('intval', $executors)),
			self::FIELD_TASK_NOT_ANSWERED => array_values(array_map('intval', $notAnswered)),
		];
	}
}
