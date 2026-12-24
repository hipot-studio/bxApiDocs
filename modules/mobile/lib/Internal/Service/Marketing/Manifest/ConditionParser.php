<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Entity\Marketing\Choice;
use Bitrix\Mobile\Internal\Entity\Marketing\Condition;
use Bitrix\Mobile\Internal\Entity\Marketing\ConditionGroup;
use Bitrix\Mobile\Internal\Entity\Marketing\Operator;
use Bitrix\Mobile\Internal\Entity\Marketing\Verdict;
use Bitrix\Mobile\Internal\Integration\Bitrix24\License;

/**
 * Conditions and steps of a banner as a manifest declares them.
 *
 * A group is {"allOf": [...]} or {"anyOf": [...]}, two levels deep at most, as ConditionGroup allows.
 * A condition is {"fact", "op": in|range|dateRange|enum, "values" | "from" / "to", "unknownAs"?} and the
 * parameters of its fact; those come from a closed dictionary, and each takes symbolic values only,
 * which the parser resolves itself. A step is {"code", "when"?}; a step without conditions always matches.
 * A key whose value is null is a key not given.
 *
 * The check and the build are separate. normalize*() checks a node and returns its checked form: scalars
 * and arrays only, symbolic values kept as tokens, so the form can be cached. build*() trusts that form
 * and resolves the tokens anew on every call, since the moment they stand for is not the manifest's to
 * know. Which facts exist and which operators they take is the registry's to check, not the parser's.
 * check*() is the same check reporting each fault to a receiver: normalize*() throws the first, a receiver of all
 * faults lets the check go on past the nodes it can still check.
 *
 * @phpstan-type NormalizedCondition array{
 *     fact: string,
 *     op: string,
 *     params: array{values?: list<scalar>, from?: int|float|string, to?: int|float|string},
 *     factParams: array<string, self::PORTAL_CREATED_AT>,
 *     unknownAs: ?string,
 * }
 * @phpstan-type NormalizedInnerGroup array{anyOf: bool, items: list<NormalizedCondition>}
 * @phpstan-type NormalizedGroup array{anyOf: bool, items: list<NormalizedCondition|NormalizedInnerGroup>}
 * @phpstan-type NormalizedStep array{code: string, when: NormalizedGroup}
 */
final class ConditionParser
{
	public const PORTAL_CREATED_AT = 'portalCreatedAt';

	/** Parameters of a fact a manifest may state => the symbolic values each one takes. */
	public const PARAMS = ['since' => [self::PORTAL_CREATED_AT]];

	private const KEY_ALL_OF = 'allOf';
	private const KEY_ANY_OF = 'anyOf';
	private const KEY_FACT = 'fact';
	private const KEY_OP = 'op';
	private const KEY_UNKNOWN_AS = 'unknownAs';
	private const KEY_CODE = 'code';
	private const KEY_WHEN = 'when';

	private const OPERATORS = [
		'in' => Operator::InSet,
		'range' => Operator::Range,
		'dateRange' => Operator::DateRange,
		'enum' => Operator::Enumeration,
	];

	private const DATE_FORMAT = 'Y-m-d';

	private const FACT_PATTERN = '/^[a-z][a-zA-Z0-9]*(\.[a-z][a-zA-Z0-9]*)+$/D';
	private const STEP_PATTERN = '/^[a-z][a-z0-9_]*$/D';

	private ?License $license;

	public function __construct(?License $license = null)
	{
		$this->license = $license;
	}

	/**
	 * @throws ManifestException
	 * @throws ArgumentException
	 */
	public function parseGroup(array $node, string $path = '$'): ConditionGroup
	{
		return $this->buildGroup($this->normalizeGroup($node, $path));
	}

	/**
	 * @param array $steps list of {code, when?} in the order they are tried
	 * @throws ManifestException
	 * @throws ArgumentException
	 */
	public function parseChoice(string $name, array $steps, string $path = 'steps'): Choice
	{
		return $this->buildChoice($name, $this->normalizeChoice($steps, $path));
	}

