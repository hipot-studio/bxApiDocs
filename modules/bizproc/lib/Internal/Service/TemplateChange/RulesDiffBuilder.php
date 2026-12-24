<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Activity\Enum\NodeBlockType;
use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeElementType;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeKind;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeOperation;
use Bitrix\Bizproc\Internal\AI\Agent\Generator\AgentConfig\ComplexActivityRules;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Main\Localization\Loc;

/**
 * The rules of a composite node told part by part: a card, a condition, an output, an action, a filter, a loop.
 * The settings of the actions are told by the settings of the block, this class only names their place.
 */
final class RulesDiffBuilder
{
	public const PLACE_SEPARATOR = ' › ';

	private const CONDITION_PREFIX = 'condition';
	private const LOOP_ATTRIBUTES = ['limit', 'interval', 'endAt', 'conditions'];
	private const ORDER_KEY_SUFFIX = '.order';

	/** @var array<string, ?string> */
	private static array $activityNames = [];

	private string $blockId = '';
	private ?string $blockTitle = null;
	private ?int $valueLengthLimit = null;
	private array $prevDocumentType = [];
	private array $nextDocumentType = [];
	/** @var TemplateChangeEntry[] */
	private array $entries = [];

	public function __construct(
		private readonly ConditionTextFormatter $conditions,
	) {}

	/**
	 * @param array $prevDocumentType document type the previous rules run on, see
	 *     {@see DocumentFieldSettings::hostDocumentType()}
	 * @return TemplateChangeEntry[] structure lines of the rules, the cards first
	 */
	public function diff(
		string $blockId,
		?string $blockTitle,
		mixed $prevRules,
		mixed $nextRules,
		?int $valueLengthLimit,
		array $prevDocumentType,
		array $nextDocumentType,
	): array
	{
		$prevRules = is_array($prevRules) ? $prevRules : [];
		$nextRules = is_array($nextRules) ? $nextRules : [];

		$this->blockId = $blockId;
		$this->blockTitle = $blockTitle;
		$this->valueLengthLimit = $valueLengthLimit;
		$this->prevDocumentType = $prevDocumentType;
		$this->nextDocumentType = $nextDocumentType;
		$this->entries = [];
		$isPortChanged = false;
		foreach (array_keys($nextRules + $prevRules) as $portId)
		{
			$prevPort = is_array($prevRules[$portId] ?? null) ? $prevRules[$portId] : [];
			$nextPort = is_array($nextRules[$portId] ?? null) ? $nextRules[$portId] : [];
			$this->diffCards(
				self::indexCards($prevPort['ruleCards'] ?? null),
				self::indexCards($nextPort['ruleCards'] ?? null),
			);
			unset($prevPort['ruleCards'], $nextPort['ruleCards']);
			$isPortChanged = $isPortChanged || !TemplateChangeDiffBuilder::isSameValue($prevPort, $nextPort);
		}

		if ($isPortChanged)
		{
			$this->add(
				TemplateChangeElementType::Rules,
				TemplateChangeKind::Updated,
				ComplexActivityRules::PROPERTY,
				null,
			);
		}

		return $this->entries;
	}

