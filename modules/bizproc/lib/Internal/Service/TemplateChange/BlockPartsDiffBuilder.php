<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeElementType;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeKind;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeOperation;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Main\Localization\Loc;

/**
 * The parts of a block outside its settings and its rules: the conditions, filter and relations of a node,
 * its ports, the attributes of a frame, the lanes of a pool, the actions of a unified panel. Whatever else
 * differs is named by the part it belongs to, never told as the settings in general.
 */
final class BlockPartsDiffBuilder
{
	private const NODE = 'Node';
	private const PORTS = 'ports';
	private const NODE_FIELDS = 'node';
	private const LANES = 'poolLanes';
	private const LANE_HEIGHT_KEY_SUFFIX = '.height';
	private const LANE_ORDER_KEY_SUFFIX = '.order';
	private const RELATIONS = 'Relations';
	private const RULE_CARDS = 'ruleCards';
	private const FRAME_ATTRIBUTES = [
		'frameContent',
		'frameContentFiles',
		'frameColorName',
		'frameTextAlign',
		'frameSeparatorPosition',
	];
	private const HANDLED_BLOCK_KEYS = [
		NodesToTemplate::ELEMENT_PROPERTIES,
		self::NODE,
		NodesToTemplate::ELEMENT_CHILDREN,
	];

	private string $blockId = '';
	private ?string $blockTitle = null;
	private ?int $valueLengthLimit = null;
	private array $prevDocumentType = [];
	private array $nextDocumentType = [];
	/** @var TemplateChangeEntry[] */
	private array $entries = [];

	public function __construct(
		private readonly ConditionTextFormatter $conditions,
		private readonly HistoryValueFormatter $values,
	) {}

	/**
	 * @param array $prevBlock block without its title, comment, place, activation and rules
	 * @param list<string> $rulesPortIds ports the rules tell about as their outputs
	 * @param array $prevDocumentType document type the previous block runs on, see
	 *     {@see DocumentFieldSettings::hostDocumentType()}
	 * @return TemplateChangeEntry[]
	 */
	public function diff(
		string $blockId,
		?string $blockTitle,
		array $prevBlock,
		array $nextBlock,
		array $rulesPortIds,
		?int $valueLengthLimit,
		array $prevDocumentType,
		array $nextDocumentType,
	): array
	{
		$this->blockId = $blockId;
		$this->blockTitle = $blockTitle;
		$this->valueLengthLimit = $valueLengthLimit;
		$this->prevDocumentType = $prevDocumentType;
		$this->nextDocumentType = $nextDocumentType;
		$this->entries = [];

		$this->diffProperties(
			self::readArray($prevBlock, NodesToTemplate::ELEMENT_PROPERTIES),
			self::readArray($nextBlock, NodesToTemplate::ELEMENT_PROPERTIES),
		);
		$this->diffNode(
			self::readArray($prevBlock, self::NODE),
			self::readArray($nextBlock, self::NODE),
			$rulesPortIds,
		);
		$this->diffChildren(
			self::readArray($prevBlock, NodesToTemplate::ELEMENT_CHILDREN),
			self::readArray($nextBlock, NodesToTemplate::ELEMENT_CHILDREN),
		);

		$handled = array_flip(self::HANDLED_BLOCK_KEYS);
		$prevRest = array_diff_key($prevBlock, $handled);
		$nextRest = array_diff_key($nextBlock, $handled);
		foreach (array_keys($nextRest + $prevRest) as $key)
		{
			if (!TemplateChangeDiffBuilder::isSameValue($prevRest[$key] ?? null, $nextRest[$key] ?? null))
			{
				$key = (string)$key;
				$this->add(TemplateChangeElementType::BlockSetting, TemplateChangeKind::Updated, $key, $key);
			}
		}

		return $this->entries;
	}

