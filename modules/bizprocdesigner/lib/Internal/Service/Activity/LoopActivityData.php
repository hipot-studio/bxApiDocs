<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

use Bitrix\Bizproc\Activity\ReturnPropertiesResolver;
use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\Public\Service\Activity\ActivityNameGeneratorService;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\PortRuleDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\LoopExpressionDto;

/**
 * The activity data a loop construction carries: the name of its activity, the one `{=<Name>:Iteration}`
 * refers to, and the return properties of that activity. Kept by the construction across saves, so the name
 * is replaced only when it cannot be used - it is empty, cannot stand in an expression or is taken.
 */
final class LoopActivityData
{
	public const ACTIVITY_TYPE = 'NodeLoopActivity';

	private const CONTENT_BLOCK_KEY = 'ContentBlock';
	private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*$/D';

	/** Objects of an expression: an activity named so would be shadowed by them. */
	private const RESERVED_NAMES = [
		'document',
		'template',
		'variable',
		'constant',
		'globalconst',
		'globalvar',
		'workflow',
		'user',
		'system',
	];

	/** @var array<string, true> Lower-cased names taken so far. */
	private array $occupiedNames = [];

	/**
	 * @param iterable<PortRuleDto> $portRuleDtoDictionaries Rules whose activity names are taken; the name of a
	 *     loop is taken by the first loop that claims it.
	 * @param list<string> $occupiedNames Names taken outside the rules, the name of the host node among them.
	 */
	public function __construct(
		private readonly ActivityNameGeneratorService $nameGenerator,
		iterable $portRuleDtoDictionaries,
		array $occupiedNames = [],
	)
	{
		foreach ($occupiedNames as $name)
		{
			$this->occupy($name);
		}

		foreach ($portRuleDtoDictionaries as $portRuleDto)
		{
			if (!$portRuleDto instanceof PortRuleDto)
			{
				continue;
			}

			foreach ($portRuleDto->rules as $rule)
			{
				foreach ($rule->constructions as $construction)
				{
					$expression = $construction->expression;
					if ($expression instanceof LoopExpressionDto || !property_exists($expression, 'activityData'))
					{
						continue;
					}

					$activityData = $expression->activityData;
					if (is_array($activityData) && is_string($activityData['Name'] ?? null))
					{
						$this->occupy($activityData['Name']);
					}
				}
			}
		}
	}

	/**
	 * Writes the name and the return properties into the activity data of the construction. Nothing else the
	 * client sent is kept: the loop activity is built of the fields of the expression, and its line on the
	 * canvas is recalculated on every save. A literal end date is pinned to the offset of its author, as a datetime
	 * field of a process is, so a save by a user of another time zone does not move the end of the loop.
	 *
	 * @return array The activity data written.
	 */
	public function normalize(LoopExpressionDto $expression): array
	{
		$endAt = self::resolveEndAtDate($expression->endAt);
		if ($endAt !== null)
		{
			$expression->endAt = $endAt->serialize();
		}

		$activityData = $expression->activityData ?? [];

		$name = $activityData['Name'] ?? null;
		if (!is_string($name) || !$this->isUsableName($name))
		{
			do
			{
				$name = $this->nameGenerator->generate();
			}
			while (!$this->isUsableName($name));
		}
		$this->occupy($name);

		$expression->activityData = [
			'Name' => $name,
			'Type' => self::ACTIVITY_TYPE,
			'ReturnProperties' => self::resolveReturnProperties(),
		];
		if (is_array($activityData[self::CONTENT_BLOCK_KEY] ?? null))
		{
			$expression->activityData[self::CONTENT_BLOCK_KEY] = $activityData[self::CONTENT_BLOCK_KEY];
		}

		return $expression->activityData;
	}

	/**
	 * Writes the activity data and the end date of every loop of the normalised rules into the stored copy of those
	 * rules: a loop renamed by {@see self::normalize()} is read back from the stored rules under the name its child
	 * got, and its end date with the offset it was pinned to.
	 *
	 * @param array $rules Stored rules of the node: containers of rule cards keyed as in the dictionary.
	 * @param array<string, PortRuleDto> $portRuleDtoDictionary The same rules, normalised.
	 */
	public static function writeIntoRules(array $rules, array $portRuleDtoDictionary): array
	{
		foreach ($portRuleDtoDictionary as $containerKey => $portRuleDto)
		{
			$ruleCardKeys = array_keys($rules[$containerKey]['ruleCards'] ?? []);
			foreach ($portRuleDto->rules as $ruleIndex => $rule)
			{
				$ruleCardKey = $ruleCardKeys[$ruleIndex] ?? null;
				if ($ruleCardKey === null)
				{
					continue;
				}

				$ruleCard = &$rules[$containerKey]['ruleCards'][$ruleCardKey];
				$constructionKeys = array_keys($ruleCard['constructions'] ?? []);
				foreach ($rule->constructions as $constructionIndex => $construction)
				{
					$constructionKey = $constructionKeys[$constructionIndex] ?? null;
					if ($constructionKey !== null && $construction->expression instanceof LoopExpressionDto)
					{
						$storedExpression = &$ruleCard['constructions'][$constructionKey]['expression'];
						$storedExpression['activityData'] = $construction->expression->activityData;
						$storedExpression['endAt'] = $construction->expression->endAt;
						unset($storedExpression);
					}
				}
				unset($ruleCard);
			}
		}

		return $rules;
	}

	/**
	 * The date a literal end date stands for. The editor writes the wall-clock time of its user, so the literal
	 * gets the offset of the current user, as a date typed into a datetime field of a process does; a literal
	 * that carries its offset already keeps it. Null for an expression and for a text that is not a date - the
	 * date of a literal with an offset is checked as strictly as one without it, not rolled over.
	 */
	public static function resolveEndAtDate(?string $endAt): ?Value\DateTime
	{
		$endAt = trim((string)$endAt);
		if ($endAt === '' || \CBPActivity::isExpression($endAt))
		{
			return null;
		}

		if (preg_match(Value\DateTime::SERIALIZED_PATTERN, $endAt, $matches))
		{
			if ((int)\CBPHelper::makeTimestamp(trim($matches[1])) <= 0)
			{
				return null;
			}

			$date = new Value\DateTime($endAt);

			return $date->getTimestamp() ? $date : null;
		}

		$wallClock = (int)\CBPHelper::makeTimestamp($endAt);
		if ($wallClock <= 0)
		{
			return null;
		}

		$offset = (int)\CTimeZone::GetOffset();

		return new Value\DateTime($wallClock - $offset, $offset);
	}

	public static function resolveReturnProperties(): array
	{
		return ReturnPropertiesResolver::resolve(self::ACTIVITY_TYPE);
	}

	private function isUsableName(string $name): bool
	{
		return preg_match(self::NAME_PATTERN, $name) === 1
			&& !in_array(mb_strtolower($name), self::RESERVED_NAMES, true)
			&& !isset($this->occupiedNames[mb_strtolower($name)])
		;
	}

	private function occupy(string $name): void
	{
		if ($name !== '')
		{
			$this->occupiedNames[mb_strtolower($name)] = true;
		}
	}
}
