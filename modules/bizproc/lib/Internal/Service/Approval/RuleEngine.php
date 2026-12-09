<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Internal\Exception\Approval\ConditionFailedException;
use Bitrix\Bizproc\Internal\Service\Approval\Ai\PromptBuilder;
use Bitrix\Bizproc\Internal\Service\Approval\Ai\VerdictService;
use Bitrix\Bizproc\Internal\Service\Approval\Condition\ConditionEvaluator;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Condition;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\ConditionGroup;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Context;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Outcome;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\PendingQuestion;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Resolution;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Rule;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\RuleSet;

/**
 * What the rules of the employee come to for one task: an outcome, a question of the model the run
 * stopped on, or neither ({@see Resolution}).
 *
 * Two levels of logic: a group holds by its own logic over its conditions, a rule by its logic over its
 * groups. Rules are walked in their order inside a set and the sets in the order of the chain - the
 * personal set first - so the first rule that holds is the one that acts.
 *
 * A condition is answered as late as it is needed: the fields of a group are read before its AI
 * conditions, and a group the fields already settled against an outcome never reaches the model. A rule
 * whose AI condition came back without a verdict gives nothing at all - not its outcome and not a
 * refusal, whatever its logic - and the run moves on to the next rule.
 *
 * A condition of the fields that has no answer at all ({@see ConditionFailedException}) halts the whole run
 * with the outcome "leave this one to me": the author of the document must not be able to break the
 * check of a rule that rejects and so bring the run to a rule that approves. The regular expressions of
 * the run work under a lowered backtracking limit, so a value built to break one breaks it quickly.
 *
 * A set handed by a head decides a task of a type of document that head may operate, and nothing else: a
 * rule without a type acts on every task, and the right over the type is then the only thing between the
 * head and the approval tasks their subordinates get from a type the head has nothing to do with
 * ({@see HandedSetAccess}). The set the employee wrote themselves is taken as it is.
 *
 * A run is interruptible, because a portal model answers elsewhere. The verdict of an AI condition is
 * taken from the answers of the state by the print of its question; there is no answer yet - the
 * question is sent, and on the first one the queue accepted the run stops, so a stage costs at most one
 * question. The chain is walked anew on every stage: nothing of a run is remembered but its answers, and
 * a pointer to a rule would not have survived an edit of the set in between (ADR, "Состояние разбора").
 */
class RuleEngine
{
	private const LOGIC_OR = 'OR';

	/** the backtracking limit of PCRE for the duration of a run; the one of the process is restored after it */
	public const PCRE_BACKTRACK_LIMIT = 10000;

	/**
	 * The question this run stopped on. Alive for the duration of one {@see self::resolve()} and cleared
	 * at its start: it is the answer of the conditions to the walk above them, which has no value of its
	 * own to carry it in.
	 */
	private ?PendingQuestion $pending = null;

	/**
	 * The verdicts that came back without the queue during this run, by the print of their question.
	 * Alive for the duration of one {@see self::resolve()} and cleared at its start, like the pending
	 * question above: the stage takes them from the resolution and writes them into the state of the
	 * task, so a run interrupted on a later question does not pay for them twice.
	 *
	 * @var array<string, bool|null>
	 */
	private array $answers = [];

	/**
	 * Whether the performer of this run may take the verdicts of the state, asked once per
	 * {@see self::resolve()} and cleared at its start like the fields above.
	 */
	private ?bool $storedAnswersAllowed = null;

	public function __construct(
		private readonly ConditionEvaluator $evaluator = new ConditionEvaluator(),
		private readonly VerdictService $verdicts = new VerdictService(),
		private readonly PromptBuilder $prompts = new PromptBuilder(),
		private readonly HandedSetAccess $handedSets = new HandedSetAccess(),
	)
	{
	}

