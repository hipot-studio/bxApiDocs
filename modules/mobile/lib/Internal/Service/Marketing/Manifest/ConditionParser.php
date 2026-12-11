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
		[$anyOf, $items, $itemsPath] = self::readGroup($node, $path);
		$normalized = [];
		foreach ($items as $index => $item)
		{
			$itemPath = self::itemPath($itemsPath, $index, $item);
			$normalized[] = array_key_exists(self::KEY_FACT, $item)
				? $this->normalizeCondition($item, $itemPath)
				: $this->normalizeInnerGroup($item, $itemPath);
		}

		return [self::KEY_ANY_OF => $anyOf, 'items' => $normalized];
	}

	/**
	 * @return list<NormalizedStep> the checked form of the steps
	 * @throws ManifestException
	 */
	public function normalizeChoice(array $steps, string $path = 'steps'): array
	{
		if ($steps === [] || !array_is_list($steps))
		{
			throw new ManifestException($path, 'steps must be a non-empty list');
		}

		$normalized = [];
		$codes = [];
		foreach ($steps as $index => $step)
		{
			$stepPath = $path . '[' . $index . ']';
			if (!is_array($step))
			{
				throw new ManifestException($stepPath, 'a step must be an object');
			}

			self::assertKnownKeys($step, [self::KEY_CODE, self::KEY_WHEN], $stepPath);

			$code = $step[self::KEY_CODE] ?? null;
			if (!is_string($code) || preg_match(self::STEP_PATTERN, $code) !== 1)
			{
				throw new ManifestException(
					$stepPath . '.' . self::KEY_CODE,
					'a step code must match ' . self::STEP_PATTERN,
				);
			}

			if (isset($codes[$code]))
			{
				throw new ManifestException($stepPath . '.' . self::KEY_CODE, 'step "' . $code . '" is declared twice');
			}
			$codes[$code] = true;

			$when = $step[self::KEY_WHEN] ?? [];
			if (!is_array($when))
			{
				throw new ManifestException($stepPath . '.' . self::KEY_WHEN, 'conditions of a step must be a group');
			}

			$normalized[] = [
				self::KEY_CODE => $code,
				self::KEY_WHEN => $when === []
					? self::alwaysMatches()
					: $this->normalizeGroup($when, $stepPath . '.' . self::KEY_WHEN),
			];
		}

		return $normalized;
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
	 * A group nested in a group: conditions only, as ConditionGroup::MAX_DEPTH allows two levels.
	 *
	 * @param array<mixed> $node
	 * @return NormalizedInnerGroup
	 * @throws ManifestException
	 */
	private function normalizeInnerGroup(array $node, string $path): array
	{
		[$anyOf, $items, $itemsPath] = self::readGroup($node, $path);
		$normalized = [];
		foreach ($items as $index => $item)
		{
			$itemPath = self::itemPath($itemsPath, $index, $item);
			if (!array_key_exists(self::KEY_FACT, $item))
			{
				throw new ManifestException(
					$itemPath,
					'condition groups nest no deeper than ' . ConditionGroup::MAX_DEPTH . ' levels',
				);
			}

			$normalized[] = $this->normalizeCondition($item, $itemPath);
		}

		return [self::KEY_ANY_OF => $anyOf, 'items' => $normalized];
	}

	/**
	 * @param array<mixed> $node
	 * @return array{0: bool, 1: list<mixed>, 2: string} whether the group is anyOf, its items and their path
	 * @throws ManifestException
	 */
	private static function readGroup(array $node, string $path): array
	{
		if (count($node) !== 1 || !(isset($node[self::KEY_ALL_OF]) || isset($node[self::KEY_ANY_OF])))
		{
			throw new ManifestException($path, 'a group must be {"allOf": [...]} or {"anyOf": [...]}');
		}

		$anyOf = isset($node[self::KEY_ANY_OF]);
		$key = $anyOf ? self::KEY_ANY_OF : self::KEY_ALL_OF;
		$itemsPath = $path . '.' . $key;
		$items = $node[$key];
		if (!is_array($items) || !array_is_list($items))
		{
			throw new ManifestException($itemsPath, 'items of a group must be a list');
		}

		// "Any of" nothing never matches: what it guards would never be shown. "All of" nothing matches always.
		if ($anyOf && $items === [])
		{
			throw new ManifestException($itemsPath, '"anyOf" needs at least one item');
		}

		return [$anyOf, $items, $itemsPath];
	}

	/**
	 * The path of an item of a group; an item that is not an object is turned away.
	 *
	 * @phpstan-assert array<mixed> $item
	 * @psalm-assert array<mixed> $item
	 * @throws ManifestException
	 */
	private static function itemPath(string $itemsPath, int $index, mixed $item): string
	{
		$itemPath = $itemsPath . '[' . $index . ']';
		if (!is_array($item))
		{
			throw new ManifestException($itemPath, 'an item must be a condition or a group');
		}

		return $itemPath;
	}

	/**
	 * @return NormalizedCondition
	 * @throws ManifestException
	 */
	private function normalizeCondition(array $node, string $path): array
	{
		self::assertKnownKeys(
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
		);

		$fact = $node[self::KEY_FACT];
		if (!is_string($fact) || preg_match(self::FACT_PATTERN, $fact) !== 1)
		{
			throw new ManifestException($path . '.' . self::KEY_FACT, 'a fact code must match ' . self::FACT_PATTERN);
		}

		$op = $node[self::KEY_OP] ?? null;
		if (!is_string($op) || !isset(self::OPERATORS[$op]))
		{
			throw new ManifestException(
				$path . '.' . self::KEY_OP,
				'the operator must be one of ' . implode(', ', array_keys(self::OPERATORS)),
			);
		}

		$unknownAs = $node[self::KEY_UNKNOWN_AS] ?? null;
		if ($unknownAs !== null && !in_array($unknownAs, [Verdict::Matched->value, Verdict::NotMatched->value], true))
		{
			throw new ManifestException(
				$path . '.' . self::KEY_UNKNOWN_AS,
				'an unknown fact may count as "' . Verdict::Matched->value
					. '" or "' . Verdict::NotMatched->value . '" only',
			);
		}

		return [
			self::KEY_FACT => $fact,
			self::KEY_OP => $op,
			'params' => self::normalizeOperands(self::OPERATORS[$op], $node, $path),
			'factParams' => self::normalizeFactParams($node, $path),
			self::KEY_UNKNOWN_AS => $unknownAs,
		];
	}

	/**
	 * @return array{values?: list<scalar>, from?: int|float|string, to?: int|float|string}
	 * @throws ManifestException
	 */
	private static function normalizeOperands(Operator $operator, array $node, string $path): array
	{
		$isSet = $operator === Operator::InSet || $operator === Operator::Enumeration;
		$foreign = $isSet ? [Condition::PARAM_FROM, Condition::PARAM_TO] : [Condition::PARAM_VALUES];
		foreach ($foreign as $key)
		{
			if (isset($node[$key]))
			{
				throw new ManifestException(
					$path . '.' . $key,
					'the operator "' . $node[self::KEY_OP] . '" takes no "' . $key . '"',
				);
			}
		}

		if ($isSet)
		{
			$values = $node[Condition::PARAM_VALUES] ?? null;
			$valuesPath = $path . '.' . Condition::PARAM_VALUES;
			if (!is_array($values) || $values === [] || !array_is_list($values))
			{
				throw new ManifestException($valuesPath, 'values must be a non-empty list');
			}

			$checked = [];
			foreach ($values as $index => $value)
			{
				if (!is_scalar($value))
				{
					throw new ManifestException($valuesPath . '[' . $index . ']', 'a value must be a scalar');
				}

				$checked[] = $value;
			}

			return [Condition::PARAM_VALUES => $checked];
		}

		$bounds = [];
		foreach ([Condition::PARAM_FROM, Condition::PARAM_TO] as $key)
		{
			if (!isset($node[$key]))
			{
				continue;
			}

			$bounds[$key] = self::checkBound($operator, $node[$key], $path . '.' . $key);
		}

		if ($bounds === [])
		{
			throw new ManifestException($path, 'a range needs "from", "to" or both');
		}

		if (isset($bounds[Condition::PARAM_FROM], $bounds[Condition::PARAM_TO])
			&& $bounds[Condition::PARAM_FROM] > $bounds[Condition::PARAM_TO])
		{
			throw new ManifestException($path, '"from" is past "to"');
		}

		return $bounds;
	}

	/**
	 * A bound of a range: a date YYYY-MM-DD for a range of dates, a number for any other.
	 *
	 * @throws ManifestException
	 */
	private static function checkBound(Operator $operator, mixed $bound, string $path): int|float|string
	{
		if ($operator === Operator::DateRange)
		{
			if (is_string($bound) && self::isDate($bound))
			{
				return $bound;
			}

			throw new ManifestException($path, 'a bound must be a date YYYY-MM-DD');
		}

		if (is_int($bound) || is_float($bound))
		{
			return $bound;
		}

		throw new ManifestException($path, 'a bound must be a number');
	}

	/**
	 * @return array<string, self::PORTAL_CREATED_AT> parameter => its symbolic value
	 * @throws ManifestException
	 */
	private static function normalizeFactParams(array $node, string $path): array
	{
		$params = [];
		foreach (self::PARAMS as $name => $symbols)
		{
			if (!isset($node[$name]))
			{
				continue;
			}

			$symbol = array_search($node[$name], $symbols, true);
			if ($symbol === false)
			{
				throw new ManifestException(
					$path . '.' . $name,
					'the parameter takes ' . implode(', ', $symbols) . ' only',
				);
			}

			$params[$name] = $symbols[$symbol];
		}

		return $params;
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
	 * @throws ManifestException
	 */
	private static function assertKnownKeys(array $node, array $known, string $path): void
	{
		foreach (array_keys($node) as $key)
		{
			if (!in_array($key, $known, true))
			{
				throw new ManifestException($path . '.' . $key, 'unknown key');
			}
		}
	}
}
