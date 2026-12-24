<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * ALG-01: the outcome of the task from the answers given so far.
 *
 * Kept apart from the activity on purpose - the rule is the only non-trivial piece of the runtime and
 * it needs neither a task, nor a workflow, nor a portal: the answers, the number of executors that can
 * still answer and the buttons are the whole input.
 */
final class CompletionEvaluator
{
	public function __construct(
		private readonly CompletionRule $rule,
		private readonly ButtonCollection $buttons,
	) {}

	/**
	 * Does an answer have to be weighed against the executors of the task at all? `any` is decided by the
	 * answer alone, and asking the task for a count it will not look at costs a query per answer.
	 */
	public function needsActiveCount(): bool
	{
		return $this->rule !== CompletionRule::Any;
	}

	/**
	 * @param array<int, string> $answers Id of the button pressed, by executor id; the answer just given
	 *                                    included.
	 * @param string $answeredButtonId Id of the button of the answer just given.
	 * @param int $activeCount Executors that can still answer plus those that already answered; asked for
	 *                         only when {@see self::needsActiveCount()} says the rule looks at it.
	 */
	public function onAnswer(array $answers, string $answeredButtonId, int $activeCount): CompletionOutcome
	{
		if ($this->rule === CompletionRule::Any)
		{
			return CompletionOutcome::finish($answeredButtonId);
		}

		return $this->evaluate($answers, $activeCount);
	}

	/**
	 * The outcome after the executors of the task changed and no new answer was given: a reassignment by
	 * the deadline drops the executors that were still waiting, so the answers already accepted can decide
	 * the task on their own - nobody is left to give the one the rule was waiting for.
	 *
	 * @param array<int, string> $answers Id of the button pressed, by executor id.
	 * @param int $activeCount Executors the task has now: the ones that can still answer plus those that did.
	 */
	public function onCompositionChange(array $answers, int $activeCount): CompletionOutcome
	{
		// nothing to decide the task by yet: the new executors are exactly what it waits for
		if ($answers === [])
		{
			return CompletionOutcome::waitMore();
		}

		return $this->evaluate($answers, $activeCount);
	}

	/**
	 * @param array<int, string> $answers Non-empty: without an answer there is no outcome to speak of.
	 */
	private function evaluate(array $answers, int $activeCount): CompletionOutcome
	{
		$tally = self::countByButton($answers);

		if ($this->rule === CompletionRule::Vote)
		{
			$leader = $this->argmaxWithTieBreak($tally);
			$remaining = max(0, $activeCount - count($answers));

			// nobody left can change the leader, so waiting for the rest would only delay the same verdict
			if ($tally[$leader] - self::maxOther($tally, $leader) > $remaining)
			{
				return CompletionOutcome::finish($leader);
			}
		}

		// the final decision of `all` and of `vote`; >= and not == so that an executor list that shrank
		// under the node still ends the task instead of waiting for an answer that can never come
		if (count($answers) >= $activeCount)
		{
			return CompletionOutcome::finish($this->argmaxWithTieBreak($tally));
		}

		return CompletionOutcome::waitMore();
	}

	/**
	 * @param array<int, string> $answers
	 * @return array<string, int> Number of answers, by button id.
	 */
	private static function countByButton(array $answers): array
	{
		$tally = [];
		foreach ($answers as $buttonId)
		{
			$buttonId = (string)$buttonId;
			$tally[$buttonId] = ($tally[$buttonId] ?? 0) + 1;
		}

		return $tally;
	}

	/**
	 * The most answered button; a draw is decided by the order of the buttons - Sort, then the position in
	 * the list: the author put them in that order and it is what the executor sees, so it is the priority as
	 * well (Q-004 PRD).
	 *
	 * @param array<string, int> $tally
	 */
	private function argmaxWithTieBreak(array $tally): string
	{
		$best = max($tally);
		$candidates = array_map(
			'strval',
			array_keys(array_filter($tally, static fn(int $count) => $count === $best)),
		);

		$rank = $this->displayRank();
		usort(
			$candidates,
			static fn(string $left, string $right) =>
				[$rank[$left] ?? PHP_INT_MAX, $left] <=> [$rank[$right] ?? PHP_INT_MAX, $right],
		);

		return $candidates[0];
	}

	/**
	 * The place of each button in the display order. An id with no button of its own is last in a draw: the
	 * answer is kept - it was accepted against a button that existed then - but a configuration edited since
	 * must not let it outrank a live button.
	 *
	 * @return array<string, int>
	 */
	private function displayRank(): array
	{
		$rank = [];
		foreach ($this->buttons->inDisplayOrder() as $position => $button)
		{
			$rank[$button->id] ??= $position;
		}

		return $rank;
	}

	/**
	 * @param array<string, int> $tally
	 */
	private static function maxOther(array $tally, string $buttonId): int
	{
		unset($tally[$buttonId]);

		return $tally ? max($tally) : 0;
	}
}
