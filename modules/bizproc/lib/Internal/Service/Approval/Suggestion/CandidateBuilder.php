<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion;

use Bitrix\Bizproc\Controller\ApprovalRules;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Exception\Approval\ConditionFailedException;
use Bitrix\Bizproc\Internal\Service\Approval\Condition\ConditionEvaluator;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Condition;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Candidate;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Evidence;

/**
 * Rules of one condition the own decisions of the employee suggest.
 *
 * A field proposes conditions from the values the decided documents carry: a categorical field one
 * equality per value and "empty" for an empty one, a single number a threshold from below and one from
 * above. Every proposal is then answered by the engine of the rules over every document, so a candidate
 * means exactly what the saved rule will, and is kept only when enough decisions match it and almost all
 * of them went the same way.
 *
 * The engine is not asked about a value fewer decisions of either outcome carry than a basis needs: the
 * decisions an equality matches are among those carrying the value, so such a value never makes a
 * candidate. What is left is asked about within {@see self::MAX_CONDITIONS}, the most promising first.
 *
 * A number gives no thresholds when they would say nothing of the decision: on a field that identifies
 * a record {@see self::isIdentifierField()}, and on a field that grows or falls together with the time
 * the decisions were taken {@see self::followsTime()}, where a threshold only parts the old decisions
 * from the new ones.
 */
class CandidateBuilder
{
	public const MIN_BASIS = 5;
	public const MAX_OPPOSITE_SHARE = 0.05;
	public const MAX_CANDIDATES = 50;
	/** the most proposals the engine is asked about, each over every decision */
	public const MAX_CONDITIONS = 1000;
	/** the fewest distinct moments of decision a field is tested to follow time on */
	public const MIN_TREND_MOMENTS = 10;
	/** the fewest pairs of decisions differing both in time and in value a field is tested on */
	public const MIN_TREND_PAIRS = 45;
	/** the largest share of those pairs going against the trend a field still follows time with */
	public const MAX_TREND_EXCEPTION_SHARE = 0.05;

	private const CATEGORICAL_TYPES = [
		FieldType::SELECT,
		FieldType::INTERNALSELECT,
		FieldType::BOOL,
		FieldType::USER,
		FieldType::STRING,
	];

	private const NUMERIC_TYPES = [FieldType::INT, FieldType::DOUBLE];

	private readonly ConditionEvaluator $evaluator;

	public function __construct(?ConditionEvaluator $evaluator = null)
	{
		$this->evaluator = $evaluator ?? new ConditionEvaluator();
	}

	/**
	 * Whether the field identifies a record by its code: "ID", or a code ending in "_ID" or ".ID".
	 */
	public static function isIdentifierField(string $field): bool
	{
		return preg_match('/(?:^|[._])ID$/i', $field) === 1;
	}