	/**
	 * Where a setting of an action of the rules lives, by the prefix of its key in the settings of the block. The
	 * place is told only when the setting alone cannot tell it: the rules run several actions, or the action has
	 * no title of its own.
	 *
	 * @return array<string, array{label: ?string, path: list<array{type: string, id: ?string, title: ?string}>}>
	 */
	public static function settingPlaces(mixed $rules): array
	{
		$actionsCount = iterator_count(ComplexActivityRules::actionExpressions($rules));

		$places = [];
		$index = 0;
		foreach (is_array($rules) ? $rules : [] as $portRule)
		{
			$cards = is_array($portRule) ? ($portRule['ruleCards'] ?? null) : null;
			foreach (is_array($cards) ? array_values($cards) : [] as $cardIndex => $card)
			{
				$card = is_array($card) ? $card : [];
				$cardLabel = self::cardLabel($card, $cardIndex);
				$actions = self::settingActivities($card);
				$labelsCount = array_count_values(array_filter(array_map(
					static fn(array $action): ?string => $action['isAction']
						? self::actionLabel($action['activity'])
						: null
					,
					$actions,
				)));
				$sameLabels = [];
				foreach ($actions as ['isAction' => $isAction, 'activity' => $activity])
				{
					$index++;
					$name = $activity['Name'] ?? null;
					$prefix = (is_string($name) ? $name : (string)$index) . '.';
					if (!$isAction)
					{
						$places[$prefix] = ['label' => null, 'path' => []];

						continue;
					}

					$actionLabel = self::actionLabel($activity);
					if ($actionLabel !== null && $labelsCount[$actionLabel] > 1)
					{
						$sameLabels[$actionLabel] = ($sameLabels[$actionLabel] ?? 0) + 1;
						$actionLabel .= ' (' . $sameLabels[$actionLabel] . ')';
					}
					$isAmbiguous = $actionsCount > 1 || self::readTitle($activity) === null;
					$places[$prefix] = [
						'label' => $isAmbiguous && $actionLabel !== null
							? $cardLabel . self::PLACE_SEPARATOR . $actionLabel
							: null,
						'path' => [
							self::cardStep(self::readId($card), $cardLabel),
							[
								'type' => TemplateChangeElementType::Action->value,
								'id' => is_string($name) ? $name : null,
								'title' => $actionLabel,
							],
						],
					];
				}
			}
		}

		return $places;
	}

	/**
	 * The activities of a card in the order {@see ComplexActivityRules::settingExpressions()} gives them.
	 *
	 * @return list<array{isAction: bool, activity: array}>
	 */
	private static function settingActivities(array $card): array
	{
		$activities = [];
		foreach (ComplexActivityRules::settingExpressionPaths([['ruleCards' => [$card]]]) as $path)
		{
			$construction = $card['constructions'][$path[4]];
			$activities[] = [
				'isAction' => $construction['type'] === NodeBlockType::ACTION->value,
				'activity' => is_array($construction['expression']['activityData'] ?? null)
					? $construction['expression']['activityData']
					: [],
			];
		}

		return $activities;
	}

	/**
	 * @return list<string> ports the outputs of the rules give the block
	 */
	public static function outputPortIds(mixed $rules): array
	{
		$ids = [];
		foreach (ComplexActivityRules::outputExpressions($rules) as $expression)
		{
			$portId = $expression['portId'] ?? null;
			if (is_scalar($portId))
			{
				$ids[] = (string)$portId;
			}
		}

		return $ids;
	}

	public static function activityName(mixed $type): ?string
	{
		if (!is_string($type) || $type === '')
		{
			return null;
		}

		if (!array_key_exists($type, self::$activityNames))
		{
			try
			{
				$name = Container::instance()->getActivitySearcherService()->searchByCode($type)?->getName();
			}
			catch (\Throwable)
			{
				$name = null;
			}
			self::$activityNames[$type] = \CBPHelper::isEmptyValue($name) ? null : $name;
		}

		return self::$activityNames[$type];
	}

	private function diffCards(array $prevCards, array $nextCards): void
	{
		foreach (array_diff_key($nextCards, $prevCards) as $key => $card)
		{
			$this->addCardLine(TemplateChangeKind::Added, (string)$key, $card['label'], null, $card['label']);
		}
		foreach (array_diff_key($prevCards, $nextCards) as $key => $card)
		{
			$this->addCardLine(TemplateChangeKind::Removed, (string)$key, $card['label'], $card['label']);
		}

		$commonKeys = array_keys(array_intersect_key($nextCards, $prevCards));
		$keptInPlace = array_flip(self::longestCommonOrder(
			array_values(array_intersect(array_keys($prevCards), $commonKeys)),
			array_values(array_intersect(array_keys($nextCards), $commonKeys)),
		));
		foreach ($commonKeys as $key)
		{
			$prevCard = $prevCards[$key];
			$nextCard = $nextCards[$key];
			if (!isset($keptInPlace[$key]))
			{
				$this->add(
					TemplateChangeElementType::Card,
					TemplateChangeKind::Moved,
					$key . self::ORDER_KEY_SUFFIX,
					$nextCard['label'],
					[self::cardStep((string)$key, $nextCard['label'])],
				);
			}
			$this->diffCard((string)$key, $prevCard, $nextCard);
		}
	}