	/**
	 * @param RuleSet[] $chain sets of the employee, their own first
	 * @param array<string, mixed> $document the document of the task as the document service gives it
	 */
	public function resolve(array $chain, array $document, Context $context): Resolution
	{
		$this->pending = null;
		$this->answers = [];
		$this->storedAnswersAllowed = null;

		$backtrackLimit = ini_get('pcre.backtrack_limit');
		if ((int)$backtrackLimit <= 0 || (int)$backtrackLimit > self::PCRE_BACKTRACK_LIMIT)
		{
			ini_set('pcre.backtrack_limit', (string)self::PCRE_BACKTRACK_LIMIT);
		}

		try
		{
			return $this->walk($chain, $document, $context);
		}
		finally
		{
			if ($backtrackLimit !== false)
			{
				ini_set('pcre.backtrack_limit', $backtrackLimit);
			}
		}
	}

	/**
	 * @param RuleSet[] $chain
	 * @param array<string, mixed> $document
	 */
	private function walk(array $chain, array $document, Context $context): Resolution
	{
		foreach ($chain as $set)
		{
			if (!$this->handedSets->allowsDocumentType($set, $context->documentType))
			{
				continue;
			}

			foreach ($this->sortedRules($set->rules) as $rule)
			{
				if (!$this->appliesToDocument($rule, $context))
				{
					continue;
				}

				try
				{
					$holds = $this->matchRule($set, $rule, $document, $context);
				}
				catch (ConditionFailedException $failure)
				{
					return Resolution::halted(
						new Outcome(Outcome::MANUAL, (int)$set->id, (int)$rule->id),
						$failure->getMessage(),
						$this->answers,
					);
				}

				if ($this->pending !== null)
				{
					return Resolution::interrupted($this->pending, $this->answers);
				}

				if ($holds === true)
				{
					return Resolution::outcome(
						new Outcome($rule->outcome, (int)$set->id, (int)$rule->id),
						$this->answers,
					);
				}
			}
		}

		return Resolution::none($this->answers);
	}

	/**
	 * @param Rule[] $rules
	 * @return Rule[]
	 */
	private function sortedRules(array $rules): array
	{
		$rules = array_values($rules);
		usort($rules, static fn(Rule $first, Rule $second): int => $first->sort <=> $second->sort);

		return $rules;
	}

	/**
	 * A rule limited to a document type acts on that type alone; a rule without one acts on every task.
	 */
	private function appliesToDocument(Rule $rule, Context $context): bool
	{
		return $rule->documentType === null || $rule->documentType === $context->documentType->getKey();
	}

	/**
	 * A group that settles the rule against an outcome ends the walk, and the groups after it are
	 * never read: nothing they could answer would give the rule an outcome anyway. A group that
	 * settles it in favour of one does not, because a question left unasked in a later group is a
	 * question the outcome would rest on.
	 *
	 * @return bool|null null when a condition of the rule was left without a verdict, and null as well
	 *         when the run stopped on a question of it - {@see self::$pending} tells the two apart
	 */
	private function matchRule(RuleSet $set, Rule $rule, array $document, Context $context): ?bool
	{
		if (!$rule->groups)
		{
			return false;
		}

		$isOrRule = $this->isOr($rule->logic);
		$matched = false;

		foreach ($rule->groups as $group)
		{
			$holds = $this->matchGroup($set, $rule, $group, $document, $context);

			if ($holds === null)
			{
				return null;
			}

			if ($holds === $isOrRule)
			{
				if (!$isOrRule)
				{
					return false;
				}

				$matched = true;
			}
		}

		return $isOrRule ? $matched : true;
	}