	/**
	 * The fields of the list a candidate may be written on: the document needs to carry only these.
	 *
	 * @param array $fields the fields of the document type as the editor is given them: id, type, multiple
	 * @return string[]
	 */
	public function fieldIdsOf(array $fields): array
	{
		$ids = [];
		foreach ($fields as $field)
		{
			$id = (string)($field['id'] ?? '');
			if ($id !== '' && $this->kindOf($field) !== null)
			{
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	/**
	 * @param Evidence[] $evidence
	 * @param array $fields the fields of the document type as the editor is given them: id, type, multiple
	 * @return Candidate[] from the largest basis down
	 */
	public function build(array $evidence, array $fields, DocumentComplexType $type): array
	{
		/** @var array<string, array{condition: Condition, promise: int}> $proposals */
		$proposals = [];
		foreach ($fields as $field)
		{
			$id = (string)($field['id'] ?? '');
			if ($id === '')
			{
				continue;
			}

			$proposed = match ($this->kindOf($field))
			{
				'categorical' => $this->isTextOfNumbers($field, $evidence)
					? [...$this->categoricalConditions($id, $evidence), ...$this->numericConditions($id, $evidence)]
					: $this->categoricalConditions($id, $evidence),
				'numeric' => self::isIdentifierField($id) ? [] : $this->numericConditions($id, $evidence),
				default => [],
			};

			foreach ($proposed as $proposal)
			{
				$proposals[$this->keyOf($proposal['condition'])] = $proposal;
			}
		}

		$candidates = [];
		foreach ($this->mostPromising($proposals) as $proposal)
		{
			array_push($candidates, ...$this->candidatesOf($proposal['condition'], $evidence, $type));
		}

		usort(
			$candidates,
			static fn(Candidate $left, Candidate $right): int => $right->basisCount() <=> $left->basisCount(),
		);

		return array_slice($candidates, 0, self::MAX_CANDIDATES);
	}

	private function kindOf(array $field): ?string
	{
		$baseType = (string)($field['type'] ?? '');
		if (in_array($baseType, self::CATEGORICAL_TYPES, true))
		{
			return 'categorical';
		}

		if (in_array($baseType, self::NUMERIC_TYPES, true) && empty($field['multiple']))
		{
			return 'numeric';
		}

		return null;
	}

	/**
	 * Whether a single text field holds a number in every decision that carries it - the amount of a deal
	 * is declared as a string - and so proposes the thresholds of a number besides its equalities.
	 *
	 * @param Evidence[] $evidence
	 */
	private function isTextOfNumbers(array $field, array $evidence): bool
	{
		$id = (string)($field['id'] ?? '');
		if (($field['type'] ?? '') !== FieldType::STRING || !empty($field['multiple']) || self::isIdentifierField($id))
		{
			return false;
		}

		$carried = false;
		foreach ($evidence as $decision)
		{
			$raw = $decision->document[$id] ?? null;
			if (\CBPHelper::isEmptyValue($raw))
			{
				continue;
			}

			if (!is_scalar($raw) || is_bool($raw) || !is_numeric($raw))
			{
				return false;
			}

			$carried = true;
		}

		return $carried;
	}

	/**
	 * The proposals the engine is asked about: all of them within the limit, otherwise those with the
	 * largest basis the counts promise. The order they were proposed in is kept either way, so the order
	 * of candidates with an equal basis does not depend on the limit.
	 *
	 * @param array<string, array{condition: Condition, promise: int}> $proposals
	 * @return array<string, array{condition: Condition, promise: int}>
	 */
	private function mostPromising(array $proposals): array
	{
		if (count($proposals) <= self::MAX_CONDITIONS)
		{
			return $proposals;
		}

		$order = array_flip(array_keys($proposals));
		$ranked = array_keys($proposals);
		usort(
			$ranked,
			static fn(string $left, string $right): int =>
				[$proposals[$right]['promise'], $order[$left]] <=> [$proposals[$left]['promise'], $order[$right]],
		);

		$kept = array_flip(array_slice($ranked, 0, self::MAX_CONDITIONS));

		return array_intersect_key($proposals, $kept);
	}

	/**
	 * Each value is counted once per decision, in the class of values the engine holds equal to it
	 * {@see self::classOf()}, so a count is never below the number of decisions an equality matches.
	 *
	 * @param Evidence[] $evidence
	 * @return array<int, array{condition: Condition, promise: int}>
	 */
	private function categoricalConditions(string $field, array $evidence): array
	{
		/** @var array<string, array{condition: Condition, class: string}> $conditions */
		$conditions = [];
		/** @var array<string, array{0: int, 1: int}> $counts decisions by the class of the value: rejected, approved */
		$counts = [];
		$emptyClass = "\0empty";

		foreach ($evidence as $decision)
		{
			if (!array_key_exists($field, $decision->document))
			{
				continue;
			}

			$outcome = (int)$decision->approve;
			$raw = $decision->document[$field];
			if (\CBPHelper::isEmptyValue($raw))
			{
				$condition = new Condition($field, Condition::OPERATOR_EMPTY, '');
				$conditions[$this->keyOf($condition)] ??= ['condition' => $condition, 'class' => $emptyClass];
				$counts[$emptyClass][$outcome] = ($counts[$emptyClass][$outcome] ?? 0) + 1;

				continue;
			}

			$carried = [];
			foreach ($this->valuesOf($raw) as $value)
			{
				if (!is_scalar($value))
				{
					continue;
				}

				$class = $this->classOf($value);
				$carried[$class] = true;

				$value = (string)$value;
				if ($value === '' || mb_strlen($value) > ApprovalRules::MAX_TEXT_LENGTH)
				{
					continue;
				}

				$condition = new Condition($field, Condition::OPERATOR_EQUAL, $value);
				$conditions[$this->keyOf($condition)] ??= ['condition' => $condition, 'class' => $class];
			}

			foreach (array_keys($carried) as $class)
			{
				$counts[$class][$outcome] = ($counts[$class][$outcome] ?? 0) + 1;
			}
		}

		$proposals = [];
		foreach ($conditions as $entry)
		{
			$rejected = $counts[$entry['class']][0] ?? 0;
			$approved = $counts[$entry['class']][1] ?? 0;
			if (max($rejected, $approved) < self::MIN_BASIS)
			{
				continue;
			}

			$proposals[] = [
				'condition' => $entry['condition'],
				'promise' => max($this->promiseOf($approved, $rejected), $this->promiseOf($rejected, $approved)),
			];
		}

		return $proposals;
	}

	/**
	 * The class of values the engine holds equal {@see ConditionEvaluator}: a number by its value, so that
	 * "5" and "5.0" meet, anything else by its text. Two values the engine holds equal are always in one
	 * class; the reverse need not hold, which only makes a count larger.
	 */
	private function classOf(int|float|string|bool $value): string
	{
		if (is_int($value) || is_float($value) || is_numeric((string)$value))
		{
			$number = (float)$value;

			// minus zero is equal to zero, but is not spelled the same
			return 'n' . (string)($number == 0 ? 0.0 : $number);
		}

		return 's' . (string)$value;
	}

	/**
	 * The basis a proposal promises for one outcome when the counts are what the engine finds; zero when
	 * they would not make a candidate.
	 */
	private function promiseOf(int $basis, int $opposite): int
	{
		if ($basis < self::MIN_BASIS || $opposite / ($basis + $opposite) > self::MAX_OPPOSITE_SHARE)
		{
			return 0;
		}

		return $basis;
	}

	/**
	 * A threshold from below covers the longest run of the smallest values decided the same way, and one
	 * from above the same run of the largest. A run stops short of a value the other outcome shares, so
	 * that an equal amount of the other side is not taken in by the threshold. A field that follows the time
	 * of the decisions gives none {@see self::followsTime()}.
	 *
	 * @param Evidence[] $evidence
	 * @return array<int, array{condition: Condition, promise: int}>
	 */
	private function numericConditions(string $field, array $evidence): array
	{
		$points = [];
		foreach ($evidence as $decision)
		{
			$raw = $decision->document[$field] ?? null;
			if (is_scalar($raw) && !is_bool($raw) && is_numeric($raw))
			{
				$points[] = [
					'number' => (float)$raw,
					'value' => trim((string)$raw),
					'approve' => $decision->approve,
					'time' => $decision->decidedAt?->getTimestamp(),
				];
			}
		}

		if (!$points || $this->followsTime($points))
		{
			return [];
		}

		usort($points, static fn(array $left, array $right): int => $left['number'] <=> $right['number']);

		$conditions = [];

		$lower = $this->homogeneousRun($points);
		if ($lower > 0)
		{
			$conditions[] = [
				'condition' => new Condition($field, Condition::OPERATOR_LESS_OR_EQUAL, $points[$lower - 1]['value']),
				'promise' => $lower,
			];
		}

		$descending = array_reverse($points);
		$upper = $this->homogeneousRun($descending);
		if ($upper > 0)
		{
			$conditions[] = [
				'condition' => new Condition(
					$field,
					Condition::OPERATOR_GREATER_OR_EQUAL,
					$descending[$upper - 1]['value'],
				),
				'promise' => $upper,
			];
		}

		return $conditions;
	}

	/**
	 * Whether the values grow or fall together with the time of the decisions: over enough moments and
	 * enough pairs of decisions differing both in time and in value, almost every such pair is ordered
	 * by value the same way, or the opposite way, as by time.
	 *
	 * @param array<int, array{number: float, time: ?int}> $points
	 */
	private function followsTime(array $points): bool
	{
		$timed = array_values(array_filter($points, static fn(array $point): bool => $point['time'] !== null));
		if (count(array_unique(array_column($timed, 'time'))) < self::MIN_TREND_MOMENTS)
		{
			return false;
		}

		$concordant = 0;
		$discordant = 0;
		$count = count($timed);
		for ($i = 0; $i < $count; $i++)
		{
			for ($j = $i + 1; $j < $count; $j++)
			{
				$time = $timed[$i]['time'] <=> $timed[$j]['time'];
				$number = $timed[$i]['number'] <=> $timed[$j]['number'];
				if ($time === 0 || $number === 0)
				{
					continue;
				}

				if ($time === $number)
				{
					$concordant++;
				}
				else
				{
					$discordant++;
				}
			}
		}

		$pairs = $concordant + $discordant;
		if ($pairs < self::MIN_TREND_PAIRS)
		{
			return false;
		}

		return min($concordant, $discordant) / $pairs <= self::MAX_TREND_EXCEPTION_SHARE;
	}

	/**
	 * @param array<int, array{number: float, value: string, approve: bool, time: ?int}> $points
	 * @return int the length of the leading run of one outcome that no point outside it shares a value with
	 */
	private function homogeneousRun(array $points): int
	{
		$count = count($points);
		$length = 1;
		while ($length < $count && $points[$length]['approve'] === $points[0]['approve'])
		{
			$length++;
		}

		if ($length < $count)
		{
			$boundary = $points[$length]['number'];
			while ($length > 0 && $points[$length - 1]['number'] === $boundary)
			{
				$length--;
			}
		}

		return $length;
	}

	/**
	 * @param Evidence[] $evidence
	 * @return Candidate[]
	 */
	private function candidatesOf(Condition $condition, array $evidence, DocumentComplexType $type): array
	{
		$matched = [true => [], false => []];
		$failed = [];
		foreach ($evidence as $decision)
		{
			try
			{
				$matches = $this->evaluator->match($condition, $decision->document, $type);
			}
			catch (ConditionFailedException)
			{
				// the condition has no answer for this document, so it neither supports nor contradicts it
				$failed[$decision->taskId] = $decision->taskId;

				continue;
			}

			if ($matches)
			{
				$matched[$decision->approve][$decision->taskId] = $decision->taskId;
			}
		}

		$candidates = [];
		foreach ([true, false] as $approve)
		{
			$basis = array_values($matched[$approve]);
			$opposite = array_values($matched[!$approve]);
			$total = count($basis) + count($opposite);

			if (count($basis) >= self::MIN_BASIS && count($opposite) / $total <= self::MAX_OPPOSITE_SHARE)
			{
				$candidates[] = new Candidate(
					field: $condition->field,
					operator: $condition->operator,
					value: (string)$condition->value,
					outcome: $approve ? Candidate::OUTCOME_APPROVE : Candidate::OUTCOME_REJECT,
					basis: $basis,
					opposite: $opposite,
					failed: array_values($failed),
				);
			}
		}

		return $candidates;
	}

	/**
	 * The values of the field as the engine reads them {@see ConditionEvaluator}: a list of options
	 * arrives keyed by the option, and the option is what the rule is written with.
	 *
	 * @return array<int, mixed>
	 */
	private function valuesOf(mixed $raw): array
	{
		if (!is_array($raw))
		{
			return [$raw];
		}

		return \CBPHelper::isAssociativeArray($raw) ? array_keys($raw) : array_values($raw);
	}

	private function keyOf(Condition $condition): string
	{
		return $condition->field . "\0" . $condition->operator . "\0" . (string)$condition->value;
	}
}
