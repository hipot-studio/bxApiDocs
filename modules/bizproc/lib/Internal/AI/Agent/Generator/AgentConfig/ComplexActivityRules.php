<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AI\Agent\Generator\AgentConfig;

use Bitrix\Bizproc\Activity\Enum\NodeBlockType;

/**
 * The 'Rules' of a complex wrapper as a step writes them out: a map 'port id => rule of that port', a port
 * rule carrying its cards, a card carrying its constructions, and the construction that runs an activity
 * carrying that whole activity in its expression. A step states them verbatim and the build writes them into
 * the template verbatim, so the shape is the one the designer wrote and not one of the format.
 *
 * Two sides of the generator ask questions about that shape: the parse asks which node names the document
 * states ({@see StepConfig::declaredNodeIds()}), the build asks which activities the wrapper runs and how its
 * output ports are titled (TemplateBuilder). The shape is known here alone, so the two cannot answer one
 * question differently - the reason the keys of an activity the format states otherwise live in one constant
 * too ({@see StepConfig::ACTIVITY_KEYS_EXPRESSED_OTHERWISE}).
 */
final class ComplexActivityRules
{
	/** The property carrying the rules, both in the body of a step and in the built node. */
	public const PROPERTY = 'Rules';

	/** The construction that runs an activity: its expression carries the activity itself. */
	private const ACTION_CONSTRUCTION = 'action';

	/** The construction that states an output port of the wrapper: its expression carries the port and its title. */
	private const OUTPUT_CONSTRUCTION = 'output';

	/**
	 * @return \Generator<array<string, mixed>> expression of every action construction, in the order the rules
	 *                                         write them down
	 */
	public static function actionExpressions(mixed $rules): \Generator
	{
		yield from self::expressions($rules, self::isAction(...));
	}

	/**
	 * @return \Generator<array<string, mixed>> expression of every output construction, in the order the rules
	 *                                         write them down
	 */
	public static function outputExpressions(mixed $rules): \Generator
	{
		yield from self::expressions($rules, self::isOutput(...));
	}

	/**
	 * The activities a person sets up in the window of a wrapper: the actions, and the base settings that run
	 * an action of their own. Base settings without an action are already properties of the wrapper itself.
	 *
	 * @return \Generator<array<string, mixed>> expression of every such construction, in the order the rules
	 *                                         write them down
	 */
	public static function settingExpressions(mixed $rules): \Generator
	{
		yield from self::expressions($rules, self::isSetting(...));
	}

	/**
	 * Every node name the rules state, however deep: the activity of each action construction, the activities
	 * written inside it, and the same again for the rules of an activity that is a wrapper of its own.
	 *
	 * These are names of the document like an '_id' of a step: the build copies such an activity into the
	 * 'Children' of the wrapper and it becomes an activity of the template. A wrapper writing its rules out
	 * states no '_inner_id' - the rules name the activity instead - so this is the only place the name stands in.
	 *
	 * @return list<string>
	 */
	public static function statedActivityNames(mixed $rules): array
	{
		$names = [];

		foreach (self::actionExpressions($rules) as $expression)
		{
			$activityData = $expression['activityData'] ?? null;
			if (!is_array($activityData))
			{
				continue;
			}

			foreach (self::activitiesWrittenBy($activityData) as $activity)
			{
				$name = self::nameOf($activity);
				if ($name !== null)
				{
					$names[] = $name;
				}

				array_push($names, ...self::statedActivityNames(self::rulesOf($activity)));
			}
		}

		return $names;
	}

	/**
	 * The names an activity written out verbatim brings into the template: its own and the ones of the
	 * activities written inside it. The build copies the activity into the wrapper as it stands, so each of
	 * them is an activity of the built template and claims its name there.
	 *
	 * Fewer names than {@see self::statedActivityNames()} on purpose: a name the rules of that activity state
	 * becomes an activity only where those rules are built into 'Children', and a copy is written and not built.
	 *
	 * @param array<string, mixed> $activityData
	 *
	 * @return list<string>
	 */
	public static function activityNamesWrittenBy(array $activityData): array
	{
		$names = [];

		foreach (self::activitiesWrittenBy($activityData) as $activity)
		{
			$name = self::nameOf($activity);
			if ($name !== null)
			{
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * @return \Generator<array<string, mixed>> the activity itself and every activity written inside it
	 */
	private static function activitiesWrittenBy(array $activityData): \Generator
	{
		yield $activityData;

		foreach ($activityData['Children'] ?? [] as $inner)
		{
			if (is_array($inner))
			{
				yield from self::activitiesWrittenBy($inner);
			}
		}
	}

	/** @return \Generator<list<int|string>> relative path of each action expression */
	public static function actionExpressionPaths(mixed $rules): \Generator
	{
		yield from self::expressionPaths($rules, self::isAction(...));
	}

	/** @return \Generator<list<int|string>> relative path of each expression of {@see self::settingExpressions()} */
	public static function settingExpressionPaths(mixed $rules): \Generator
	{
		yield from self::expressionPaths($rules, self::isSetting(...));
	}

	private static function isAction(string $constructionType, array $expression): bool
	{
		return $constructionType === self::ACTION_CONSTRUCTION;
	}

	private static function isOutput(string $constructionType, array $expression): bool
	{
		return $constructionType === self::OUTPUT_CONSTRUCTION;
	}

	private static function isSetting(string $constructionType, array $expression): bool
	{
		if ($constructionType === self::ACTION_CONSTRUCTION)
		{
			return true;
		}

		return $constructionType === NodeBlockType::BASE_SETTINGS->value
			&& !\CBPHelper::isEmptyValue($expression['actionId'] ?? null)
			&& is_array($expression['activityData'] ?? null);
	}

	/** @param callable(string, array): bool $accepts */
	private static function expressions(mixed $rules, callable $accepts): \Generator
	{
		foreach (self::expressionPaths($rules, $accepts) as $path)
		{
			$value = $rules;
			foreach ($path as $key)
			{
				$value = $value[$key];
			}

			yield $value;
		}
	}

	/** @param callable(string, array): bool $accepts */
	private static function expressionPaths(mixed $rules, callable $accepts): \Generator
	{
		foreach (is_array($rules) ? $rules : [] as $portId => $portRule)
		{
			$cards = is_array($portRule) ? ($portRule['ruleCards'] ?? null) : null;
			foreach (is_array($cards) ? $cards : [] as $cardIndex => $card)
			{
				$constructions = is_array($card) ? ($card['constructions'] ?? null) : null;
				foreach (is_array($constructions) ? $constructions : [] as $constructionIndex => $construction)
				{
					if (is_array($construction)
						&& is_string($construction['type'] ?? null)
						&& is_array($construction['expression'] ?? null)
						&& $accepts($construction['type'], $construction['expression']))
					{
						yield [$portId, 'ruleCards', $cardIndex, 'constructions', $constructionIndex, 'expression'];
					}
				}
			}
		}
	}

	/** @param array<string, mixed> $activityData */
	private static function nameOf(array $activityData): ?string
	{
		$name = $activityData['Name'] ?? null;

		return is_string($name) && $name !== '' ? $name : null;
	}

	/** @param array<string, mixed> $activityData */
	private static function rulesOf(array $activityData): mixed
	{
		$properties = $activityData['Properties'] ?? null;

		return is_array($properties) ? ($properties[self::PROPERTY] ?? null) : null;
	}
}
