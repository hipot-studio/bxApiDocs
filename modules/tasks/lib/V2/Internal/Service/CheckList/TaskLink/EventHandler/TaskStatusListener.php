<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\EventHandler;

use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Util\Type\DateTime;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\ItemLinkChangeBuffer;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkFeature;
use Throwable;

/**
 * The item of a link is named as changed whenever the status or the deadline of its derived task moves.
 *
 * The module has no dedicated status event, so the subscription is the common update one: every write channel of a
 * task goes through it — ajax, REST, legacy screens, robots, kanban. It is registered under the tasks module on
 * purpose: the update event is dispatched twice and the two passes are split by the module of the subscriber, so
 * this registration gives exactly one handling, and it happens inside the transaction of the update.
 *
 * The deadline matters as much as the status: the chip of the item shows an overdue derived task by it.
 *
 * Nothing escapes the handler: an exception out of here is turned into a failed task update by RunUpdateEvent.
 */
class TaskStatusListener
{
	public static function onTaskUpdate(int $taskId, array $changedFields, ?array $previousFields = null): void
	{
		try
		{
			(new self())->handle($taskId, $changedFields, $previousFields);
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}

	private function handle(int $taskId, array $changedFields, ?array $previousFields): void
	{
		$previousFields = $this->resolvePreviousFields($changedFields, $previousFields);
		if ($taskId <= 0 || $previousFields === null)
		{
			return;
		}

		// the fields of a full save carry the status and the deadline whether they changed or not, so the values
		// are compared: an edit that touches neither may not cost a read of the link table
		if (
			!$this->isStatusChanged($changedFields, $previousFields)
			&& !$this->isDeadlineChanged($changedFields, $previousFields)
		)
		{
			return;
		}

		if (!TaskLinkFeature::wasEverUsed())
		{
			return;
		}

		$link = Container::getInstance()->getCheckListTaskLinkRepository()->getByTaskId($taskId);
		if ($link === null)
		{
			return;
		}

		// what became of the derived task the card reads back itself; the announcement leaves after the
		// transaction of the update this handler runs inside
		Container::getInstance()
			->get(ItemLinkChangeBuffer::class)
			->markChanged((int)$link->sourceTaskId, (int)$link->itemId)
		;
	}

	/**
	 * The dispatcher hands the state before the update inside the changed fields; the argument of the event carries
	 * the same data for the handlers that read it that way.
	 */
	private function resolvePreviousFields(array $changedFields, ?array $previousFields): ?array
	{
		$previous = $changedFields['META:PREV_FIELDS'] ?? $previousFields;

		return is_array($previous) && $previous !== [] ? $previous : null;
	}

	/**
	 * The transition is read off the raw status: the computed one is replaced with meta values for expired and
	 * unseen tasks and depends on the reader.
	 */
	private function isStatusChanged(array $changedFields, array $previousFields): bool
	{
		if (!array_key_exists('STATUS', $changedFields))
		{
			return false;
		}

		return (int)$changedFields['STATUS'] !== (int)($previousFields['REAL_STATUS'] ?? 0);
	}

	private function isDeadlineChanged(array $changedFields, array $previousFields): bool
	{
		if (!array_key_exists('DEADLINE', $changedFields))
		{
			return false;
		}

		return $this->timestamp($changedFields['DEADLINE']) !== $this->timestamp($previousFields['DEADLINE'] ?? null);
	}

	/**
	 * The two sides of the comparison come in different shapes: the fields of the save carry a date object, the
	 * state before it a string of the user format.
	 */
	private function timestamp(mixed $value): ?int
	{
		return DateTime::createFromObjectOrString($value)?->getTimestamp();
	}
}
