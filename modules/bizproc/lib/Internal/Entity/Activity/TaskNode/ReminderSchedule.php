<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Points in time the reminders of a task are sent at (AC-037).
 *
 * The plan is always counted from the deadline the task has right now, so a reassignment with a new
 * deadline rebuilds it by the very same rule ({@see \CBPTaskNode}). Pure arithmetic on purpose: the
 * runtime only turns the resulting timestamps into scheduler subscriptions.
 */
final class ReminderSchedule
{
	/**
	 * An offset reaching beyond the moment the plan is built is dropped: reminding about a deadline that
	 * is already there, or has already passed, is noise and not a reminder.
	 *
	 * @return list<int> ascending, without duplicates
	 */
	public static function timestamps(?ReminderPlan $plan, int $deadlineAt, int $now): array
	{
		$timestamps = [];
		foreach ($plan?->offsets ?? [] as $offset)
		{
			$timestamp = $deadlineAt - $offset->toSeconds();
			if ($timestamp > $now && $timestamp < $deadlineAt)
			{
				$timestamps[$timestamp] = $timestamp;
			}
		}

		ksort($timestamps);

		return array_values($timestamps);
	}
}