	private function diffCard(string $key, array $prevCard, array $nextCard): void
	{
		$prevData = $prevCard['data'];
		$nextData = $nextCard['data'];

		if (!TemplateChangeDiffBuilder::isSameValue($prevData['groupTitle'] ?? null, $nextData['groupTitle'] ?? null))
		{
			$this->addCardLine(
				TemplateChangeKind::Updated,
				$key,
				$nextCard['label'],
				$prevCard['label'],
				$nextCard['label'],
				TemplateChangeOperation::Renamed,
			);
		}

		$ownKeys = array_flip(['id', 'groupTitle', 'constructions']);
		if (!TemplateChangeDiffBuilder::isSameValue(
			array_diff_key($prevData, $ownKeys),
			array_diff_key($nextData, $ownKeys),
		))
		{
			$this->addCardLine(TemplateChangeKind::Updated, $key, $nextCard['label']);
		}

		$cardPath = [self::cardStep($key, $nextCard['label'])];
		$prevConstructions = self::indexConstructions($prevData['constructions'] ?? null);
		$nextConstructions = self::indexConstructions($nextData['constructions'] ?? null);
		$keptInPlace = array_flip(self::longestCommonOrder(
			array_keys(array_intersect_key($prevConstructions, $nextConstructions)),
			array_keys(array_intersect_key($nextConstructions, $prevConstructions)),
		));
		foreach (array_keys($nextConstructions + $prevConstructions) as $constructionKey)
		{
			if (
				isset($prevConstructions[$constructionKey], $nextConstructions[$constructionKey])
				&& !isset($keptInPlace[$constructionKey])
			)
			{
				$this->addConstructionMovedLine(
					(string)$constructionKey,
					$nextCard['label'],
					$cardPath,
					$nextConstructions[$constructionKey],
				);
			}
			$this->diffConstruction(
				(string)$constructionKey,
				$nextCard['label'],
				$cardPath,
				$prevConstructions[$constructionKey] ?? null,
				$nextConstructions[$constructionKey] ?? null,
			);
		}
	}

	private function addConstructionMovedLine(
		string $key,
		string $cardLabel,
		array $cardPath,
		array $construction,
	): void
	{
		$elementType = self::elementTypeOf((string)($construction['type'] ?? ''));
		$partTitle = self::partTitle($elementType);
		$label = match ($elementType)
		{
			TemplateChangeElementType::Action, TemplateChangeElementType::Output
				=> $this->constructionValue($construction),
			default => null,
		};

		$this->add(
			$elementType,
			TemplateChangeKind::Moved,
			$key . self::ORDER_KEY_SUFFIX,
			$partTitle === null ? $cardLabel : $cardLabel . self::PLACE_SEPARATOR . $partTitle,
			[...$cardPath, ['type' => $elementType->value, 'id' => $key, 'title' => $label]],
		);
	}

	private function diffConstruction(
		string $key,
		string $cardLabel,
		array $cardPath,
		?array $prev,
		?array $next,
	): void
	{
		$construction = $next ?? $prev;
		$type = (string)($construction['type'] ?? '');
		$elementType = self::elementTypeOf($type);
		$partTitle = self::partTitle($elementType);
		$title = $partTitle === null ? $cardLabel : $cardLabel . self::PLACE_SEPARATOR . $partTitle;

		if ($prev === null || $next === null)
		{
			$value = $this->constructionValue($construction, isPrevious: $next === null);
			$this->add(
				$elementType,
				$prev === null ? TemplateChangeKind::Added : TemplateChangeKind::Removed,
				$key,
				$title,
				$cardPath,
				$prev === null ? null : $value,
				$prev === null ? $value : null,
			);

			return;
		}

		if (TemplateChangeDiffBuilder::isSameValue($prev, $next))
		{
			return;
		}

		$prevExpression = is_array($prev['expression'] ?? null) ? $prev['expression'] : [];
		$nextExpression = is_array($next['expression'] ?? null) ? $next['expression'] : [];

		match ($elementType)
		{
			TemplateChangeElementType::Action
				=> $this->diffAction($key, $title, $cardPath, $prevExpression, $nextExpression),
			TemplateChangeElementType::Output
				=> $this->diffOutput($key, $title, $cardPath, $prev, $next),
			TemplateChangeElementType::Loop
				=> $this->diffLoop($key, $cardLabel, $cardPath, $prevExpression, $nextExpression),
			TemplateChangeElementType::BaseSettings
				=> $this->diffBaseSettings($key, $title, $cardPath, $prevExpression, $nextExpression),
			default => $this->add(
				$elementType,
				TemplateChangeKind::Updated,
				$key,
				$title,
				$cardPath,
				$this->constructionValue($prev, isPrevious: true),
				$this->constructionValue($next),
			),
		};
	}