	/**
	 * @return NormalizedGroup the checked form of the group
	 * @throws ManifestException
	 */
	public function normalizeGroup(array $node, string $path = '$'): array
	{
		return self::checkedForm($this->checkGroup($node, $path, ManifestFaults::firstOnly()));
	}

	/**
	 * @return list<NormalizedStep> the checked form of the steps
	 * @throws ManifestException
	 */
	public function normalizeChoice(array $steps, string $path = 'steps'): array
	{
		$faults = ManifestFaults::firstOnly();
		if ($steps === [] || !array_is_list($steps))
		{
			$faults->add($path, 'steps must be a non-empty list');
		}

		return self::checkedForm($this->checkChoice($steps, $path, $faults));
	}

	/**
	 * Checks a group, reporting each fault it finds to the receiver; the nodes inside a node of a wrong kind are
	 * not checked.
	 *
	 * @return NormalizedGroup|null the checked form of the group, null when it has a fault
	 * @throws ManifestException when the receiver throws the fault
	 */
	public function checkGroup(array $node, string $path, ManifestFaults $faults): ?array
	{
		$group = self::readGroup($node, $path, $faults);
		if ($group === null)
		{
			return null;
		}

		[$anyOf, $items, $itemsPath] = $group;
		$normalized = [];
		$isValid = true;
		foreach ($items as $index => $item)
		{
			$checkedItem = $this->checkItem($item, $itemsPath . '[' . $index . ']', $faults);
			if ($checkedItem === null)
			{
				$isValid = false;

				continue;
			}

			$normalized[] = $checkedItem;
		}

		return $isValid ? [self::KEY_ANY_OF => $anyOf, 'items' => $normalized] : null;
	}

	/**
	 * Checks steps, reporting each fault it finds to the receiver; a repeated or bad code of a step does not keep
	 * its conditions from being checked. The steps keep their indices in the manifest, so the paths stay right
	 * when the caller has dropped a step; whether they make a non-empty list is the caller's to check.
	 *
	 * @param array<mixed> $steps {code, when?} in the order they are tried
	 * @return list<NormalizedStep>|null the checked form of the steps, null when they have a fault
	 * @throws ManifestException when the receiver throws the fault
	 */
	public function checkChoice(array $steps, string $path, ManifestFaults $faults): ?array
	{
		$normalized = [];
		$codes = [];
		$isValid = true;
		foreach ($steps as $index => $step)
		{
			$stepPath = $path . '[' . $index . ']';
			if (!is_array($step))
			{
				$faults->add($stepPath, 'a step must be an object');
				$isValid = false;

				continue;
			}

			$isValid = self::checkKnownKeys($step, [self::KEY_CODE, self::KEY_WHEN], $stepPath, $faults) && $isValid;

			$code = $step[self::KEY_CODE] ?? null;
			$codePath = $stepPath . '.' . self::KEY_CODE;
			if (!is_string($code) || preg_match(self::STEP_PATTERN, $code) !== 1)
			{
				$faults->add($codePath, 'a step code must match ' . self::STEP_PATTERN);
				$code = null;
			}
			elseif (isset($codes[$code]))
			{
				$faults->add($codePath, 'step "' . $code . '" is declared twice');
				$isValid = false;
			}
			else
			{
				$codes[$code] = true;
			}

			$when = $this->checkWhen($step[self::KEY_WHEN] ?? [], $stepPath . '.' . self::KEY_WHEN, $faults);
			if ($code === null || $when === null)
			{
				$isValid = false;

				continue;
			}

			$normalized[] = [self::KEY_CODE => $code, self::KEY_WHEN => $when];
		}

		return $isValid ? $normalized : null;
	}