	private function diffProperties(array $prevProperties, array $nextProperties): void
	{
		$changedKeys = [];
		foreach (array_keys($nextProperties + $prevProperties) as $key)
		{
			$kind = BlockPartKinds::of((string)$key);
			$isChanged = $kind !== null && !TemplateChangeDiffBuilder::isSameValue(
				$prevProperties[$key] ?? null,
				$nextProperties[$key] ?? null,
			);
			if ($isChanged)
			{
				$changedKeys[$kind->value] ??= (string)$key;
			}
		}

		$relationsKind = TemplateChangeElementType::Relations->value;
		if (isset($changedKeys[$relationsKind]) && !TemplateChangeDiffBuilder::isSameValue(
			$prevProperties[self::RELATIONS] ?? null,
			$nextProperties[self::RELATIONS] ?? null,
		))
		{
			unset($changedKeys[$relationsKind]);
			$this->diffRelations($prevProperties[self::RELATIONS] ?? null, $nextProperties[self::RELATIONS] ?? null);
		}

		foreach ($changedKeys as $kindValue => $key)
		{
			$kind = TemplateChangeElementType::from($kindValue);
			$this->add(
				$kind,
				TemplateChangeKind::Updated,
				$key,
				RulesDiffBuilder::partTitle($kind),
				$this->propertyValue($kind, $prevProperties[$key] ?? null, isPrevious: true),
				$this->propertyValue($kind, $nextProperties[$key] ?? null),
			);
		}
	}

	private function diffRelations(mixed $prevRelations, mixed $nextRelations): void
	{
		$prevElements = self::relationElements($prevRelations);
		$nextElements = self::relationElements($nextRelations);
		$partTitle = RulesDiffBuilder::partTitle(TemplateChangeElementType::Relations);
		$isElementTold = false;
		foreach (array_keys($nextElements + $prevElements) as $id)
		{
			$prev = $prevElements[$id] ?? null;
			$next = $nextElements[$id] ?? null;
			if (TemplateChangeDiffBuilder::isSameValue($prev['value'] ?? null, $next['value'] ?? null))
			{
				continue;
			}

			$titleKey = $next['titleKey'] ?? $prev['titleKey'];
			[$kind, $operation] = self::presence($prev['value'] ?? null, $next['value'] ?? null, $titleKey);
			$this->add(
				TemplateChangeElementType::Relations,
				$kind,
				self::RELATIONS . '.' . $id,
				$partTitle . RulesDiffBuilder::PLACE_SEPARATOR . ($next['title'] ?? $prev['title']),
				$prev === null ? null : $this->relationValue($prev['value'], $titleKey, isPrevious: true),
				$next === null ? null : $this->relationValue($next['value'], $titleKey),
				$operation,
			);
			$isElementTold = true;
		}

		if (!$isElementTold || !TemplateChangeDiffBuilder::isSameValue(
			self::withoutRelationElements($prevRelations),
			self::withoutRelationElements($nextRelations),
		))
		{
			$this->add(TemplateChangeElementType::Relations, TemplateChangeKind::Updated, self::RELATIONS, $partTitle);
		}
	}

	/**
	 * A relation is a card of the rules the relations are kept as, or an item of a plain list of them.
	 *
	 * @return array<string, array{title: string, titleKey: string, value: array}>
	 */
	private static function relationElements(mixed $relations): array
	{
		$elements = [];
		foreach (is_array($relations) ? $relations : [] as $key => $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			if (is_array($item[self::RULE_CARDS] ?? null))
			{
				foreach (array_values($item[self::RULE_CARDS]) as $index => $card)
				{
					$id = is_array($card) ? (self::readText($card['id'] ?? null) ?? $key . '#' . $index) : null;
					if ($id !== null)
					{
						$elements[$id] = [
							'title' => RulesDiffBuilder::cardLabel($card, $index),
							'titleKey' => 'groupTitle',
							'value' => $card,
						];
					}
				}

				continue;
			}

			$id = self::readText($item['id'] ?? null);
			if ($id !== null)
			{
				$elements[$id] = [
					'title' => self::readText($item['title'] ?? null) ?? $id,
					'titleKey' => 'title',
					'value' => $item,
				];
			}
		}

		return $elements;
	}

	private static function withoutRelationElements(mixed $relations): array
	{
		$rest = [];
		foreach (is_array($relations) ? $relations : [] as $key => $item)
		{
			if (is_array($item) && is_array($item[self::RULE_CARDS] ?? null))
			{
				unset($item[self::RULE_CARDS]);
				$rest[$key] = $item;
			}
			elseif (!is_array($item) || self::readText($item['id'] ?? null) === null)
			{
				$rest[$key] = $item;
			}
		}

		return $rest;
	}