	private function diffAction(
		string $key,
		string $title,
		array $path,
		array $prev,
		array $next,
	): void
	{
		$prevActivity = is_array($prev['activityData'] ?? null) ? $prev['activityData'] : [];
		$nextActivity = is_array($next['activityData'] ?? null) ? $next['activityData'] : [];

		$prevTitle = self::readTitle($prevActivity);
		$nextTitle = self::readTitle($nextActivity);
		if (!TemplateChangeDiffBuilder::isSameValue($prevTitle, $nextTitle))
		{
			$this->add(
				TemplateChangeElementType::Action,
				TemplateChangeKind::Updated,
				$key,
				$title,
				$path,
				self::actionLabel($prevActivity),
				self::actionLabel($nextActivity),
				TemplateChangeOperation::Renamed,
			);
		}

		if (!TemplateChangeDiffBuilder::isSameValue($prevActivity['Type'] ?? null, $nextActivity['Type'] ?? null))
		{
			$this->add(
				TemplateChangeElementType::Action,
				TemplateChangeKind::Updated,
				$key,
				$title,
				$path,
				self::activityName($prevActivity['Type'] ?? null),
				self::activityName($nextActivity['Type'] ?? null),
			);

			return;
		}

		unset($prevActivity['Properties'], $nextActivity['Properties']);
		unset($prev['activityData'], $next['activityData']);
		if (!TemplateChangeDiffBuilder::isSameValue([$prev, $prevActivity], [$next, $nextActivity]))
		{
			$this->add(TemplateChangeElementType::Action, TemplateChangeKind::Updated, $key, $title, $path);
		}
	}

	private function diffOutput(
		string $key,
		string $title,
		array $path,
		array $prev,
		array $next,
	): void
	{
		$prevTitle = $this->constructionValue($prev, isPrevious: true);
		$nextTitle = $this->constructionValue($next);
		$isRenamed = !TemplateChangeDiffBuilder::isSameValue($prevTitle, $nextTitle);
		unset($prev['expression']['title'], $next['expression']['title']);
		$isRestChanged = !TemplateChangeDiffBuilder::isSameValue($prev, $next);

		$this->add(
			TemplateChangeElementType::Output,
			TemplateChangeKind::Updated,
			$key,
			$title,
			$path,
			$prevTitle,
			$nextTitle,
			$isRenamed && !$isRestChanged ? TemplateChangeOperation::Renamed : null,
		);
	}

	private function diffLoop(
		string $key,
		string $cardLabel,
		array $path,
		array $prev,
		array $next,
	): void
	{
		$loopTitle = $cardLabel . self::PLACE_SEPARATOR . self::partTitle(TemplateChangeElementType::Loop);
		foreach (self::LOOP_ATTRIBUTES as $attribute)
		{
			if (!TemplateChangeDiffBuilder::isSameValue($prev[$attribute] ?? null, $next[$attribute] ?? null))
			{
				$this->add(
					TemplateChangeElementType::Loop,
					TemplateChangeKind::Updated,
					$key . '.' . $attribute,
					$loopTitle . self::PLACE_SEPARATOR . self::loopAttributeTitle($attribute),
					$path,
					$this->loopValue($attribute, $prev[$attribute] ?? null, isPrevious: true),
					$this->loopValue($attribute, $next[$attribute] ?? null),
				);
			}
			unset($prev[$attribute], $next[$attribute]);
		}

		if (!TemplateChangeDiffBuilder::isSameValue($prev, $next))
		{
			$this->add(TemplateChangeElementType::Loop, TemplateChangeKind::Updated, $key, $loopTitle, $path);
		}
	}

