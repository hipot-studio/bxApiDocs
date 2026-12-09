<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Bizproc\EventHandler;

use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Infrastructure\Agent\TaskExpiredSoonTriggerScheduleRebuildStepper;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\Service\ExpiredSoonTriggerScheduleService;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\TaskExpiredSoonTrigger;
use Throwable;

/**
 * Answers the change of the trigger registry of a template: every node of our own type the synchronization of
 * bizproc has written or taken away goes into the rebuild queue of the schedule.
 *
 * The handler does the least a handler can do. The event is sent inside the write of the template, inside the
 * transaction of whoever saves it, so neither the registry nor the schedule nor the queue is touched here: the
 * request filters the records in memory and takes away the settings the tasks are scheduled by. Which rules
 * stand under the name, and which tasks wait for it, is answered by the stepper afterwards.
 *
 * Nothing escapes the handler either: an exception out of here turns into a template that cannot be saved or
 * deleted, and a schedule is not worth a template.
 */
final class ExpiredSoonTriggerTemplateListener
{
	public static function onTriggersChanged(Event $event): void
	{
		try
		{
			$triggerNames = self::resolveTriggerNames($event);
			if ($triggerNames === [])
			{
				return;
			}

			// Taken away here and taken away again in the job below. Here, because the settings are read by
			// every task that moves its deadline, and a task moving it between the two would be scheduled by
			// the settings this very request has replaced.
			ExpiredSoonTriggerScheduleService::invalidateRegistryCache();

			self::deferQueueing((int)$event->getParameter('templateId'), $triggerNames);
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}

	/**
	 * The pairs are put into the queue after the response has left the hit: the queue is held under a lock of
	 * the portal, and the save of a template is not a thing that waits for a portion of an agent to let go of
	 * it. A background job runs past session_write_close(), so that wait is paid by nobody.
	 *
	 * The job belongs to the hit and not to the transaction of the template: a save that is rolled back leaves
	 * it behind all the same. That is not a loss - the pair is rebuilt out of the registry the rollback brought
	 * back, so the schedule ends up exactly where it was, at the cost of a few portions of the agent.
	 *
	 * @param list<string> $triggerNames
	 */
	private static function deferQueueing(int $templateId, array $triggerNames): void
	{
		Application::getInstance()->addBackgroundJob(
			static function () use ($templateId, $triggerNames): void {
				try
				{
					// taken away a second time, now that the save is committed: the take of the request happens
					// inside its transaction, and a hit reading the registry in between sees the rows of before
					// and leaves them in the cache for the whole hour they live there
					ExpiredSoonTriggerScheduleService::invalidateRegistryCache();

					TaskExpiredSoonTriggerScheduleRebuildStepper::enqueue($templateId, $triggerNames);
				}
				catch (Throwable $exception)
				{
					LogFacade::logThrowable($exception);
				}
			},
		);
	}

	/**
	 * Both sets of the event mean the same thing for the schedule - a node whose rows have to be built again
	 * from what the registry holds now. Every record of either set names the type of its node, so the nodes of
	 * other consumers are dropped right here, in memory: the save of a person pays no query for them.
	 *
	 * @return list<string>
	 */
	private static function resolveTriggerNames(Event $event): array
	{
		$nodes = array_merge(
			(array)$event->getParameter('changed'),
			(array)$event->getParameter('removed'),
		);

		$names = [];
		foreach ($nodes as $node)
		{
			if (!is_array($node) || ($node['type'] ?? null) !== TaskExpiredSoonTrigger::TRIGGER_TYPE)
			{
				continue;
			}

			$name = $node['name'] ?? null;
			if (is_string($name) && $name !== '')
			{
				$names[] = $name;
			}
		}

		return array_values(array_unique($names));
	}
}