	/**
	 * @param NormalizedGroup $normalized the form normalizeGroup() returned
	 * @throws ArgumentException
	 */
	public function buildGroup(array $normalized): ConditionGroup
	{
		$items = array_map(
			fn(array $item): Condition|ConditionGroup => self::isCondition($item)
				? $this->buildCondition($item)
				: $this->buildInnerGroup($item),
			$normalized['items'],
		);

		return $normalized[self::KEY_ANY_OF] ? ConditionGroup::anyOf(...$items) : ConditionGroup::allOf(...$items);
	}

	/**
	 * @param NormalizedCondition|NormalizedInnerGroup $item
	 * @phpstan-assert-if-true NormalizedCondition $item
	 * @phpstan-assert-if-false NormalizedInnerGroup $item
	 * @psalm-assert-if-true NormalizedCondition $item
	 * @psalm-assert-if-false NormalizedInnerGroup $item
	 */
	private static function isCondition(array $item): bool
	{
		return array_key_exists(self::KEY_FACT, $item);
	}

	/**
	 * @param NormalizedInnerGroup $normalized
	 * @throws ArgumentException
	 */
	private function buildInnerGroup(array $normalized): ConditionGroup
	{
		$items = array_map(fn(array $item): Condition => $this->buildCondition($item), $normalized['items']);

		return $normalized[self::KEY_ANY_OF] ? ConditionGroup::anyOf(...$items) : ConditionGroup::allOf(...$items);
	}

	/**
	 * @param list<NormalizedStep> $normalizedSteps the form normalizeChoice() returned
	 * @throws ArgumentException
	 */
	public function buildChoice(string $name, array $normalizedSteps): Choice
	{
		$alternatives = [];
		foreach ($normalizedSteps as $step)
		{
			$alternatives[$step[self::KEY_CODE]] = $this->buildGroup($step[self::KEY_WHEN]);
		}

		return new Choice($name, $alternatives);
	}

	/**
	 * The form a check that stops at the first fault gives: it throws the fault, so the form is always there.
	 *
	 * @template T of array
	 * @param T|null $form
	 * @return T
	 */
	private static function checkedForm(?array $form): array
	{
		if ($form === null)
		{
			throw new \LogicException('A check that stops at the first fault gave no form');
		}

		return $form;
	}

	/**
	 * An item of a group: a condition, or a group of conditions.
	 *
	 * @return NormalizedCondition|NormalizedInnerGroup|null
	 * @throws ManifestException
	 */
	private function checkItem(mixed $item, string $path, ManifestFaults $faults): ?array
	{
		if (!self::isItem($item, $path, $faults))
		{
			return null;
		}

		return array_key_exists(self::KEY_FACT, $item)
			? $this->checkCondition($item, $path, $faults)
			: $this->checkInnerGroup($item, $path, $faults)
		;
	}

	/**
	 * A group nested in a group: conditions only, as ConditionGroup::MAX_DEPTH allows two levels.
	 *
	 * @param array<mixed> $node
	 * @return NormalizedInnerGroup|null
	 * @throws ManifestException
	 */
	private function checkInnerGroup(array $node, string $path, ManifestFaults $faults): ?array
	{
		$group = self::readGroup($node, $path, $faults);
		if ($group === null)
		{
			return null;
		}

		[$anyOf, $items, $itemsPath] = $group;
		$normalized = [];
		$isValid = true;
		foreach ($items as $index => $item)
		{
			$checkedItem = $this->checkInnerItem($item, $itemsPath . '[' . $index . ']', $faults);
			if ($checkedItem === null)
			{
				$isValid = false;

				continue;
			}

			$normalized[] = $checkedItem;
		}

		return $isValid ? [self::KEY_ANY_OF => $anyOf, 'items' => $normalized] : null;
	}