	private function diffBaseSettings(
		string $key,
		string $title,
		array $path,
		array $prev,
		array $next,
	): void
	{
		$prevAction = $prev['actionId'] ?? null;
		$nextAction = $next['actionId'] ?? null;
		$isAction = !\CBPHelper::isEmptyValue($prevAction) && !\CBPHelper::isEmptyValue($nextAction);
		if ($isAction && $prevAction === $nextAction)
		{
			return;
		}

		$this->add(
			TemplateChangeElementType::BaseSettings,
			TemplateChangeKind::Updated,
			$key,
			$title,
			$path,
			self::activityName($prevAction),
			self::activityName($nextAction),
		);
	}

	private function addCardLine(
		TemplateChangeKind $kind,
		string $key,
		string $label,
		?string $oldValue = null,
		?string $newValue = null,
		?TemplateChangeOperation $operation = null,
	): void
	{
		$this->add(
			TemplateChangeElementType::Card,
			$kind,
			$key,
			$label,
			[self::cardStep($key, $label)],
			$oldValue,
			$newValue,
			$operation,
		);
	}

	private static function cardStep(?string $id, string $label): array
	{
		return ['type' => TemplateChangeElementType::Card->value, 'id' => $id, 'title' => $label];
	}

	private function add(
		TemplateChangeElementType $elementType,
		TemplateChangeKind $kind,
		string $key,
		?string $title,
		array $path = [],
		?string $oldValue = null,
		?string $newValue = null,
		?TemplateChangeOperation $operation = null,
	): void
	{
		$this->entries[] = new TemplateChangeEntry(
			$elementType,
			$this->blockId,
			$this->blockTitle,
			$kind,
			$oldValue,
			$newValue,
			$title,
			$key,
			valueLengthLimit: $this->valueLengthLimit,
			path: $path,
			operation: $operation,
		);
	}

	private function constructionValue(array $construction, bool $isPrevious = false): ?string
	{
		$expression = is_array($construction['expression'] ?? null) ? $construction['expression'] : [];
		$conditions = $isPrevious ? $this->conditions->previous() : $this->conditions;
		$documentType = $isPrevious ? $this->prevDocumentType : $this->nextDocumentType;

		return match (self::elementTypeOf((string)($construction['type'] ?? '')))
		{
			TemplateChangeElementType::Action => self::actionLabel($expression['activityData'] ?? null),
			TemplateChangeElementType::Output => self::readString($expression, 'title'),
			TemplateChangeElementType::Condition => $conditions->format($construction, $documentType),
			TemplateChangeElementType::Filter => $conditions->format($expression, $documentType),
			TemplateChangeElementType::BaseSettings => self::activityName($expression['actionId'] ?? null),
			default => null,
		};
	}

	private function loopValue(string $attribute, mixed $value, bool $isPrevious = false): ?string
	{
		if ($attribute === 'conditions')
		{
			return $isPrevious
				? $this->conditions->previous()->format($value, $this->prevDocumentType)
				: $this->conditions->format($value, $this->nextDocumentType)
			;
		}

		if (is_array($value))
		{
			$parts = array_filter(
				[$value['value'] ?? null, $value['unit'] ?? null],
				static fn(mixed $part): bool => is_scalar($part) && !\CBPHelper::isEmptyValue($part),
			);

			return $parts === [] ? null : implode(' ', $parts);
		}

		return is_scalar($value) && !\CBPHelper::isEmptyValue($value) ? (string)$value : null;
	}

	private static function loopAttributeTitle(string $attribute): string
	{
		return Loc::getMessage('BIZPROC_TEMPLATE_CHANGE_RULES_LOOP_' . mb_strtoupper($attribute)) ?? $attribute;
	}

	private static function elementTypeOf(string $constructionType): TemplateChangeElementType
	{
		if (str_starts_with($constructionType, self::CONDITION_PREFIX))
		{
			return TemplateChangeElementType::Condition;
		}

		return match (NodeBlockType::tryFrom($constructionType))
		{
			NodeBlockType::ACTION => TemplateChangeElementType::Action,
			NodeBlockType::OUTPUT => TemplateChangeElementType::Output,
			NodeBlockType::FILTER => TemplateChangeElementType::Filter,
			NodeBlockType::LOOP => TemplateChangeElementType::Loop,
			NodeBlockType::BASE_SETTINGS => TemplateChangeElementType::BaseSettings,
			NodeBlockType::RELATIONS => TemplateChangeElementType::Relations,
			default => TemplateChangeElementType::Rules,
		};
	}