	private function relationValue(array $relation, string $titleKey, bool $isPrevious = false): ?string
	{
		$conditions = $isPrevious ? $this->conditions->previous() : $this->conditions;
		$documentType = $isPrevious ? $this->prevDocumentType : $this->nextDocumentType;
		$text = $conditions->format($relation, $documentType);
		if ($text !== null)
		{
			return $text;
		}

		$values = ($isPrevious ? $this->values->previous() : $this->values)->forDocumentType($documentType);
		$texts = array_filter(
			$values->format(array_diff_key($relation, ['id' => true, $titleKey => true]), null),
			static fn(string $text): bool => $text !== '',
		);

		return $texts === [] ? null : implode("\n", $texts);
	}

	private function propertyValue(TemplateChangeElementType $kind, mixed $value, bool $isPrevious = false): ?string
	{
		$conditions = $isPrevious ? $this->conditions->previous() : $this->conditions;
		$documentType = $isPrevious ? $this->prevDocumentType : $this->nextDocumentType;

		return match ($kind)
		{
			TemplateChangeElementType::Condition,
			TemplateChangeElementType::Filter,
			TemplateChangeElementType::Relations => $conditions->format($value, $documentType),
			TemplateChangeElementType::BaseSettings => RulesDiffBuilder::activityName($value) ?? self::readText($value),
			default => null,
		};
	}

	private function diffNode(array $prevNode, array $nextNode, array $rulesPortIds): void
	{
		$this->diffPorts(
			array_diff_key(self::indexById($prevNode[self::PORTS] ?? null), array_flip($rulesPortIds)),
			array_diff_key(self::indexById($nextNode[self::PORTS] ?? null), array_flip($rulesPortIds)),
		);
		if (!TemplateChangeDiffBuilder::isSameValue(
			self::withoutIds($prevNode[self::PORTS] ?? null),
			self::withoutIds($nextNode[self::PORTS] ?? null),
		))
		{
			$this->add(TemplateChangeElementType::Ports, TemplateChangeKind::Updated, self::PORTS, null);
		}
		unset($prevNode[self::PORTS], $nextNode[self::PORTS]);

		foreach (self::FRAME_ATTRIBUTES as $attribute)
		{
			$prevValue = $prevNode[self::NODE_FIELDS][$attribute] ?? null;
			$nextValue = $nextNode[self::NODE_FIELDS][$attribute] ?? null;
			if (!TemplateChangeDiffBuilder::isSameValue($prevValue, $nextValue))
			{
				$this->add(
					TemplateChangeElementType::BlockSetting,
					TemplateChangeKind::Updated,
					$attribute,
					Loc::getMessage('BIZPROC_TEMPLATE_CHANGE_PARTS_' . mb_strtoupper($attribute)) ?? $attribute,
					self::frameValue($prevValue),
					self::frameValue($nextValue),
				);
			}
			unset($prevNode[self::NODE_FIELDS][$attribute], $nextNode[self::NODE_FIELDS][$attribute]);
		}

		$this->diffLanes(
			self::indexById($prevNode[self::NODE_FIELDS][self::LANES] ?? null),
			self::indexById($nextNode[self::NODE_FIELDS][self::LANES] ?? null),
		);
		unset($prevNode[self::NODE_FIELDS][self::LANES], $nextNode[self::NODE_FIELDS][self::LANES]);

		if (!TemplateChangeDiffBuilder::isSameValue($prevNode, $nextNode))
		{
			$this->add(TemplateChangeElementType::Appearance, TemplateChangeKind::Updated, self::NODE, null);
		}
	}