	/**
	 * @return NormalizedCondition|null
	 * @throws ManifestException
	 */
	private function checkInnerItem(mixed $item, string $path, ManifestFaults $faults): ?array
	{
		if (!self::isItem($item, $path, $faults))
		{
			return null;
		}

		if (!array_key_exists(self::KEY_FACT, $item))
		{
			$faults->add($path, 'condition groups nest no deeper than ' . ConditionGroup::MAX_DEPTH . ' levels');

			return null;
		}

		return $this->checkCondition($item, $path, $faults);
	}

	/**
	 * @param array<mixed> $node
	 * @return array{0: bool, 1: list<mixed>, 2: string}|null whether the group is anyOf, its items and their path;
	 *     null when the group is of a wrong kind
	 * @throws ManifestException
	 */
	private static function readGroup(array $node, string $path, ManifestFaults $faults): ?array
	{
		if (count($node) !== 1 || !(isset($node[self::KEY_ALL_OF]) || isset($node[self::KEY_ANY_OF])))
		{
			$faults->add($path, 'a group must be {"allOf": [...]} or {"anyOf": [...]}');

			return null;
		}

		$anyOf = isset($node[self::KEY_ANY_OF]);
		$key = $anyOf ? self::KEY_ANY_OF : self::KEY_ALL_OF;
		$itemsPath = $path . '.' . $key;
		$items = $node[$key];
		if (!is_array($items) || !array_is_list($items))
		{
			$faults->add($itemsPath, 'items of a group must be a list');

			return null;
		}

		// "Any of" nothing never matches: what it guards would never be shown. "All of" nothing matches always.
		if ($anyOf && $items === [])
		{
			$faults->add($itemsPath, '"anyOf" needs at least one item');

			return null;
		}

		return [$anyOf, $items, $itemsPath];
	}

	/**
	 * Whether an item of a group is an object; one that is not is a fault.
	 *
	 * @phpstan-assert-if-true array<mixed> $item
	 * @psalm-assert-if-true array<mixed> $item
	 * @throws ManifestException
	 */
	private static function isItem(mixed $item, string $path, ManifestFaults $faults): bool
	{
		if (is_array($item))
		{
			return true;
		}

		$faults->add($path, 'an item must be a condition or a group');

		return false;
	}

	/**
	 * @return NormalizedGroup|null
	 * @throws ManifestException
	 */
	private function checkWhen(mixed $when, string $path, ManifestFaults $faults): ?array
	{
		if (!is_array($when))
		{
			$faults->add($path, 'conditions of a step must be a group');

			return null;
		}

		return $when === [] ? self::alwaysMatches() : $this->checkGroup($when, $path, $faults);
	}

	/**
	 * The operands are not checked when the operator is bad: which of them it takes is not known.
	 *
	 * @return NormalizedCondition|null
	 * @throws ManifestException
	 */
	private function checkCondition(array $node, string $path, ManifestFaults $faults): ?array
	{
		$isValid = self::checkKnownKeys(
			$node,
			[
				self::KEY_FACT,
				self::KEY_OP,
				self::KEY_UNKNOWN_AS,
				Condition::PARAM_VALUES,
				Condition::PARAM_FROM,
				Condition::PARAM_TO,
				...array_keys(self::PARAMS),
			],
			$path,
			$faults,
		);

		$fact = $node[self::KEY_FACT];
		if (!is_string($fact) || preg_match(self::FACT_PATTERN, $fact) !== 1)
		{
			$faults->add($path . '.' . self::KEY_FACT, 'a fact code must match ' . self::FACT_PATTERN);
			$fact = null;
		}

		$op = $node[self::KEY_OP] ?? null;
		if (!is_string($op) || !isset(self::OPERATORS[$op]))
		{
			$faults->add(
				$path . '.' . self::KEY_OP,
				'the operator must be one of ' . implode(', ', array_keys(self::OPERATORS)),
			);
			$op = null;
		}

		$unknownAs = $node[self::KEY_UNKNOWN_AS] ?? null;
		if ($unknownAs !== null && !in_array($unknownAs, [Verdict::Matched->value, Verdict::NotMatched->value], true))
		{
			$faults->add(
				$path . '.' . self::KEY_UNKNOWN_AS,
				'an unknown fact may count as "' . Verdict::Matched->value
					. '" or "' . Verdict::NotMatched->value . '" only',
			);
			$isValid = false;
			$unknownAs = null;
		}

		$params = $op === null ? null : self::checkOperands(self::OPERATORS[$op], $node, $path, $faults);
		$factParams = self::checkFactParams($node, $path, $faults);
		if (!$isValid || $fact === null || $op === null || $params === null || $factParams === null)
		{
			return null;
		}

		return [
			self::KEY_FACT => $fact,
			self::KEY_OP => $op,
			'params' => $params,
			'factParams' => $factParams,
			self::KEY_UNKNOWN_AS => $unknownAs,
		];
	}