	/**
	 * @return string|null null for the rules: the path of the line names them
	 */
	public static function partTitle(TemplateChangeElementType $elementType): ?string
	{
		if ($elementType === TemplateChangeElementType::Rules)
		{
			return null;
		}

		return Loc::getMessage('BIZPROC_TEMPLATE_CHANGE_RULES_PART_' . mb_strtoupper($elementType->value))
			?? $elementType->value;
	}

	/**
	 * @return array<string, array{label: string, data: array}> cards of a port by id, by place when it has none
	 */
	private static function indexCards(mixed $cards): array
	{
		$indexed = [];
		foreach (is_array($cards) ? array_values($cards) : [] as $index => $card)
		{
			$card = is_array($card) ? $card : [];
			$key = self::readId($card) ?? ('#' . $index);
			$indexed[$key] = ['label' => self::cardLabel($card, $index), 'data' => $card];
		}

		return $indexed;
	}

	/**
	 * @return array<string, array> constructions of a card by id, by what they hold when they have none
	 */
	private static function indexConstructions(mixed $constructions): array
	{
		$indexed = [];
		$ordinals = [];
		foreach (is_array($constructions) ? $constructions : [] as $construction)
		{
			if (!is_array($construction))
			{
				continue;
			}

			$type = (string)($construction['type'] ?? '');
			$key = self::readId($construction);
			if ($key === null)
			{
				$ordinals[$type] = ($ordinals[$type] ?? 0) + 1;
				$name = $construction['expression']['activityData']['Name'] ?? null;
				$portId = $construction['expression']['portId'] ?? null;
				$key = match (true)
				{
					is_string($name) => $type . ':' . $name,
					$type === NodeBlockType::OUTPUT->value && is_scalar($portId) => $type . ':' . $portId,
					default => $type . ':#' . $ordinals[$type],
				};
			}
			$indexed[$key] = $construction;
		}

		return $indexed;
	}

	/**
	 * @return list<int|string> the longest sequence of keys both orders keep: the elements outside it moved
	 */
	public static function longestCommonOrder(array $prev, array $next): array
	{
		$prevCount = count($prev);
		$nextCount = count($next);
		$lengths = array_fill(0, $prevCount + 1, array_fill(0, $nextCount + 1, 0));
		for ($i = $prevCount - 1; $i >= 0; $i--)
		{
			for ($j = $nextCount - 1; $j >= 0; $j--)
			{
				$lengths[$i][$j] = $prev[$i] === $next[$j]
					? $lengths[$i + 1][$j + 1] + 1
					: max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
			}
		}

		$common = [];
		for ($i = 0, $j = 0; $i < $prevCount && $j < $nextCount;)
		{
			if ($prev[$i] === $next[$j])
			{
				$common[] = $prev[$i];
				$i++;
				$j++;
			}
			elseif ($lengths[$i + 1][$j] >= $lengths[$i][$j + 1])
			{
				$i++;
			}
			else
			{
				$j++;
			}
		}

		return $common;
	}

	public static function cardLabel(mixed $card, int $index): string
	{
		$groupTitle = is_array($card) ? self::readString($card, 'groupTitle') : null;
		if ($groupTitle !== null)
		{
			return $groupTitle;
		}

		$number = (string)($index + 1);

		return Loc::getMessage('BIZPROC_TEMPLATE_CHANGE_RULES_CARD', ['#NUM#' => $number]) ?? $number;
	}

	private static function actionLabel(mixed $activity): ?string
	{
		if (!is_array($activity))
		{
			return null;
		}

		return self::readTitle($activity) ?? self::activityName($activity['Type'] ?? null);
	}

	private static function readTitle(array $activity): ?string
	{
		$properties = is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [];

		return self::readString($properties, 'Title');
	}

	private static function readId(array $item): ?string
	{
		return self::readString($item, 'id');
	}

	private static function readString(array $source, string $key): ?string
	{
		$value = $source[$key] ?? null;

		return is_scalar($value) && !\CBPHelper::isEmptyValue($value) ? (string)$value : null;
	}
}
