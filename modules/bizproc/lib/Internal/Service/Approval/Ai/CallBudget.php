<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Ai;

use Bitrix\Bizproc\Internal\Repository\Approval\TaskStateRepository;

/**
 * How many questions one approval task may still cost: three per task, shared by every performer of it
 * and kept over the stages of its run (ADR Q4).
 *
 * The counter belongs to the state of the task and not to the memory of one handling of one message. A
 * run interrupted on a question comes back in another message, and a task given to five people is still
 * one task - a budget of its own for each of them would make it cost fifteen questions.
 *
 * A call is counted when the question is sent and not when the answer arrives: a service that stays
 * silent must not be able to empty the portal. The count is never written back from what was read -
 * the increment belongs to the database, so parallel stages of one task cannot spend one call twice.
 */
final class CallBudget
{
	/** questions one task may cost, whatever it is asked about and by however many of its rules */
	public const LIMIT = 3;

	private bool $readStored = false;

	/**
	 * @param int $taskId the task the budget belongs to; zero for a run that has no task of its own,
	 *        and then the budget lives as long as the run does
	 * @param int $spent what the previous stages of the task are known to have spent
	 */
	public function __construct(
		private readonly int $taskId,
		private int $spent = 0,
		private readonly TaskStateRepository $states = new TaskStateRepository(),
	)
	{
	}

	public function canAsk(): bool
	{
		return $this->spent() < self::LIMIT;
	}

	/**
	 * Counts the question that is about to be sent. The database increments the counter of the task, and
	 * a task whose state is not open yet - the very first question of it - is counted in place until the
	 * row appears, so a stage cannot ask its way past the limit while nothing is stored.
	 */
	public function register(): void
	{
		$stored = $this->taskId > 0 ? $this->states->registerAiCall($this->taskId) : 0;

		$this->spent = max($this->spent() + 1, $stored);
	}

	/**
	 * What the task is known to have spent, the stored counter included. The stage of a run reads it to
	 * open the state of the task with: until the row exists the count lives here alone, and a row opened
	 * with a zero would hand the next stage a budget the task has already spent.
	 *
	 * The stored counter is read once per budget: a budget built out of a state that was read before
	 * another performer of the same task spent its calls would otherwise let one question through over
	 * the limit. What the read brings is only ever taken into memory, never written back.
	 */
	public function spent(): int
	{
		if (!$this->readStored && $this->taskId > 0)
		{
			$this->readStored = true;
			$this->spent = max($this->spent, $this->states->getByTask($this->taskId)?->aiCalls ?? 0);
		}

		return $this->spent;
	}
}
