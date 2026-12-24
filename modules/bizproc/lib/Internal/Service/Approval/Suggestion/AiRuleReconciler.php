<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion;

use Bitrix\Bizproc\Controller\ApprovalRules;
use Bitrix\Bizproc\Internal\Service\Approval\Ai\RuleDraftService;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Condition;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Candidate;

/**
 * The rules of the model brought back to the candidates of the statistics.
 *
 * The model was asked about the candidates under labels ({@see RuleDraftService::draftFromCandidates()}),
 * so all it may contribute is how the candidates are grouped. A rule of it is kept only when every
 * condition is the label of a known candidate written with the field and the operator of that candidate,
 * and the outcome of the rule is the outcome of every such candidate; anything else - a condition of
 * another kind, an unknown label, a field, an operator or an outcome of another candidate, too many groups
 * or conditions - drops the rule as a whole. The labels are then replaced by the values of the candidates.
 *
 * Each candidate holds on its own, but a combination of them need not: a rule is also checked against the
 * history as a whole, by the decisions its candidates match, and is dropped when it matches none of its own
 * outcome or the other outcome takes more than {@see CandidateBuilder::MAX_OPPOSITE_SHARE} of what it
 * matches. A decision any condition of the rule has no answer for is left out of the check, as the engine
 * leaves such a task to the employee.
 *
 * A threshold on a field that identifies a record ({@see CandidateBuilder::isIdentifierField()}) drops the rule,
 * and so does any threshold of a package of an older selection, which may hold thresholds the current
 * selection no longer makes ({@see CandidatePackage::VERSION}).
 */
class AiRuleReconciler
{
	public const MAX_RULES = 50;

	private const THRESHOLD_OPERATORS = [
		Condition::OPERATOR_LESS,
		Condition::OPERATOR_LESS_OR_EQUAL,
		Condition::OPERATOR_GREATER,
		Condition::OPERATOR_GREATER_OR_EQUAL,
	];

	/**
	 * @param array $rawRules the rules as the model wrote them ({@see RuleDraftService::readRawRules()})
	 * @param Candidate[] $candidates the candidates in the order of their labels
	 * @param string $signedType the signed document type the rules are limited to
	 * @param bool $legacyPackage whether the candidates come from a package of an older selection
	 * @return list<array{rule: array, basis: int}> rules in the format of save, from the largest basis down;
	 *         basis is the number of distinct decisions in the bases of the candidates of the rule
	 */
	public function reconcile(
		array $rawRules,
		array $candidates,
		string $signedType,
		bool $legacyPackage = false,
	): array
	{
		$candidates = array_values(array_filter(
			$candidates,
			static fn(mixed $candidate): bool => $candidate instanceof Candidate,
		));

		if (!$candidates)
		{
			return [];
		}

		$reconciled = [];
		foreach ($rawRules as $rawRule)
		{
			$read = is_array($rawRule) ? $this->readRule($rawRule, $candidates, $signedType, $legacyPackage) : null;
			if ($read !== null)
			{
				$reconciled[] = $read;
			}
		}

		usort(
			$reconciled,
			static fn(array $left, array $right): int => $right['basis'] <=> $left['basis'],
		);

		$reconciled = array_slice($reconciled, 0, self::MAX_RULES);
		foreach ($reconciled as $index => $suggestion)
		{
			$reconciled[$index]['rule']['sort'] = ($index + 1) * 10;
		}

		return $reconciled;
	}

	/**
	 * @param Candidate[] $candidates a list
	 * @return array{rule: array, basis: int}|null
	 */
	private function readRule(array $rule, array $candidates, string $signedType, bool $legacyPackage): ?array
	{
		$logic = $this->readLogic($rule['logic'] ?? null);
		$outcome = strtoupper(trim($this->asString($rule['outcome'] ?? null)));
		if (
			$logic === null
			|| !in_array($outcome, [Candidate::OUTCOME_APPROVE, Candidate::OUTCOME_REJECT], true)
		)
		{
			return null;
		}

		$rawGroups = is_array($rule['groups'] ?? null) ? $rule['groups'] : [];
		if (!$rawGroups && is_array($rule['conditions'] ?? null))
		{
			// a model that put the conditions straight into the rule meant one group of them
			$rawGroups = [['logic' => $logic, 'conditions' => $rule['conditions']]];
		}

		if (!$rawGroups || count($rawGroups) > ApprovalRules::MAX_GROUPS)
		{
			return null;
		}

		$groups = [];
		$groupCandidates = [];
		$basis = [];
		foreach (array_values($rawGroups) as $index => $rawGroup)
		{
			$group = is_array($rawGroup)
				? $this->readGroup($rawGroup, $index + 1, $outcome, $candidates, $legacyPackage)
				: null
			;
			if ($group === null)
			{
				return null;
			}

			$groups[] = $group['group'];
			$groupCandidates[] = ['logic' => $group['group']['logic'], 'candidates' => $group['candidates']];
			array_push($basis, ...$group['basis']);
		}

		if (!$this->agreesWithHistory($logic, $groupCandidates))
		{
			return null;
		}

		return [
			'rule' => [
				'sort' => 0,
				'logic' => $logic,
				'outcome' => $outcome,
				'documentType' => $signedType,
				'groups' => $groups,
			],
			'basis' => count(array_unique($basis)),
		];
	}

