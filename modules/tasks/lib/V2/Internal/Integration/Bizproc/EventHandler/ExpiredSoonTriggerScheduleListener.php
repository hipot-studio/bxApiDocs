<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Bizproc\EventHandler;

use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\Service\ExpiredSoonTriggerScheduleService;
use Throwable;

/**
 * Ties the schedule of a task to its own life: the task is created, its deadline moves or it enters or leaves
 * a final state, the task is deleted.
 *
 * The handler answers one question - has the schedule of this task to be rebuilt. What state the task is
 * in, and which moments follow from it, stays with the service. Every write channel of a task goes
 * through these three events - ajax, REST, import, legacy screens, robots - so the feature needs no entry
 * point of its own.
 *
 * Nothing escapes the handler: an exception out of here would turn into a failed save of the task, and a
 * schedule is not worth a task.
 */
final class ExpiredSoonTriggerScheduleListener
{
	/**
	 * A task is born without rows, so one born without a deadline needs no visit to the service: there is
	 * nothing to schedule and nothing to clean up after. Neither has the one born with a deadline anything
	 * to clean up after, which is why the creation of a task reaches the service by its own way in.
	 */
	public static function onTaskAdd(int $taskId, array $fields): void
	{
		if (empty($fields['DEADLINE']))
		{
			return;
		}

		self::guarded(static fn () => (new ExpiredSoonTriggerScheduleService())->fillByNewTask($taskId));
	}

	/**
	 * The deadline gives the moments, and the state only says whether the task waits for them at all: the
	 * schedule is rebuilt when the deadline moves or the task crosses into or out of a final state. A move
	 * between working states keeps it, as a rebuild would lose a moment that has come but is not fired yet.
	 */
	public static function onTaskUpdateInternal(Task $before, Task $after): void
	{
		$deadlineMoved = $before->deadlineTs !== $after->deadlineTs;
		$waitingChanged = ExpiredSoonTriggerScheduleService::isFinalStatus($before->status)
			!== ExpiredSoonTriggerScheduleService::isFinalStatus($after->status)
		;

		if (!$deadlineMoved && !$waitingChanged)
		{
			return;
		}

		$taskId = (int)$after->getId();

		self::guarded(static fn () => (new ExpiredSoonTriggerScheduleService())->syncByTask($taskId));
	}

	/**
	 * The event is dispatched on every deletion going through the pipeline, the move to the recycle bin
	 * included: a task that is gone waits for nothing, whether it can come back or not.
	 */
	public static function onTaskDelete(int $taskId): void
	{
		self::guarded(static fn () => (new ExpiredSoonTriggerScheduleService())->deleteByTask($taskId));
	}

	private static function guarded(callable $work): void
	{
		try
		{
			$work();
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}
}