	private function diffPorts(array $prevPorts, array $nextPorts): void
	{
		foreach (array_keys($nextPorts + $prevPorts) as $id)
		{
			$prevPort = $prevPorts[$id] ?? null;
			$nextPort = $nextPorts[$id] ?? null;
			if (TemplateChangeDiffBuilder::isSameValue($prevPort, $nextPort))
			{
				continue;
			}

			$prevTitle = $prevPort === null ? null : self::readText($prevPort['title'] ?? null);
			$nextTitle = $nextPort === null ? null : self::readText($nextPort['title'] ?? null);
			$label = $nextTitle ?? $prevTitle ?? self::portLabel((string)$id);

			[$kind, $operation] = self::presence($prevPort, $nextPort, 'title');
			$this->add(
				TemplateChangeElementType::Port,
				$kind,
				(string)$id,
				$label,
				$prevTitle,
				$nextTitle,
				$operation,
			);
		}
	}

	public static function portLabel(string $portId): string
	{
		return Loc::getMessage('BIZPROC_TEMPLATE_CHANGE_PARTS_PORT', ['#ID#' => $portId]) ?? $portId;
	}

	private function diffLanes(array $prevLanes, array $nextLanes): void
	{
		$keptInPlace = array_flip(RulesDiffBuilder::longestCommonOrder(
			array_keys(array_intersect_key($prevLanes, $nextLanes)),
			array_keys(array_intersect_key($nextLanes, $prevLanes)),
		));
		foreach (array_keys($nextLanes + $prevLanes) as $id)
		{
			$prevLane = $prevLanes[$id] ?? null;
			$nextLane = $nextLanes[$id] ?? null;
			$prevTitle = $prevLane === null ? null : self::readText($prevLane['title'] ?? null);
			$nextTitle = $nextLane === null ? null : self::readText($nextLane['title'] ?? null);
			$label = $nextTitle ?? $prevTitle ?? (string)$id;
			if ($prevLane === null || $nextLane === null)
			{
				$this->add(
					TemplateChangeElementType::Lane,
					$prevLane === null ? TemplateChangeKind::Added : TemplateChangeKind::Removed,
					(string)$id,
					$label,
					$prevTitle,
					$nextTitle,
				);

				continue;
			}

			if (!isset($keptInPlace[$id]))
			{
				$this->add(
					TemplateChangeElementType::Lane,
					TemplateChangeKind::Moved,
					$id . self::LANE_ORDER_KEY_SUFFIX,
					$label,
				);
			}
			if (TemplateChangeDiffBuilder::isSameValue($prevLane, $nextLane))
			{
				continue;
			}

			$isRenamed = $prevTitle !== $nextTitle;
			$prevHeight = $prevLane['height'] ?? null;
			$nextHeight = $nextLane['height'] ?? null;
			$isResized = !TemplateChangeDiffBuilder::isSameValue($prevHeight, $nextHeight);
			if ($isRenamed)
			{
				$this->add(
					TemplateChangeElementType::Lane,
					TemplateChangeKind::Updated,
					(string)$id,
					$label,
					$prevTitle,
					$nextTitle,
					TemplateChangeOperation::Renamed,
				);
			}
			if ($isResized)
			{
				$this->add(
					TemplateChangeElementType::Lane,
					TemplateChangeKind::Updated,
					$id . self::LANE_HEIGHT_KEY_SUFFIX,
					$label,
					self::readText($prevHeight),
					self::readText($nextHeight),
					TemplateChangeOperation::Resized,
				);
			}
			unset($prevLane['title'], $nextLane['title'], $prevLane['height'], $nextLane['height']);
			if (!TemplateChangeDiffBuilder::isSameValue($prevLane, $nextLane))
			{
				$this->add(TemplateChangeElementType::Lane, TemplateChangeKind::Updated, (string)$id, $label);
			}
		}
	}

