<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Mobile\Internal\Entity\Marketing\Choice;
use Bitrix\Mobile\Internal\Entity\Marketing\Condition;
use Bitrix\Mobile\Internal\Entity\Marketing\ConditionGroup;
use Bitrix\Mobile\Internal\Entity\Marketing\FactDefinition;
use Bitrix\Mobile\Internal\Entity\Marketing\FactType;
use Bitrix\Mobile\Internal\Entity\Marketing\Operator;
use Bitrix\Mobile\Internal\Entity\Marketing\RuleDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\BannerPlacement;
use Bitrix\Mobile\Internal\Service\Marketing\Rule\ManifestBannerRuleSet;
use Psr\Container\ContainerInterface;

/**
 * Facts and rules by their stable codes. A definition is judged once, when it is plugged in: a fact
 * code belongs to the first source that declares it, and a rule is accepted only when every fact it
 * names is registered and serves its channel, with an operator that fits the type of the fact and
 * parameters of that type.
 * A wrong definition is turned away alone, reported in the Result, and changes nothing registered; the
 * sources and sets built by fromSection have their refusals written down in the journal as well.
 * A source or a set that throws while it declares itself,
 * or that the container throws on while building it, is turned away whole and written down in the
 * journal, and the others are plugged in as usual.
 *
 * A set that names its channel (ChannelRuleSet) is put aside when plugged in and asked for its rules only
 * when its channel or an unregistered code is first asked about, once. Its rules are judged then, and its
 * refusals are written down in the journal in the same words as those of fromSection; a rule of
 * another channel in it is turned away. So a question about one channel, or about registered codes, never
 * reads the rules of another set.
 */
final class Registry
{
	public const ERROR_INVALID_DEFINITION = 'MARKETING_INVALID_DEFINITION';
	public const ERROR_DEFINITION_FAILED = 'MARKETING_DEFINITION_FAILED';
	public const ERROR_DUPLICATE_FACT = 'MARKETING_DUPLICATE_FACT';
	public const ERROR_DUPLICATE_RULE = 'MARKETING_DUPLICATE_RULE';
	public const ERROR_UNKNOWN_FACT = 'MARKETING_UNKNOWN_FACT';
	public const ERROR_OPERATOR_MISMATCH = 'MARKETING_OPERATOR_MISMATCH';
	public const ERROR_UNDECLARED_VALUE = 'MARKETING_UNDECLARED_VALUE';
	public const ERROR_INVALID_PARAMS = 'MARKETING_INVALID_PARAMS';
	public const ERROR_FACT_OUTSIDE_CHANNEL = 'MARKETING_FACT_OUTSIDE_CHANNEL';

	/** @var array<string, FactDefinition> */
	private array $facts = [];

	/** @var array<string, FactSource> */
	private array $sources = [];

	/** @var array<string, RuleDefinition> */
	private array $rules = [];

	/** @var array<string, ChannelRuleSet[]> channel => sets put aside until the channel is asked about */
	private array $pending = [];

	private readonly SelectionLog $log;

	public function __construct(?SelectionLog $log = null)
	{
		$this->log = $log ?? new SelectionLog();
	}

	/**
	 * @param MarketingFacts|MarketingRules ...$excluded the cases the caller builds itself
	 * @return array{facts: list<class-string<FactSource>>, rules: list<class-string<RuleSet>>}
	 */
	public static function sharedSection(MarketingFacts|MarketingRules ...$excluded): array
	{
		$pick = static fn(array $cases): array => array_values(array_column(
			array_filter($cases, static fn(MarketingFacts|MarketingRules $case): bool => !in_array($case, $excluded, true)),
			'value',
		));

		return [
			'facts' => $pick(MarketingFacts::cases()),
			'rules' => $pick(MarketingRules::cases()),
		];
	}