	/**
	 * The fields of the group are read before its questions, whatever order the employee wrote them
	 * in, and a group the fields already settled against an outcome never reaches the model: an "AND"
	 * group with a condition that did not match gives nothing either way.
	 *
	 * A group the fields settled in favour of an outcome is a different matter: it still asks every
	 * question it carries, because an "OR" group must not hand its rule an outcome while a question
	 * of that same rule stays unanswered (BRIEF:49, BRIEF:41).
	 *
	 * @return bool|null null when a condition of the group was left without a verdict or the run stopped
	 *         on a question of it
	 */
	private function matchGroup(
		RuleSet $set,
		Rule $rule,
		ConditionGroup $group,
		array $document,
		Context $context,
	): ?bool
	{
		if (!$group->conditions)
		{
			return false;
		}

		$isOrGroup = $this->isOr($group->logic);
		$aiConditions = [];
		$matched = false;

		foreach ($group->conditions as $condition)
		{
			if ($condition->isAi())
			{
				$aiConditions[] = $condition;

				continue;
			}

			if ($this->evaluator->match($condition, $document, $context->documentType) === $isOrGroup)
			{
				if (!$isOrGroup)
				{
					return false;
				}

				$matched = true;
			}
		}

		foreach ($aiConditions as $condition)
		{
			$verdict = $this->askAi($set, $rule, $condition, $document, $context);

			// a rule left without a verdict gives no outcome whatever else it holds, so the questions
			// it has not asked yet are not asked at all: each of them would cost a stage and a call
			if ($verdict === null)
			{
				return null;
			}

			if ($verdict === $isOrGroup)
			{
				if (!$isOrGroup)
				{
					return false;
				}

				$matched = true;
			}
		}

		return $isOrGroup ? $matched : true;
	}

	/**
	 * The verdict of the model for one condition: the answer the state already has, an answer that
	 * arrived within this stage, or nothing.
	 *
	 * An answer of the state costs no call and no stage. A question that has none is sent, and the call
	 * is counted before it goes out: a refusal is not free either, and the budget of the task is what
	 * keeps a set full of questions from spending the portal on one approval. A question the queue
	 * accepted stops the run - the answer to it will arrive by a callback, and there is nothing to
	 * decide by until it does.
	 *
	 * @return bool|null null when the condition was left without a verdict or the run stopped on it
	 */
	private function askAi(
		RuleSet $set,
		Rule $rule,
		Condition $condition,
		array $document,
		Context $context,
	): ?bool
	{
		$question = $condition->getQuestion();

		if (!$context->state->hasAnswers() && !$context->budget->canAsk())
		{
			// the slice is the print an answer would be found by and the text a question would be sent
			// with, and a run with no answer at all and nothing left to ask needs neither of the two
			return null;
		}

		$slice = $this->prompts->buildSlice($condition, $document, $context->documentType);
		$fingerprint = $this->prompts->fingerprint($question, $slice);

		if ($context->state->hasAnswer($fingerprint))
		{
			return $this->mayUseStoredAnswers($context) ? $context->state->answer($fingerprint) : null;
		}

		if (!$context->budget->canAsk())
		{
			return null;
		}

		$context->budget->register();
		$asked = $this->verdicts->ask($question, $slice, $context->userId);

		if ($asked->isQueued())
		{
			$this->pending = new PendingQuestion(
				$fingerprint,
				$question,
				$slice,
				(int)$set->id,
				(int)$rule->id,
				$context->userId,
				(string)$asked->hash,
			);

			return null;
		}

		$this->answers[$fingerprint] = $asked->verdict;

		return $asked->verdict;
	}

	/**
	 * A verdict of the state belongs to the task and not to the performer who asked for it: the others
	 * with the same question take it instead of spending the budget of the task again. Only the one who
	 * asked went through the checks of the asking, so the rest are checked here, without a call to the
	 * model - an employee who has not accepted the agreement gets no verdict, as if the model answered
	 * `unknown` (ADR, "ИИ-условие").
	 */
	private function mayUseStoredAnswers(Context $context): bool
	{
		return $this->storedAnswersAllowed ??= $this->verdicts->canAnswerFor($context->userId);
	}

	private function isOr(string $logic): bool
	{
		return mb_strtoupper($logic) === self::LOGIC_OR;
	}
}