	/**
	 * The actions a block runs without rules, by their names. Their properties are told by the settings.
	 */
	private function diffChildren(array $prevChildren, array $nextChildren): void
	{
		$prevChildren = self::indexByName($prevChildren);
		$nextChildren = self::indexByName($nextChildren);
		foreach (array_keys($nextChildren + $prevChildren) as $name)
		{
			$prevChild = $prevChildren[$name] ?? null;
			$nextChild = $nextChildren[$name] ?? null;
			$prevLabel = $prevChild === null ? null : self::actionLabel($prevChild);
			$nextLabel = $nextChild === null ? null : self::actionLabel($nextChild);
			$label = $nextLabel ?? $prevLabel ?? RulesDiffBuilder::partTitle(TemplateChangeElementType::Action);
			if ($prevChild === null || $nextChild === null)
			{
				$this->add(
					TemplateChangeElementType::Action,
					$prevChild === null ? TemplateChangeKind::Added : TemplateChangeKind::Removed,
					(string)$name,
					$label,
					$prevLabel,
					$nextLabel,
				);

				continue;
			}

			$prevTitle = self::readText($prevChild[NodesToTemplate::ELEMENT_PROPERTIES]['Title'] ?? null);
			$nextTitle = self::readText($nextChild[NodesToTemplate::ELEMENT_PROPERTIES]['Title'] ?? null);
			if ($prevTitle !== $nextTitle)
			{
				$this->add(
					TemplateChangeElementType::Action,
					TemplateChangeKind::Updated,
					(string)$name,
					$label,
					$prevLabel,
					$nextLabel,
					TemplateChangeOperation::Renamed,
				);
			}

			unset($prevChild[NodesToTemplate::ELEMENT_PROPERTIES], $nextChild[NodesToTemplate::ELEMENT_PROPERTIES]);
			if (!TemplateChangeDiffBuilder::isSameValue($prevChild, $nextChild))
			{
				$this->add(TemplateChangeElementType::Action, TemplateChangeKind::Updated, (string)$name, $label);
			}
		}
	}

	/**
	 * @return array{0: TemplateChangeKind, 1: ?TemplateChangeOperation}
	 */
	private static function presence(?array $prev, ?array $next, string $titleKey): array
	{
		if ($prev === null)
		{
			return [TemplateChangeKind::Added, null];
		}
		if ($next === null)
		{
			return [TemplateChangeKind::Removed, null];
		}

		$isOnlyRenamed = !TemplateChangeDiffBuilder::isSameValue($prev[$titleKey] ?? null, $next[$titleKey] ?? null)
			&& TemplateChangeDiffBuilder::isSameValue(
				array_diff_key($prev, [$titleKey => true]),
				array_diff_key($next, [$titleKey => true]),
			);

		return [TemplateChangeKind::Updated, $isOnlyRenamed ? TemplateChangeOperation::Renamed : null];
	}

	private static function frameValue(mixed $value): ?string
	{
		if (!is_array($value))
		{
			return HistoryValueFormatter::plainText(self::readText($value));
		}

		$names = array_filter(array_map(
			static fn(mixed $file): ?string => is_array($file) ? self::readText($file['name'] ?? null) : null,
			$value,
		));

		return $names === [] ? null : implode(', ', $names);
	}

	private static function actionLabel(array $activity): ?string
	{
		return self::readText($activity[NodesToTemplate::ELEMENT_PROPERTIES]['Title'] ?? null)
			?? RulesDiffBuilder::activityName($activity['Type'] ?? null);
	}

	/**
	 * @return array<string, array>
	 */
	private static function indexById(mixed $items): array
	{
		$indexed = [];
		foreach (is_array($items) ? $items : [] as $item)
		{
			$id = is_array($item) ? self::readText($item['id'] ?? null) : null;
			if ($id !== null)
			{
				$indexed[$id] = $item;
			}
		}

		return $indexed;
	}

	private static function withoutIds(mixed $items): array
	{
		return array_values(array_filter(
			is_array($items) ? $items : [],
			static fn(mixed $item): bool => !is_array($item) || self::readText($item['id'] ?? null) === null,
		));
	}

	/**
	 * @return array<string, array>
	 */
	private static function indexByName(array $children): array
	{
		$indexed = [];
		foreach ($children as $index => $child)
		{
			if (is_array($child))
			{
				$indexed[self::readText($child['Name'] ?? null) ?? ('#' . $index)] = $child;
			}
		}

		return $indexed;
	}

	private static function readText(mixed $value): ?string
	{
		return is_scalar($value) && !\CBPHelper::isEmptyValue($value) ? (string)$value : null;
	}

	private static function readArray(array $source, string $key): array
	{
		return is_array($source[$key] ?? null) ? $source[$key] : [];
	}

	private function add(
		TemplateChangeElementType $elementType,
		TemplateChangeKind $kind,
		string $key,
		?string $title,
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
			operation: $operation,
		);
	}
}