	/**
	 * @return array{values?: list<scalar>, from?: int|float|string, to?: int|float|string}|null
	 * @throws ManifestException
	 */
	private static function checkOperands(Operator $operator, array $node, string $path, ManifestFaults $faults): ?array
	{
		$isSet = $operator === Operator::InSet || $operator === Operator::Enumeration;
		$foreign = $isSet ? [Condition::PARAM_FROM, Condition::PARAM_TO] : [Condition::PARAM_VALUES];
		$isValid = true;
		foreach ($foreign as $key)
		{
			if (isset($node[$key]))
			{
				$faults->add($path . '.' . $key, 'the operator "' . $node[self::KEY_OP] . '" takes no "' . $key . '"');
				$isValid = false;
			}
		}

		$operands = $isSet
			? self::checkValues($node, $path, $faults)
			: self::checkBounds($operator, $node, $path, $faults)
		;

		return $isValid ? $operands : null;
	}

	/**
	 * @return array{values: list<scalar>}|null
	 * @throws ManifestException
	 */
	private static function checkValues(array $node, string $path, ManifestFaults $faults): ?array
	{
		$values = $node[Condition::PARAM_VALUES] ?? null;
		$valuesPath = $path . '.' . Condition::PARAM_VALUES;
		if (!is_array($values) || $values === [] || !array_is_list($values))
		{
			$faults->add($valuesPath, 'values must be a non-empty list');

			return null;
		}

		$checked = [];
		$isValid = true;
		foreach ($values as $index => $value)
		{
			if (!is_scalar($value))
			{
				$faults->add($valuesPath . '[' . $index . ']', 'a value must be a scalar');
				$isValid = false;

				continue;
			}

			$checked[] = $value;
		}

		return $isValid ? [Condition::PARAM_VALUES => $checked] : null;
	}

	/**
	 * Whether the range has a bound and its bounds are in order is not checked when a bound is bad.
	 *
	 * @return array{from?: int|float|string, to?: int|float|string}|null
	 * @throws ManifestException
	 */
	private static function checkBounds(Operator $operator, array $node, string $path, ManifestFaults $faults): ?array
	{
		$bounds = [];
		$isValid = true;
		foreach ([Condition::PARAM_FROM, Condition::PARAM_TO] as $key)
		{
			if (!isset($node[$key]))
			{
				continue;
			}

			$bound = self::checkBound($operator, $node[$key], $path . '.' . $key, $faults);
			if ($bound === null)
			{
				$isValid = false;

				continue;
			}

			$bounds[$key] = $bound;
		}

		if (!$isValid)
		{
			return null;
		}

		if ($bounds === [])
		{
			$faults->add($path, 'a range needs "from", "to" or both');

			return null;
		}

		if (isset($bounds[Condition::PARAM_FROM], $bounds[Condition::PARAM_TO])
			&& $bounds[Condition::PARAM_FROM] > $bounds[Condition::PARAM_TO])
		{
			$faults->add($path, '"from" is past "to"');

			return null;
		}

		return $bounds;
	}