	/**
	 * The section names sources under "facts" and rule sets under "rules" by class, and the container
	 * builds them; facts go first, since rules are judged against them. An entry that is not a source
	 * or a set is skipped, and one the container cannot build is skipped and written down.
	 */
	public static function fromSection(
		ContainerInterface $services,
		array $section,
		?SelectionLog $log = null,
	): self
	{
		$registry = new self($log);
		foreach ($registry->build($section['facts'] ?? [], FactSource::class, $services) as $source)
		{
			$registry->writeDownRefusals($source, $registry->addFactSource($source));
		}

		foreach ($registry->build($section['rules'] ?? [], RuleSet::class, $services) as $ruleSet)
		{
			$registry->writeDownRefusals($ruleSet, $registry->addRuleSet($ruleSet));
		}

		return $registry;
	}

	/**
	 * Writes down the definitions a result of plugging in turned away, a line for each, so a rule missing
	 * later is traced to its cause. A source or a set that threw is written down already when turned away.
	 */
	public function writeDownRefusals(FactSource|RuleSet $definitions, Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === self::ERROR_DEFINITION_FAILED)
			{
				continue;
			}

			$this->log->write(
				'Marketing selection: ' . get_debug_type($definitions) . ' - turned away: ' . $error->getMessage(),
			);
		}
	}

	public function addFactSource(FactSource $source): Result
	{
		$result = new Result();
		try
		{
			$definitions = $source->getDefinitions();
		}
		catch (\Throwable $throwable)
		{
			return $result->addError($this->turnAway($source, 'cannot declare its facts', $throwable));
		}

		foreach ($definitions as $definition)
		{
			if (!$definition instanceof FactDefinition)
			{
				$result->addError(new Error(
					get_debug_type($source) . ' declares something that is not a fact',
					self::ERROR_INVALID_DEFINITION,
				));

				continue;
			}

			if (isset($this->facts[$definition->code]))
			{
				$result->addError(new Error(
					'Fact "' . $definition->code . '" is already registered',
					self::ERROR_DUPLICATE_FACT,
					['fact' => $definition->code],
				));

				continue;
			}

			$this->facts[$definition->code] = $definition;
			$this->sources[$definition->code] = $source;
		}

		return $result;
	}

	/**
	 * A set that names its channel is put aside, and the result says nothing of its rules: they are judged,
	 * and their refusals written down, when the channel is first asked about.
	 */
	public function addRuleSet(RuleSet $ruleSet): Result
	{
		if ($ruleSet instanceof ChannelRuleSet)
		{
			$this->pending[$ruleSet->getChannel()][] = $ruleSet;

			return new Result();
		}

		return $this->registerRules($ruleSet, null);
	}

	/**
	 * @param string|null $channel the channel every rule of the set must belong to; any when null
	 */
	private function registerRules(RuleSet $ruleSet, ?string $channel): Result
	{
		$result = new Result();
		try
		{
			$rules = $ruleSet->getRules();
		}
		catch (\Throwable $throwable)
		{
			return $result->addError($this->turnAway($ruleSet, 'cannot give its rules', $throwable));
		}

		foreach ($rules as $rule)
		{
			if (!$rule instanceof RuleDefinition)
			{
				$result->addError(new Error(
					get_debug_type($ruleSet) . ' gives something that is not a rule',
					self::ERROR_INVALID_DEFINITION,
				));

				continue;
			}

			$error = $channel !== null && $rule->channel !== $channel
				? new Error(
					'Rule "' . $rule->code . '" of channel "' . $rule->channel . '" is given by a set of channel "'
						. $channel . '"',
					self::ERROR_INVALID_DEFINITION,
					['rule' => $rule->code],
				)
				: $this->checkRule($rule)
			;
			if ($error !== null)
			{
				$result->addError($error);

				continue;
			}

			$this->rules[$rule->code] = $rule;
		}

		return $result;
	}

	/**
	 * A code that is not registered loads every set put aside before the answer, so a code of such a set
	 * is never reported unknown.
	 */
	public function getRule(string $code): ?RuleDefinition
	{
		if (!isset($this->rules[$code]))
		{
			foreach (array_keys($this->pending) as $channel)
			{
				$this->loadChannel($channel);
			}
		}

		return $this->rules[$code] ?? null;
	}

	/**
	 * @return RuleDefinition[] in registration order: the rules of the channel acting in the placement,
	 *     including those bound to no placement; every rule of the channel when no placement is given
	 */
	public function getRulesFor(string $channel, ?string $placement): array
	{
		$this->loadChannel($channel);

		return array_values(array_filter(
			$this->rules,
			static fn(RuleDefinition $rule): bool => self::actsIn($rule, $channel, $placement),
		));
	}

	/**
	 * Whether the rule acts in the channel and the placement: a rule bound to no placement acts in every
	 * placement of its channel, and no placement asks about the whole channel.
	 */
	public static function actsIn(RuleDefinition $rule, string $channel, ?string $placement): bool
	{
		return $rule->channel === $channel
			&& (
				$placement === null
				|| $rule->placements === []
				|| ($channel === ManifestBannerRuleSet::CHANNEL
					? BannerPlacement::matches($rule->placements, $placement)
					: in_array($placement, $rule->placements, true))
			)
		;
	}

	public function getFact(string $code): ?FactDefinition
	{
		return $this->facts[$code] ?? null;
	}

	public function getSource(string $factCode): ?FactSource
	{
		return $this->sources[$factCode] ?? null;
	}

	public function hasChannel(string $channel): bool
	{
		return $this->answerLoading($channel, fn(): bool => $this->hasRegisteredChannel($channel));
	}

	/**
	 * A placement is known once a rule of the channel names it; a rule bound to no placement names none.
	 */
	public function hasPlacement(string $channel, string $placement): bool
	{
		return $this->answerLoading($channel, fn(): bool => $this->hasRegisteredPlacement($channel, $placement));
	}

	/**
	 * Answers by the registered rules first and loads the channel only when they say no.
	 *
	 * @param \Closure(): bool $answer
	 */
	private function answerLoading(string $channel, \Closure $answer): bool
	{
		$known = $answer();
		if ($known || !isset($this->pending[$channel]))
		{
			return $known;
		}

		$this->loadChannel($channel);

		return $answer();
	}

	private function hasRegisteredChannel(string $channel): bool
	{
		foreach ($this->rules as $rule)
		{
			if ($rule->channel === $channel)
			{
				return true;
			}
		}

		return false;
	}

	private function hasRegisteredPlacement(string $channel, string $placement): bool
	{
		foreach ($this->rules as $rule)
		{
			if ($rule->placements !== [] && self::actsIn($rule, $channel, $placement))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Asks the sets put aside for the channel for their rules, once: a set is taken off the list before it is
	 * asked, so a set that throws is not asked again.
	 */
	private function loadChannel(string $channel): void
	{
		$sets = $this->pending[$channel] ?? [];
		unset($this->pending[$channel]);

		foreach ($sets as $ruleSet)
		{
			$this->writeDownRefusals($ruleSet, $this->registerRules($ruleSet, $channel));
		}
	}

	/**
	 * Checks the rule as plugging it in would, every fault of it in the order of that check, and registers nothing:
	 * the rules, the sets put aside and the journal stay as they are. A code registered already does not stop the
	 * conditions, an alternative of the choice that is not a group does; a condition is refused at the first link of
	 * its chain that fails, and in its values once for every value that fails.
	 */
	public function checkRuleFully(RuleDefinition $rule): Result
	{
		$result = new Result();
		$this->inspectRule($rule, static function (Error $error) use ($result): bool {
			$result->addError($error);

			return true;
		});

		return $result;
	}

	private function checkRule(RuleDefinition $rule): ?Error
	{
		$first = null;
		$this->inspectRule($rule, static function (Error $error) use (&$first): bool {
			$first = $error;

			return false;
		});

		return $first;
	}

	/**
	 * The one order of the check of a rule, for plugging it in and for checking it fully.
	 *
	 * @param \Closure(Error): bool $refuse takes a fault and tells whether the check goes on
	 */
	private function inspectRule(RuleDefinition $rule, \Closure $refuse): void
	{
		if (isset($this->rules[$rule->code]))
		{
			$repeated = new Error(
				'Rule "' . $rule->code . '" is already registered',
				self::ERROR_DUPLICATE_RULE,
				['rule' => $rule->code],
			);
			if (!$refuse($repeated))
			{
				return;
			}
		}

		if (!self::hasOnlyGroupAlternatives($rule->choice))
		{
			$refuse(new Error(
				'Rule "' . $rule->code . '" has an alternative that is not a group of conditions',
				self::ERROR_INVALID_DEFINITION,
				['rule' => $rule->code],
			));

			return;
		}

		$conditions = [...self::collectConditions($rule->conditions), ...self::collectChoiceConditions($rule->choice)];
		foreach ($conditions as $condition)
		{
			if (!$this->checkCondition($condition, $rule, $refuse))
			{
				return;
			}
		}
	}

	/**
	 * @param \Closure(Error): bool $refuse
	 * @return bool whether the check goes on
	 */
	private function checkCondition(Condition $condition, RuleDefinition $rule, \Closure $refuse): bool
	{
		$ruleCode = $rule->code;
		$fact = $this->facts[$condition->factCode] ?? null;
		if ($fact === null)
		{
			return $refuse(
				self::conditionError(self::ERROR_UNKNOWN_FACT, 'the fact is not registered', $condition, $ruleCode),
			);
		}

		if ($fact->channel !== null && $fact->channel !== $rule->channel)
		{
			return $refuse(self::conditionError(
				self::ERROR_FACT_OUTSIDE_CHANNEL,
				'the fact serves the rules of channel "' . $fact->channel . '" only',
				$condition,
				$ruleCode,
			));
		}

		if (!self::fits($condition->operator, $fact->type))
		{
			return $refuse(self::conditionError(
				self::ERROR_OPERATOR_MISMATCH,
				$condition->operator->name . ' does not fit a fact of type ' . $fact->type->name,
				$condition,
				$ruleCode,
			));
		}

		return match ($condition->operator)
		{
			Operator::InSet, Operator::Enumeration => self::checkValues($condition, $fact, $ruleCode, $refuse),
			Operator::Range => self::checkBounds(
				$condition,
				static fn(mixed $bound): bool => is_int($bound) || is_float($bound),
				$ruleCode,
				$refuse,
			),
			Operator::DateRange => self::checkBounds(
				$condition,
				static fn(mixed $bound): bool => $bound instanceof Date,
				$ruleCode,
				$refuse,
			),
		};
	}

	/**
	 * An enumeration names only values its fact declares, and so does a set of a fact that declares its
	 * values; a set of an open fact names any value of its type. A value is refused once, for its type first.
	 *
	 * @param \Closure(Error): bool $refuse
	 * @return bool whether the check goes on
	 */
	private static function checkValues(
		Condition $condition,
		FactDefinition $fact,
		string $ruleCode,
		\Closure $refuse,
	): bool
	{
		$values = $condition->params[Condition::PARAM_VALUES] ?? [];
		if (!is_array($values))
		{
			return $refuse(
				self::conditionError(self::ERROR_INVALID_PARAMS, 'the values are not a list', $condition, $ruleCode),
			);
		}

		$mustBeDeclared = $condition->operator === Operator::Enumeration
			|| ($fact->type === FactType::EnumValue && $fact->allowedValues !== [])
		;
		foreach ($values as $value)
		{
			if (!self::isValueOf($fact->type, $value))
			{
				$error = self::conditionError(
					self::ERROR_INVALID_PARAMS,
					'a value is not of type ' . $fact->type->name,
					$condition,
					$ruleCode,
				);
			}
			elseif ($mustBeDeclared && !in_array($value, $fact->allowedValues, true))
			{
				$error = self::conditionError(
					self::ERROR_UNDECLARED_VALUE,
					'the value "' . $value . '" is not declared by the fact',
					$condition,
					$ruleCode,
				);
			}
			else
			{
				continue;
			}

			if (!$refuse($error))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Every bound that does not fit the operator is refused, and the order of the bounds is checked when both fit.
	 *
	 * @param \Closure(mixed): bool $isBound
	 * @param \Closure(Error): bool $refuse
	 * @return bool whether the check goes on
	 */
	private static function checkBounds(
		Condition $condition,
		\Closure $isBound,
		string $ruleCode,
		\Closure $refuse,
	): bool
	{
		$from = $condition->params[Condition::PARAM_FROM] ?? null;
		$to = $condition->params[Condition::PARAM_TO] ?? null;

		$fitting = true;
		foreach ([$from, $to] as $bound)
		{
			if ($bound !== null && !$isBound($bound))
			{
				$fitting = false;
				$error = self::conditionError(
					self::ERROR_INVALID_PARAMS,
					'a bound does not fit the operator',
					$condition,
					$ruleCode,
				);
				if (!$refuse($error))
				{
					return false;
				}
			}
		}

		if ($fitting && $from !== null && $to !== null && self::position($from) > self::position($to))
		{
			return $refuse(self::conditionError(
				self::ERROR_INVALID_PARAMS,
				'the range ends before it starts',
				$condition,
				$ruleCode,
			));
		}

		return true;
	}

	private static function fits(Operator $operator, FactType $type): bool
	{
		return match ($operator)
		{
			Operator::InSet => $type !== FactType::Date,
			Operator::Range => $type === FactType::Number,
			Operator::DateRange => $type === FactType::Date,
			Operator::Enumeration => $type === FactType::EnumValue,
		};
	}

	private static function isValueOf(FactType $type, mixed $value): bool
	{
		return match ($type)
		{
			FactType::Boolean => is_bool($value),
			FactType::Number => is_int($value) || is_float($value),
			FactType::Date => $value instanceof Date,
			FactType::EnumValue, FactType::StringList => is_string($value),
		};
	}

	private static function position(int|float|Date $bound): int|float
	{
		return $bound instanceof Date ? $bound->getTimestamp() : $bound;
	}

	private static function conditionError(string $code, string $problem, Condition $condition, string $ruleCode): Error
	{
		return new Error(
			'Rule "' . $ruleCode . '", fact "' . $condition->factCode . '": ' . $problem,
			$code,
			['rule' => $ruleCode, 'fact' => $condition->factCode],
		);
	}

	private static function hasOnlyGroupAlternatives(?Choice $choice): bool
	{
		if ($choice === null)
		{
			return true;
		}

		foreach ($choice->alternatives as $alternative)
		{
			if (!$alternative instanceof ConditionGroup)
			{
				return false;
			}
		}

		foreach ($choice->next as $nested)
		{
			if (!self::hasOnlyGroupAlternatives($nested))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return Condition[]
	 */
	private static function collectConditions(ConditionGroup $group): array
	{
		$conditions = [];
		foreach ($group->getItems() as $item)
		{
			array_push($conditions, ...($item instanceof ConditionGroup ? self::collectConditions($item) : [$item]));
		}

		return $conditions;
	}

	/**
	 * @return Condition[]
	 */
	private static function collectChoiceConditions(?Choice $choice): array
	{
		if ($choice === null)
		{
			return [];
		}

		$conditions = [];
		foreach ($choice->alternatives as $alternative)
		{
			array_push($conditions, ...self::collectConditions($alternative));
		}

		foreach ($choice->next as $nested)
		{
			array_push($conditions, ...self::collectChoiceConditions($nested));
		}

		return $conditions;
	}

	/**
	 * @template T of object
	 * @param class-string<T> $contract
	 * @return T[]
	 */
	private function build(mixed $classNames, string $contract, ContainerInterface $services): array
	{
		if (!is_array($classNames))
		{
			return [];
		}

		$built = [];
		foreach ($classNames as $className)
		{
			if (!is_string($className) || !is_a($className, $contract, true))
			{
				continue;
			}

			try
			{
				$built[] = $services->get($className);
			}
			catch (\Throwable $throwable)
			{
				$this->log->write(
					'Marketing selection: ' . $className . ' cannot be built - ' . SelectionLog::describe($throwable),
				);
			}
		}

		return $built;
	}

	private function turnAway(FactSource|RuleSet $definitions, string $problem, \Throwable $throwable): Error
	{
		$className = get_debug_type($definitions);
		$this->log->write(
			'Marketing selection: ' . $className . ' ' . $problem . ' - ' . SelectionLog::describe($throwable),
		);

		return new Error(
			$className . ' ' . $problem . ': ' . SelectionLog::shorten($throwable->getMessage()),
			self::ERROR_DEFINITION_FAILED,
			['class' => $className],
		);
	}
}