	/**
	 * @param Candidate[] $candidates a list
	 * @return array{group: array, candidates: Candidate[], basis: int[]}|null
	 */
	private function readGroup(
		array $group,
		int $sort,
		string $outcome,
		array $candidates,
		bool $legacyPackage,
	): ?array
	{
		$logic = $this->readLogic($group['logic'] ?? null);
		$rawConditions = is_array($group['conditions'] ?? null) ? $group['conditions'] : [];

		if ($logic === null || !$rawConditions || count($rawConditions) > ApprovalRules::MAX_CONDITIONS)
		{
			return null;
		}

		$conditions = [];
		$groupCandidates = [];
		$basis = [];
		foreach ($rawConditions as $rawCondition)
		{
			$candidate = is_array($rawCondition)
				? $this->candidateOf($rawCondition, $outcome, $candidates, $legacyPackage)
				: null
			;
			if ($candidate === null)
			{
				return null;
			}

			$conditions[] = [
				'kind' => Condition::KIND_FIELD,
				'field' => $candidate->field,
				'operator' => $candidate->operator,
				'value' => $candidate->value,
			];
			$groupCandidates[] = $candidate;
			array_push($basis, ...$candidate->basis);
		}

		return [
			'group' => ['sort' => $sort, 'logic' => $logic, 'conditions' => $conditions],
			'candidates' => $groupCandidates,
			'basis' => $basis,
		];
	}

	/**
	 * Whether the rule as a whole holds on the history its candidates were built from, by the logic the engine
	 * applies {@see \Bitrix\Bizproc\Internal\Service\Approval\RuleEngine}. A condition holds on a decision
	 * its candidate matched, whatever the outcome of that decision; a decision outside every candidate matches
	 * no condition and so no rule.
	 *
	 * @param list<array{logic: string, candidates: Candidate[]}> $groups
	 */
	private function agreesWithHistory(string $logic, array $groups): bool
	{
		/** @var array<int, bool> $decisions whether the decision went the way of the rule, by task id */
		$decisions = [];
		$failed = [];
		$matchSets = [];
		foreach ($groups as $index => $group)
		{
			foreach ($group['candidates'] as $candidate)
			{
				foreach ($candidate->opposite as $taskId)
				{
					$decisions[$taskId] = false;
				}

				foreach ($candidate->basis as $taskId)
				{
					$decisions[$taskId] = true;
				}

				$failed += array_fill_keys($candidate->failed, true);
				$matchSets[$index][] = array_fill_keys(array_merge($candidate->basis, $candidate->opposite), true);
			}
		}

		$isOrRule = $this->isOr($logic);
		$agreeing = 0;
		$opposite = 0;
		foreach ($decisions as $taskId => $agrees)
		{
			if (isset($failed[$taskId]))
			{
				continue;
			}

			$holds = !$isOrRule;
			foreach ($groups as $index => $group)
			{
				$isOrGroup = $this->isOr($group['logic']);
				$groupHolds = !$isOrGroup;
				foreach ($matchSets[$index] as $matchSet)
				{
					if (isset($matchSet[$taskId]) === $isOrGroup)
					{
						$groupHolds = $isOrGroup;

						break;
					}
				}

				if ($groupHolds === $isOrRule)
				{
					$holds = $isOrRule;

					break;
				}
			}

			if (!$holds)
			{
				continue;
			}

			if ($agrees)
			{
				$agreeing++;
			}
			else
			{
				$opposite++;
			}
		}

		return $agreeing > 0 && $opposite / ($agreeing + $opposite) <= CandidateBuilder::MAX_OPPOSITE_SHARE;
	}

	private function isOr(string $logic): bool
	{
		return $logic === 'OR';
	}

	/**
	 * The candidate a condition of the model is the label of, when it is written exactly as that candidate and
	 * is not a threshold the selection does not make: on an identifier, or of a package of an older selection.
	 *
	 * @param Candidate[] $candidates a list
	 */
	private function candidateOf(
		array $condition,
		string $outcome,
		array $candidates,
		bool $legacyPackage,
	): ?Candidate
	{
		$kind = strtoupper(trim($this->asString($condition['kind'] ?? null)));
		if ($kind === '' && !isset($condition['question']))
		{
			$kind = Condition::KIND_FIELD;
		}

		if ($kind !== Condition::KIND_FIELD)
		{
			return null;
		}

		$label = trim($this->asString($condition['value'] ?? null));
		if (!preg_match('/^' . RuleDraftService::LABEL_PREFIX . '([1-9]\d{0,5})$/', $label, $matches))
		{
			return null;
		}

		$candidate = $candidates[(int)$matches[1] - 1] ?? null;
		if (
			$candidate === null
			|| $candidate->outcome !== $outcome
			|| !$this->isFieldOf($this->asString($condition['field'] ?? null), $candidate)
			|| strtolower(trim($this->asString($condition['operator'] ?? null))) !== $candidate->operator
		)
		{
			return null;
		}

		if (
			in_array($candidate->operator, self::THRESHOLD_OPERATORS, true)
			&& ($legacyPackage || CandidateBuilder::isIdentifierField($candidate->field))
		)
		{
			return null;
		}

		return $candidate;
	}

	/**
	 * Whether the model wrote the field of the candidate: its id alone, or the id with the name of the field in
	 * brackets after it, which a model copying the list of candidates ({@see RuleDraftService::draftFromCandidates()})
	 * may write although the prompt asks for the id only.
	 */
	private function isFieldOf(string $field, Candidate $candidate): bool
	{
		$field = trim($field);

		return
			$field === $candidate->field
			|| preg_match('/^' . preg_quote($candidate->field, '/') . '\s*\(.*\)$/su', $field) === 1
		;
	}

	private function readLogic(mixed $logic): ?string
	{
		$read = strtoupper(trim($this->asString($logic)));

		return in_array($read, ApprovalRules::LOGIC, true) ? $read : null;
	}

	private function asString(mixed $value): string
	{
		return is_scalar($value) ? (string)$value : '';
	}
}
