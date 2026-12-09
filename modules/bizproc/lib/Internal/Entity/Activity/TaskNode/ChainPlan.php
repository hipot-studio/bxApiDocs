<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * The chain of the sequential mode as the task node walks it: an ordered list of steps, one step being
 * the executors that answer together. The source of the steps is C1 - a list of strings, one string per
 * step, participant codes inside it separated by commas - and parseSource() is where that wire shape
 * ends: everything past it is a list of user ids.
 *
 * An employee answers once, on the earliest step that asked for them; a step that keeps nobody after that
 * is dropped and the rest move up, so the count of the plan is the count of the tasks the node creates.
 */
final readonly class ChainPlan
{
	/**
	 * The depth of the chain, the ceiling the ADR names. Every step is a task of its own with its own
	 * timers and its own lines in the journal, and the source of the steps is a value of the document in
	 * the general case - so an unbounded chain is an unbounded number of them made by one process.
	 */
	public const MAX_STEPS = 20;

	/**
	 * The width of a step. A step is the executors of one task, and outside the sequential mode the node
	 * bounds their number not at all: `Users` has no limit of its own. A team of the structure whose
	 * business process setting names its employees is authorized whole, so a low bound refused chains of
	 * an ordinary company - the bound is here to keep one step from becoming a mailing, nothing more.
	 *
	 * The bound counts the codes a step names and not the times it names them: a code repeated inside one
	 * step is the same people asked twice, and parseSource() leaves one of it.
	 */
	public const MAX_STEP_CODES = 100;

	/**
	 * The executors of one step. The bound above counts what the step asks for, this one what the portal
	 * answers: a single group code names everybody in the company, so the width of a step in codes says
	 * nothing about the size of the step in people. A step wider than this is cut down to it and the
	 * journal says so - a bound that refused the step instead would turn the size of the company into a
	 * failed approval.
	 */
	public const MAX_STEP_USERS = 500;

	/**
	 * The shapes a participant code of a step may have: an employee, and the group codes
	 * {@see \CBPHelper::extractUsersFromExtendedGroup()} expands - a user group, an intranet department,
	 * a workgroup, a node of the structure. The `group_` prefix is matched as it is written, the code
	 * behind it regardless of the case, exactly as that method reads them. A workgroup code carries the
	 * role after the group, and that method reads the underscore before the role and the role itself as
	 * optional, so `SG9`, `SG9_`, `SG9A` and `SG9_A` are all codes it expands.
	 *
	 * Everything else is dropped, a bizproc expression above all: the value of the source property has
	 * been substituted once already, and a token evaluated a second time would read the fields of the
	 * document that the author of the template never named here.
	 */
	private const PARTICIPANT_CODE_PATTERN =
		'/^(?:user_\d+|group_(?i:G\d+|IU\d+|SU\d+|UA|U\d+|DR?\d+|SG\d+_?[AEK]?|HRR?\d+))$/'
	;

	/**
	 * @param list<list<int>> $steps
	 */
	private function __construct(private array $steps) {}

	/**
	 * A step keeps every code it names once. The value of the source is a value of the document in the
	 * general case, so a step is free to name one code a hundred times - and every one of those names
	 * would be expanded against the portal for the very same people. The first spelling is the one kept.
	 *
	 * @param array $rawSteps the value of the source property, one element per step
	 * @return list<list<string>> participant codes of every step that names anybody
	 */
	public static function parseSource(array $rawSteps): array
	{
		$steps = [];
		foreach ($rawSteps as $rawStep)
		{
			if (!is_string($rawStep))
			{
				continue;
			}

			$codes = [];
			foreach (explode(',', $rawStep) as $code)
			{
				$code = trim($code);
				if ($code !== '')
				{
					$codes[self::participantKey($code)] ??= $code;
				}
			}

			if ($codes !== [])
			{
				$steps[] = array_values($codes);
			}
		}

		return $steps;
	}

	/**
	 * Two spellings of one code are one code. A group code is read case-insensitively past the `group_`
	 * prefix ({@see \CBPHelper::extractUsersFromExtendedGroup()}), so `group_ua` and `group_UA` are the
	 * same department of the same portal; everything else is compared as it is written.
	 */
	public static function participantKey(string $code): string
	{
		$prefix = 'group_';

		return str_starts_with($code, $prefix)
			? $prefix . mb_strtoupper(mb_substr($code, mb_strlen($prefix)))
			: $code
		;
	}

	/**
	 * The participants of a step, the tokens of any other shape left out. What is left is what the node
	 * hands over to {@see \CBPHelper::extractUsers()}, so a token nobody recognises never turns into a
	 * query of its own either.
	 *
	 * @param list<string> $codes
	 * @return list<string>
	 */
	public static function filterParticipants(array $codes): array
	{
		$participants = [];
		foreach ($codes as $code)
		{
			if (is_string($code) && preg_match(self::PARTICIPANT_CODE_PATTERN, $code) === 1)
			{
				$participants[] = $code;
			}
		}

		return $participants;
	}

	/**
	 * @param list<list<int>> $steps executors of every step, already resolved to user ids
	 */
	public static function fromResolved(array $steps): self
	{
		$plan = [];
		$taken = [];

		foreach ($steps as $step)
		{
			$stepUsers = [];
			foreach ($step as $userId)
			{
				$userId = (int)$userId;
				if ($userId > 0 && !isset($taken[$userId]))
				{
					$taken[$userId] = true;
					$stepUsers[] = $userId;
				}
			}

			if ($stepUsers !== [])
			{
				$plan[] = $stepUsers;
			}
		}

		return new self($plan);
	}

	/**
	 * @return list<list<int>>
	 */
	public function steps(): array
	{
		return $this->steps;
	}
}