	/**
	 * A bound of a range: a date YYYY-MM-DD for a range of dates, a number for any other.
	 *
	 * @return int|float|string|null the bound, null when it is bad
	 * @throws ManifestException
	 */
	private static function checkBound(
		Operator $operator,
		mixed $bound,
		string $path,
		ManifestFaults $faults,
	): int|float|string|null
	{
		if ($operator === Operator::DateRange)
		{
			if (is_string($bound) && self::isDate($bound))
			{
				return $bound;
			}

			$faults->add($path, 'a bound must be a date YYYY-MM-DD');

			return null;
		}

		if (is_int($bound) || is_float($bound))
		{
			return $bound;
		}

		$faults->add($path, 'a bound must be a number');

		return null;
	}

	/**
	 * @return array<string, self::PORTAL_CREATED_AT>|null parameter => its symbolic value
	 * @throws ManifestException
	 */
	private static function checkFactParams(array $node, string $path, ManifestFaults $faults): ?array
	{
		$params = [];
		$isValid = true;
		foreach (self::PARAMS as $name => $symbols)
		{
			if (!isset($node[$name]))
			{
				continue;
			}

			$symbol = array_search($node[$name], $symbols, true);
			if ($symbol === false)
			{
				$faults->add($path . '.' . $name, 'the parameter takes ' . implode(', ', $symbols) . ' only');
				$isValid = false;

				continue;
			}

			$params[$name] = $symbols[$symbol];
		}

		return $isValid ? $params : null;
	}

	/**
	 * @param NormalizedCondition $normalized
	 * @throws ArgumentException
	 */
	private function buildCondition(array $normalized): Condition
	{
		$operator = self::OPERATORS[$normalized[self::KEY_OP]];
		$params = $normalized['params'];
		if ($operator === Operator::DateRange)
		{
			foreach ([Condition::PARAM_FROM, Condition::PARAM_TO] as $key)
			{
				$bound = $params[$key] ?? null;
				if (is_string($bound))
				{
					$params[$key] = new Date($bound, self::DATE_FORMAT);
				}
			}
		}

		foreach ($normalized['factParams'] as $name => $token)
		{
			$value = $this->resolve($token);
			if ($value !== null)
			{
				$params[$name] = $value;
			}
		}

		$unknownAs = $normalized[self::KEY_UNKNOWN_AS];

		return new Condition(
			$normalized[self::KEY_FACT],
			$operator,
			$params,
			$unknownAs === null ? null : Verdict::from($unknownAs),
		);
	}

	/**
	 * The value a symbolic parameter stands for now, null when there is none; the parameter is then left
	 * out and its fact answers unknown.
	 *
	 * @param self::PORTAL_CREATED_AT $token
	 */
	private function resolve(string $token): ?DateTime
	{
		return match ($token)
		{
			self::PORTAL_CREATED_AT => $this->getLicense()->getCreatedAt(),
		};
	}

	private function getLicense(): License
	{
		return $this->license ??= new License();
	}

	/**
	 * @return NormalizedGroup
	 */
	private static function alwaysMatches(): array
	{
		return [self::KEY_ANY_OF => false, 'items' => []];
	}

	private static function isDate(mixed $value): bool
	{
		if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1)
		{
			return false;
		}

		$date = \DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value);

		return $date !== false && $date->format(self::DATE_FORMAT) === $value;
	}

	/**
	 * @param string[] $known
	 * @return bool whether every key of the node is known; each unknown one is a fault
	 * @throws ManifestException
	 */
	private static function checkKnownKeys(array $node, array $known, string $path, ManifestFaults $faults): bool
	{
		$isKnown = true;
		foreach (array_keys($node) as $key)
		{
			if (!in_array($key, $known, true))
			{
				$faults->add($path . '.' . $key, 'unknown key');
				$isKnown = false;
			}
		}

		return $isKnown;
	}
}
