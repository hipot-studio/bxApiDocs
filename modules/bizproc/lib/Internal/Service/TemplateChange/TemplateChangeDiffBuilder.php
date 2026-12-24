<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Activity\Dto\NodePorts;
use Bitrix\Bizproc\Activity\ExpressionLabelDictionaryBuilder;
use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeElementType;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeKind;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeOperation;
use Bitrix\Bizproc\Internal\AI\Agent\Generator\AgentConfig\ComplexActivityRules;
use Bitrix\Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider;
use Bitrix\Bizproc\Internal\Service\DocumentField\FieldValueFormatter;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Converter\TemplateToNodes;
use Bitrix\Main\Localization\Loc;

final class TemplateChangeDiffBuilder
{
	private const ACTIVATION_PATH = ['Activated'];

	private const DOCUMENT_TYPE_FIELDS = ['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'];

	private const MARKS = ['updated', 'published', 'unsavedSettings'];

	private const NODE_ELEMENT_KIND = 'node';
	private const OWN_ELEMENT_KINDS = ['trigger', 'frame', 'pool', 'templateBlock'];

	private const NOT_SETTING_PROPERTIES = ['Title', 'EditorComment', ComplexActivityRules::PROPERTY];

	public const RULES_DERIVED_BLOCK_KEYS = ['Children', 'ReturnProperties'];

	public const RULES_DERIVED_PROPERTIES = [
		'InputNames',
		'OutputNames',
		'Links',
		'FilterSettings',
		'FilterReturnPropertiesMap',
		'RelationReturnPropertiesMap',
		UnifiedPanelDescriptorProvider::CONDITION_PROPERTY,
	];

	/**
	 * The parts of a block a person edits on their own: everything left outside them is its settings.
	 */
	private const BLOCK_ASPECTS = [
		[
			'elementType' => TemplateChangeElementType::BlockTitle,
			'kind' => TemplateChangeKind::Updated,
			'paths' => [['Properties', 'Title'], ['Node', 'node', 'title']],
			'valuePath' => ['Properties', 'Title'],
		],
		[
			'elementType' => TemplateChangeElementType::BlockComment,
			'kind' => TemplateChangeKind::Updated,
			'paths' => [['Properties', 'EditorComment']],
			'valuePath' => null,
		],
	];

	private const POSITION_PATH = ['Node', 'position'];
	private const DIMENSIONS_PATH = ['Node', 'dimensions'];
	private const DIMENSIONS_KEY = 'dimensions';

	private const NAMED_FIELDS = [
		'NAME' => TemplateChangeElementType::TemplateName,
		'DESCRIPTION' => TemplateChangeElementType::TemplateDescription,
	];

	private const AUTO_EXECUTE_LABELS = [
		\CBPDocumentEventType::Create => 'BPCGDOC_AUTO_EXECUTE_CREATE',
		\CBPDocumentEventType::Edit => 'BPCGDOC_AUTO_EXECUTE_EDIT',
		\CBPDocumentEventType::Delete => 'BPCGDOC_AUTO_EXECUTE_DELETE',
	];

	/**
	 * @param int|null $valueLengthLimit null keeps old and new values whole
	 * @param array|null $labels labels kept with the snapshot of the next state, see {@see collectLabels()}
	 * @param array|null $previousLabels labels kept with the snapshot of the previous state; null when both
	 *     states are told by $labels
	 * @return TemplateChangeEntry[]
	 */
	public static function buildDiff(
		array $prevState,
		array $nextState,
		?int $valueLengthLimit = TemplateChangeEntry::VALUE_LENGTH_LIMIT,
		?array $labels = null,
		?array $previousLabels = null,
	): array
	{
		$documentType = self::readDocumentType($nextState);
		$descriptors = new ActivitySettingDescriptors($documentType);
		$documentFields = new DocumentFieldSettings($documentType);
		$values = new HistoryValueFormatter($documentType, $labels, $previousLabels);
		$values->prefetchUsersOnDemand([$prevState, $nextState]);
		$conditions = new ConditionTextFormatter(
			$documentFields,
			$values,
			(new ExpressionLabelDictionaryBuilder())->buildDeferredDictionary(
				static fn(): array => [
					$nextState + $prevState,
					[...self::walkActivities(self::readArray($prevState, 'TEMPLATE')),
						...self::walkActivities(self::readArray($nextState, 'TEMPLATE'))],
				],
			),
		);
		[$prevState, $nextState] = (new ActivitySettingsHistoryNormalizer())->normalize(
			$prevState, $nextState, $descriptors,
		);

		$nextTemplate = self::readArray($nextState, 'TEMPLATE');
		$processData = (new ProcessDataDiffBuilder($values, $valueLengthLimit))->diff($prevState, $nextState);
		$settingTitles = new ActivitySettingTitles($documentType, $descriptors);
		$rules = new RulesDiffBuilder($conditions);
		$parts = new BlockPartsDiffBuilder($conditions, $values);
		$connections = new ConnectionDiffBuilder();

		$diffCanvas = static fn(array $prevTemplate, array $nextTemplate): array => [
			...self::diffBlocks(
				$prevTemplate,
				$nextTemplate,
				$settingTitles,
				$documentFields,
				$descriptors,
				$values,
				$conditions,
				$rules,
				$parts,
				$valueLengthLimit,
			),
			...$connections->diff($prevTemplate, $nextTemplate),
		];

		return [
			...self::diffNamedFields($prevState, $nextState, $valueLengthLimit),
			...self::diffTemplateLevel($prevState, $nextState, $values),
			...(new TemplateBlocksDiffBuilder($valueLengthLimit))->diff(
				$processData->rewrittenPrevTemplate,
				$nextTemplate,
				$diffCanvas,
			),
			...$processData->entries,
		];
	}

	/**
	 * @return array{users: array<int, string>, options: array<string, string>}
	 */
	public static function collectLabels(array $state): array
	{
		$documentType = self::readDocumentType($state);
		$descriptors = new ActivitySettingDescriptors($documentType);
		$documentFields = new DocumentFieldSettings($documentType);
		$settingTitles = new ActivitySettingTitles($documentType, $descriptors);
		$values = new HistoryValueFormatter($documentType);
		FieldValueFormatter::prefetchUsers($state);

		$template = self::readArray($state, 'TEMPLATE');
		$blocks = array_values(self::indexBlocksById($template));
		foreach ($template[0][NodesToTemplate::ELEMENT_PROPERTIES]['TemplateBlocks'] ?? [] as $definition)
		{
			if (is_array($definition))
			{
				array_push($blocks, ...array_values(self::indexBlocksById([$definition])));
			}
		}

		foreach ($blocks as $block)
		{
			$hostDocumentType = $documentFields->hostDocumentType($block);
			$hostValues = $values->forDocumentType($hostDocumentType);
			foreach (self::readSettingActivities($block) as $prefix => $activity)
			{
				$settings = self::readSettings(
					$activity, $settingTitles, $documentFields, $descriptors, $hostDocumentType, (string)$prefix,
				);
				foreach ($settings as $setting)
				{
					self::formatSetting($setting, $hostValues);
				}
			}
		}

		foreach (['PARAMETERS', 'VARIABLES', 'CONSTANTS'] as $section)
		{
			foreach (self::readArray($state, $section) as $key => $element)
			{
				if (is_array($element) && isset($element['Default']))
				{
					$values->format(
						$element['Default'],
						[
							'type' => $element['Type'] ?? null,
							'options' => $element['Options'] ?? null,
							'field' => ProcessDataDiffBuilder::fieldOf($section, (string)$key),
						],
					);
				}
			}
		}

		return $values->getUsedLabels();
	}

	private static function readDocumentType(array $state): array
	{
		return array_map(
			static fn(string $field): string => self::readNullableString($state, $field) ?? '',
			self::DOCUMENT_TYPE_FIELDS,
		);
	}

	public static function indexBlocksById(array $template): array
	{
		$indexed = [];
		foreach ($template[0][NodesToTemplate::ELEMENT_CHILDREN] ?? [] as $block)
		{
			$id = self::getBlockId($block);
			if ($id !== null)
			{
				$indexed[$id] = $block;
			}
		}

		return $indexed;
	}

	public static function getBlockId(mixed $block): ?string
	{
		$id = is_array($block) ? ($block['Node']['id'] ?? null) : null;

		return is_string($id) || is_int($id) ? (string)$id : null;
	}

	/**
	 * The editor rewrites the marks on every save and the loading converter the fields of the node and the shape
	 * of its ports, so a comparison keeping them reports untouched blocks.
	 */
	public static function withoutMarks(array $block): array
	{
		foreach ([...self::MARKS, ...TemplateToNodes::SERVER_NODE_FIELDS] as $field)
		{
			unset($block['Node']['node'][$field]);
		}
		if (($block['Node']['node'] ?? null) === [])
		{
			unset($block['Node']['node']);
		}

		$ports = $block['Node']['ports'] ?? null;
		if (is_array($ports))
		{
			$block['Node']['ports'] = NodePorts::fromArray($ports)->toArray();
		}

		return $block;
	}

	/**
	 * @return array{0: array, 1: array}
	 */
	private static function withoutRulesNoise(array $prevBlock, array $nextBlock): array
	{
		$prevBlock = self::withoutRulesServiceData($prevBlock);
		$nextBlock = self::withoutRulesServiceData($nextBlock);

		$prevRules = self::readRules($prevBlock);
		$nextRules = self::readRules($nextBlock);
		if (is_array($prevRules) && is_array($nextRules))
		{
			[$prevRules, $nextRules] = RulesHistoryNormalizer::withoutSharedEmptyValues($prevRules, $nextRules);
			$prevBlock[NodesToTemplate::ELEMENT_PROPERTIES][ComplexActivityRules::PROPERTY] = $prevRules;
			$nextBlock[NodesToTemplate::ELEMENT_PROPERTIES][ComplexActivityRules::PROPERTY] = $nextRules;
		}

		return [$prevBlock, $nextBlock];
	}

	/**
	 * Whatever the rules are rebuilt into is left out even when the rules are equal: data written by the canvas
	 * before the rules were converted again is stale, not edited.
	 */
	private static function withoutRulesServiceData(array $block): array
	{
		$rules = self::readRules($block);
		if (!is_array($rules))
		{
			return $block;
		}

		$block = self::withoutRulesDerivedData($block);
		$block = self::withoutPath(
			$block,
			[NodesToTemplate::ELEMENT_PROPERTIES, UnifiedPanelDescriptorProvider::NOT_FILLED_PROPERTY],
		);
		$block[NodesToTemplate::ELEMENT_PROPERTIES][ComplexActivityRules::PROPERTY]
			= RulesHistoryNormalizer::normalize($rules);

		return $block;
	}

	/**
	 * @return TemplateChangeEntry[]
	 */
	private static function diffNamedFields(array $prevState, array $nextState, ?int $valueLengthLimit): array
	{
		$entries = [];
		foreach (self::NAMED_FIELDS as $field => $elementType)
		{
			$prevValue = self::readNullableString($prevState, $field);
			$nextValue = self::readNullableString($nextState, $field);

			if (self::isSameValue($prevValue, $nextValue)
				|| (self::isEmptyHistoryValue($prevValue) && self::isEmptyHistoryValue($nextValue))
			)
			{
				continue;
			}

			$isText = $elementType === TemplateChangeElementType::TemplateDescription;
			$entries[] = new TemplateChangeEntry(
				$elementType,
				null,
				null,
				TemplateChangeKind::Updated,
				$isText ? HistoryValueFormatter::plainText($prevValue) : $prevValue,
				$isText ? HistoryValueFormatter::plainText($nextValue) : $nextValue,
				valueLengthLimit: $valueLengthLimit,
			);
		}

		return $entries;
	}

	/**
	 * The settings of the template kept apart from it (TEMPLATE_SETTINGS) are no part of its history, so only
	 * the fields of the template row and its tracking are compared, and only when both states carry them.
	 *
	 * @return TemplateChangeEntry[]
	 */
	private static function diffTemplateLevel(array $prevState, array $nextState, HistoryValueFormatter $values): array
	{
		$entries = [];

		[$wasActive, $isActive] = self::readBothSides($prevState, $nextState, 'ACTIVE', self::isYes(...));
		if ($wasActive !== $isActive)
		{
			$entries[] = new TemplateChangeEntry(
				TemplateChangeElementType::TemplateActivation,
				null,
				null,
				$isActive ? TemplateChangeKind::Added : TemplateChangeKind::Removed,
			);
		}

		[$prevMode, $nextMode] = self::readBothSides(
			$prevState,
			$nextState,
			'AUTO_EXECUTE',
			static fn(mixed $mode): int => (int)$mode,
		);
		if ($prevMode !== $nextMode)
		{
			$entries[] = new TemplateChangeEntry(
				TemplateChangeElementType::TemplateAutoExecute,
				null,
				null,
				TemplateChangeKind::Updated,
				self::autoExecuteText($prevMode),
				self::autoExecuteText($nextMode),
			);
		}

		[$wasTracked, $isTracked] = self::readBothSides($prevState, $nextState, 'TRACK_ON', self::isYes(...));
		if ($wasTracked !== $isTracked)
		{
			$entries[] = new TemplateChangeEntry(
				TemplateChangeElementType::TemplateTracking,
				null,
				null,
				TemplateChangeKind::Updated,
				$values->format($wasTracked, null)[''] ?? null,
				$values->format($isTracked, null)[''] ?? null,
			);
		}

		return $entries;
	}

	/**
	 * @return array{0: mixed, 1: mixed} both values read, or two nulls when a side does not carry the field
	 */
	private static function readBothSides(array $prevState, array $nextState, string $field, callable $read): array
	{
		if (!array_key_exists($field, $prevState) || !array_key_exists($field, $nextState))
		{
			return [null, null];
		}

		return [$read($prevState[$field]), $read($nextState[$field])];
	}

	private static function isYes(mixed $value): bool
	{
		return $value === 'Y' || $value === true;
	}

	private static function autoExecuteText(int $mode): string
	{
		Loc::loadMessages(dirname(__DIR__, 4) . '/classes/general/document.php');

		if ($mode === \CBPDocumentEventType::None)
		{
			return Loc::getMessage('BPCGDOC_AUTO_EXECUTE_NONE') ?? (string)$mode;
		}

		$labels = [];
		foreach (self::AUTO_EXECUTE_LABELS as $event => $phrase)
		{
			if (($mode & $event) !== 0)
			{
				$labels[] = Loc::getMessage($phrase) ?? '';
			}
		}

		return implode(', ', array_filter($labels)) ?: (string)$mode;
	}

	/**
	 * @return TemplateChangeEntry[]
	 */
	private static function diffBlocks(
		array $prevTemplate,
		array $nextTemplate,
		ActivitySettingTitles $settingTitles,
		DocumentFieldSettings $documentFields,
		ActivitySettingDescriptors $descriptors,
		HistoryValueFormatter $values,
		ConditionTextFormatter $conditions,
		RulesDiffBuilder $rules,
		BlockPartsDiffBuilder $parts,
		?int $valueLengthLimit,
	): array
	{
		$prevBlocks = self::indexBlocksById($prevTemplate);
		$nextBlocks = self::indexBlocksById($nextTemplate);

		$entries = [];

		foreach (array_diff_key($nextBlocks, $prevBlocks) as $id => $block)
		{
			$entries[] = self::createBlockEntry($id, $block, TemplateChangeKind::Added)
				->withElementKind(self::getElementKind($block));
		}

		foreach (array_diff_key($prevBlocks, $nextBlocks) as $id => $block)
		{
			$entries[] = self::createBlockEntry($id, $block, TemplateChangeKind::Removed)
				->withElementKind(self::getElementKind($block));
		}

		foreach (array_intersect_key($nextBlocks, $prevBlocks) as $id => $nextBlock)
		{
			[$prevClean, $nextClean] = self::withoutRulesNoise(
				self::withoutMarks($prevBlocks[$id]),
				self::withoutMarks($nextBlock),
			);
			if ($prevClean === $nextClean)
			{
				continue;
			}

			$blockEntries = self::diffBlock(
				(string)$id,
				$prevClean,
				$nextClean,
				$settingTitles,
				$documentFields,
				$descriptors,
				$values,
				$conditions,
				$rules,
				$parts,
				$valueLengthLimit,
			);

			$elementKind = self::getElementKind($nextBlock);
			foreach ($blockEntries as $entry)
			{
				$entries[] = $entry->withElementKind($elementKind);
			}
		}

		return $entries;
	}

	/**
	 * A save rewrites the whole block, so a plain comparison can only say that it changed. The parts a
	 * person edits on their own are named one by one, and the rest of the block is its settings.
	 *
	 * @return TemplateChangeEntry[]
	 */
	private static function diffBlock(
		string $id,
		array $prevBlock,
		array $nextBlock,
		ActivitySettingTitles $settingTitles,
		DocumentFieldSettings $documentFields,
		ActivitySettingDescriptors $descriptors,
		HistoryValueFormatter $values,
		ConditionTextFormatter $conditions,
		RulesDiffBuilder $rules,
		BlockPartsDiffBuilder $parts,
		?int $valueLengthLimit,
	): array
	{
		$title = self::getBlockTitle($nextBlock) ?? self::getBlockTitle($prevBlock);

		$entries = self::diffActivation($id, $title, $prevBlock, $nextBlock);

		$placement = self::diffPlacement($id, $title, $prevBlock, $nextBlock);
		if ($placement !== null)
		{
			$entries[] = $placement;
		}

		$prevRest = $prevBlock;
		$nextRest = $nextBlock;
		foreach ([self::ACTIVATION_PATH, self::POSITION_PATH, self::DIMENSIONS_PATH] as $path)
		{
			$prevRest = self::withoutPath($prevRest, $path);
			$nextRest = self::withoutPath($nextRest, $path);
		}

		foreach (self::BLOCK_ASPECTS as $aspect)
		{
			$isChanged = false;
			foreach ($aspect['paths'] as $path)
			{
				$isChanged = $isChanged || !self::isSameValue(
					self::readPath($prevRest, $path),
					self::readPath($nextRest, $path),
				);

				$prevRest = self::withoutPath($prevRest, $path);
				$nextRest = self::withoutPath($nextRest, $path);
			}

			if (!$isChanged)
			{
				continue;
			}

			$valuePath = $aspect['valuePath'];

			$entries[] = new TemplateChangeEntry(
				$aspect['elementType'],
				$id,
				$title,
				$aspect['kind'],
				$valuePath === null ? null : self::readPathAsString($prevBlock, $valuePath),
				$valuePath === null ? null : self::readPathAsString($nextBlock, $valuePath),
				valueLengthLimit: $valueLengthLimit,
			);
		}

		if (self::isSameValue($prevRest, $nextRest))
		{
			return $entries;
		}

		$rulesPath = [NodesToTemplate::ELEMENT_PROPERTIES, ComplexActivityRules::PROPERTY];
		$prevRules = self::readPath($prevRest, $rulesPath);
		$nextRules = self::readPath($nextRest, $rulesPath);
		$prevDocumentType = $documentFields->hostDocumentType($prevBlock);
		$nextDocumentType = $documentFields->hostDocumentType($nextBlock);

		return [
			...$entries,
			...$rules->diff(
				$id,
				$title,
				$prevRules,
				$nextRules,
				$valueLengthLimit,
				$prevDocumentType,
				$nextDocumentType,
			),
			...$parts->diff(
				$id,
				$title,
				self::withoutPath($prevRest, $rulesPath),
				self::withoutPath($nextRest, $rulesPath),
				[...RulesDiffBuilder::outputPortIds($prevRules), ...RulesDiffBuilder::outputPortIds($nextRules)],
				$valueLengthLimit,
				$prevDocumentType,
				$nextDocumentType,
			),
			...self::diffSettings(
				$id,
				$title,
				$prevBlock,
				$nextBlock,
				$settingTitles,
				$documentFields,
				$descriptors,
				$values,
				$conditions,
				$valueLengthLimit,
			),
		];
	}

	private static function diffPlacement(
		string $id,
		?string $title,
		array $prevBlock,
		array $nextBlock,
	): ?TemplateChangeEntry
	{
		$isMoved = !self::isSameValue(
			self::readPath($prevBlock, self::POSITION_PATH),
			self::readPath($nextBlock, self::POSITION_PATH),
		);
		$isResized = !self::isSameValue(
			self::readPath($prevBlock, self::DIMENSIONS_PATH),
			self::readPath($nextBlock, self::DIMENSIONS_PATH),
		);

		if (!$isMoved && !$isResized)
		{
			return null;
		}

		return new TemplateChangeEntry(
			TemplateChangeElementType::Block,
			$id,
			$title,
			$isMoved ? TemplateChangeKind::Moved : TemplateChangeKind::Updated,
			settingKey: $isResized ? self::DIMENSIONS_KEY : null,
			operation: match (true)
			{
				!$isResized => null,
				$isMoved => TemplateChangeOperation::MovedResized,
				default => TemplateChangeOperation::Resized,
			},
		);
	}

	private static function readRules(array $activity): mixed
	{
		return self::readPath($activity, [NodesToTemplate::ELEMENT_PROPERTIES, ComplexActivityRules::PROPERTY]);
	}

	private static function withoutRulesDerivedData(array $block): array
	{
		foreach (self::RULES_DERIVED_BLOCK_KEYS as $key)
		{
			$block = self::withoutPath($block, [$key]);
		}
		foreach (self::RULES_DERIVED_PROPERTIES as $key)
		{
			$block = self::withoutPath($block, [NodesToTemplate::ELEMENT_PROPERTIES, $key]);
		}

		return $block;
	}

	/**
	 * @return TemplateChangeEntry[] one entry per setting the block names, in the order the block stores them
	 */
	private static function diffSettings(
		string $id,
		?string $title,
		array $prevBlock,
		array $nextBlock,
		ActivitySettingTitles $settingTitles,
		DocumentFieldSettings $documentFields,
		ActivitySettingDescriptors $descriptors,
		HistoryValueFormatter $values,
		ConditionTextFormatter $conditions,
		?int $valueLengthLimit,
	): array
	{
		[$prevSettings, $nextSettings] = self::readChangedSettings(
			$prevBlock,
			$nextBlock,
			$settingTitles,
			$documentFields,
			$descriptors,
		);

		$places = RulesDiffBuilder::settingPlaces(self::readRules($nextBlock))
			+ RulesDiffBuilder::settingPlaces(self::readRules($prevBlock));
		$prevDocumentType = $documentFields->hostDocumentType($prevBlock);
		$nextDocumentType = $documentFields->hostDocumentType($nextBlock);
		$prevValues = $values->previous()->forDocumentType($prevDocumentType);
		$nextValues = $values->forDocumentType($nextDocumentType);

		$entries = [];
		foreach ($nextSettings + $prevSettings as $key => $setting)
		{
			$prevValue = $prevSettings[$key]['value'] ?? null;
			$nextValue = $nextSettings[$key]['value'] ?? null;

			if (self::isSameValue($prevValue, $nextValue)
				|| (self::isEmptyHistoryValue($prevValue) && self::isEmptyHistoryValue($nextValue))
			)
			{
				continue;
			}

			$prevText = self::formatSetting($prevSettings[$key] ?? null, $prevValues);
			$nextText = self::formatSetting($nextSettings[$key] ?? null, $nextValues);
			$settingTitle = $setting['title'];
			if (ConditionTextFormatter::isCondition($prevValue) || ConditionTextFormatter::isCondition($nextValue))
			{
				$prevText = $conditions->previous()->format($prevValue, $prevDocumentType) ?? $prevText;
				$nextText = $conditions->format($nextValue, $nextDocumentType) ?? $nextText;
				$ownKey = substr((string)strrchr('.' . $key, '.'), 1);
				$settingTitle = $settingTitle === $ownKey
					? RulesDiffBuilder::partTitle(TemplateChangeElementType::Condition)
					: $settingTitle;
			}

			$place = $places[strstr((string)$key, '.', true) . '.'] ?? ['label' => null, 'path' => []];
			$entries[] = new TemplateChangeEntry(
				TemplateChangeElementType::BlockSetting,
				$id,
				$title,
				TemplateChangeKind::Updated,
				$prevText,
				$nextText,
				$place['label'] === null
					? $settingTitle
					: $place['label'] . RulesDiffBuilder::PLACE_SEPARATOR . $settingTitle,
				(string)$key,
				valueLengthLimit: $valueLengthLimit,
				path: $place['path'],
			);
		}

		return $entries;
	}

	private static function joinLines(array $texts): ?string
	{
		return $texts === [] ? null : implode("\n", $texts);
	}

	/**
	 * @param array{value: mixed, descriptor: ?array, parts?: array<string, ?array>}|null $setting
	 */
	private static function formatSetting(?array $setting, HistoryValueFormatter $values): ?string
	{
		if ($setting === null)
		{
			return null;
		}

		if (!isset($setting['parts']))
		{
			return self::joinLines($values->format($setting['value'], $setting['descriptor']));
		}

		$texts = [];
		foreach ($setting['parts'] as $key => $descriptor)
		{
			$text = self::joinLines($values->format($setting['value'][$key] ?? null, $descriptor));
			if ($text !== null && $text !== '')
			{
				$texts[] = $text;
			}
		}

		return $texts === [] ? null : implode(' ', $texts);
	}

	/**
	 * @return \Generator<array> every activity of the template, the nested ones included
	 */
	private static function walkActivities(array $activities): \Generator
	{
		foreach ($activities as $activity)
		{
			if (is_array($activity))
			{
				yield $activity;
				yield from self::walkActivities(self::readArray($activity, NodesToTemplate::ELEMENT_CHILDREN));
			}
		}
	}

	/**
	 * The settings of a block: its own, and the ones of every activity its rules run, because a person edits
	 * those in the same window and calls them settings of the same node.
	 *
	 * @return array<string, array{title: string, value: mixed, descriptor: ?array}> setting by a key holding its
	 *     place in the block
	 */
	private static function readSettings(
		array $activity,
		ActivitySettingTitles $settingTitles,
		DocumentFieldSettings $documentFields,
		ActivitySettingDescriptors $descriptors,
		array $documentType,
		string $prefix,
	): array
	{
		$type = $activity['Type'] ?? null;
		$properties = self::readArray($activity, NodesToTemplate::ELEMENT_PROPERTIES);
		$titles = is_string($type) ? $settingTitles->get($type) : [];
		$passports = is_string($type) ? $descriptors->get($type) : [];
		$dictionaries = array_flip($documentFields->properties($activity, $documentType));

		$sharedTitleKeys = self::readSharedTitleKeys($titles, $passports);

		$settings = [];
		foreach (array_unique([...array_keys($titles), ...array_keys($properties)]) as $key)
		{
			$key = (string)$key;
			$isSetting = array_key_exists($key, $properties)
				&& !in_array($key, self::NOT_SETTING_PROPERTIES, true)
				&& !(isset($dictionaries[$key]) && is_array($properties[$key]))
				&& BlockPartKinds::of($key) === null
			;
			if (!$isSetting)
			{
				continue;
			}

			$value = $properties[$key];
			if (!isset($passports[$key]) && self::isFieldsDictionary($value, $passports))
			{
				foreach ($value as $field => $fieldValue)
				{
					$settings[$prefix . $key . '.' . $field] = [
						'title' => ($passports[$field] ?? null)?->title ?? (string)$field,
						'value' => $fieldValue,
						'descriptor' => self::readPassport($passports, (string)$type, (string)$field),
					];
				}

				continue;
			}

			$title = is_string($type) ? $settingTitles->titleOf($type, $key) : $key;
			$sharedKey = $sharedTitleKeys[$key] ?? null;
			if ($sharedKey === null)
			{
				$settings[$prefix . $key] = [
					'title' => $title,
					'value' => $value,
					'descriptor' => self::readPassport($passports, (string)$type, $key),
				];

				continue;
			}

			$settings[$prefix . $sharedKey] ??= ['title' => $title, 'value' => [], 'descriptor' => null, 'parts' => []];
			$settings[$prefix . $sharedKey]['value'][$key] = $value;
			$settings[$prefix . $sharedKey]['parts'][$key] = self::readPassport($passports, (string)$type, $key);
		}

		$fields = array_map(
			static fn(array $setting): array => $setting + ['descriptor' => null],
			$documentFields->read($activity, $prefix, $documentType),
		);

		return $settings + $fields;
	}

	/**
	 * The passport of a setting names its field, so the labels of its options are kept apart from the options of
	 * other settings sharing their codes.
	 */
	private static function readPassport(array $passports, string $activityType, string $key): ?array
	{
		$passport = $passports[$key] ?? null;

		return $passport === null
			? null
			: ['type' => $passport->type, 'options' => $passport->options, 'field' => $activityType . '.' . $key];
	}

	/**
	 * Settings an activity names alike are parts of one value a person sets in one place, as a duration and its
	 * unit are, so they make one line. A setting shown under the name of another one by its HistoryProperties
	 * keeps a line of its own.
	 *
	 * @param array<string, string> $titles
	 * @return array<string, string> the key of the first of the settings by the key of each of them
	 */
	private static function readSharedTitleKeys(array $titles, array $passports): array
	{
		$aliases = [];
		foreach ($passports as $key => $passport)
		{
			$linkedKeys = $passport->historyProperties;
			if (is_array($linkedKeys))
			{
				$aliases += array_fill_keys([(string)$key, ...array_filter($linkedKeys, 'is_string')], true);
			}
		}

		$keysByTitle = [];
		foreach (array_diff_key($titles, $aliases) as $key => $title)
		{
			$keysByTitle[$title][] = (string)$key;
		}

		$sharedKeys = [];
		foreach ($keysByTitle as $keys)
		{
			if (count($keys) > 1)
			{
				$sharedKeys += array_fill_keys($keys, $keys[0]);
			}
		}

		return $sharedKeys;
	}

	/**
	 * A set of fields kept under one property and named by the passports of the activity, the way the fields
	 * of a task are.
	 */
	public static function isFieldsDictionary(mixed $value, array $passports): bool
	{
		return is_array($value)
			&& $value !== []
			&& !array_is_list($value)
			&& array_intersect_key($value, $passports) !== [];
	}

	private static function readChangedSettings(
		array $previous,
		array $next,
		ActivitySettingTitles $settingTitles,
		DocumentFieldSettings $documentFields,
		ActivitySettingDescriptors $descriptors,
	): array
	{
		$previousActivities = self::readSettingActivities($previous);
		$nextActivities = self::readSettingActivities($next);
		$previousDocumentType = $documentFields->hostDocumentType($previous);
		$nextDocumentType = $documentFields->hostDocumentType($next);
		$previousSettings = [];
		$nextSettings = [];
		foreach ($nextActivities + $previousActivities as $prefix => $activity)
		{
			$isOneSided = !isset($previousActivities[$prefix], $nextActivities[$prefix]);
			if ($prefix !== '' && $isOneSided)
			{
				continue;
			}
			$previousActivity = $previousActivities[$prefix] ?? [];
			$nextActivity = $nextActivities[$prefix] ?? [];
			if (self::haveSameOwnSettings($previousActivity, $nextActivity))
			{
				continue;
			}
			$previousSettings += self::readSettings(
				$previousActivity, $settingTitles, $documentFields, $descriptors, $previousDocumentType, $prefix,
			);
			$nextSettings += self::readSettings(
				$nextActivity, $settingTitles, $documentFields, $descriptors, $nextDocumentType, $prefix,
			);
		}

		return [$previousSettings, $nextSettings];
	}

	private static function readSettingActivities(array $activity, string $prefix = ''): array
	{
		$activities = [$prefix => $activity];
		$properties = self::readArray($activity, NodesToTemplate::ELEMENT_PROPERTIES);
		$index = 0;
		$rules = $properties[ComplexActivityRules::PROPERTY] ?? null;
		foreach (ComplexActivityRules::settingExpressions($rules) as $expression)
		{
			$inner = $expression['activityData'] ?? null;
			$index++;

			if (is_array($inner))
			{
				$innerPrefix = $prefix . (self::readNullableString($inner, 'Name') ?? (string)$index) . '.';

				$activities += self::readSettingActivities($inner, $innerPrefix);
			}
		}

		if (!is_array($rules))
		{
			foreach (self::readArray($activity, NodesToTemplate::ELEMENT_CHILDREN) as $child)
			{
				$name = is_array($child) ? self::readNullableString($child, 'Name') : null;
				if ($name !== null)
				{
					$activities[$prefix . $name . '.'] = $child;
				}
			}
		}

		return $activities;
	}

	public static function haveSameOwnSettings(array $previous, array $next): bool
	{
		$serviceKeys = array_flip(self::NOT_SETTING_PROPERTIES);

		return ($previous['Type'] ?? null) === ($next['Type'] ?? null)
			&& self::isSameValue(
				array_diff_key(self::readArray($previous, 'Properties'), $serviceKeys),
				array_diff_key(self::readArray($next, 'Properties'), $serviceKeys),
			);
	}

	/**
	 * Switching a block off leaves it on the canvas but takes it out of the process, so the journal
	 * reports it as a removal, and switching it back on as an addition.
	 *
	 * @return TemplateChangeEntry[]
	 */
	private static function diffActivation(string $id, ?string $title, array $prevBlock, array $nextBlock): array
	{
		$isActivated = self::isActivated($nextBlock);
		if (self::isActivated($prevBlock) === $isActivated)
		{
			return [];
		}

		return [
			new TemplateChangeEntry(
				TemplateChangeElementType::BlockActivation,
				$id,
				$title,
				$isActivated ? TemplateChangeKind::Added : TemplateChangeKind::Removed,
			),
		];
	}

	private static function isActivated(array $block): bool
	{
		return self::readPath($block, self::ACTIVATION_PATH) !== 'N';
	}

	/**
	 * A save rewrites the whole template, so the difference asks about values rather than about their
	 * places: a state read back from the storage and a state coming from the editor carry the same keys
	 * in whatever order each of them was built, and only an empty value stays interchangeable with
	 * another empty one. A loose comparison would go further and read '1' as '01' or as true.
	 */
	public static function isSameValue(mixed $prevValue, mixed $nextValue): bool
	{
		if ($prevValue === $nextValue)
		{
			return true;
		}

		if (\CBPHelper::isEmptyValue($prevValue) && \CBPHelper::isEmptyValue($nextValue))
		{
			return true;
		}

		return self::sortKeysDeeply($prevValue) === self::sortKeysDeeply($nextValue);
	}

	public static function isEmptyHistoryValue(mixed $value): bool
	{
		if (\CBPHelper::isEmptyValue($value))
		{
			return true;
		}

		if (self::isEmptyConditionGroupValue($value))
		{
			return true;
		}

		if (!is_array($value))
		{
			return false;
		}

		foreach ($value as $key => $item)
		{
			if ($key === 'isExpanded')
			{
				continue;
			}

			if (!self::isEmptyHistoryValue($item))
			{
				return false;
			}
		}

		return true;
	}

	private static function isEmptyConditionGroupValue(mixed $value): bool
	{
		if (!is_array($value))
		{
			return false;
		}

		if (array_key_exists('field', $value))
		{
			return array_diff_key($value, array_flip(['field', 'operator', 'value', 'object'])) === []
				&& array_key_exists('operator', $value)
				&& array_key_exists('value', $value)
				&& is_string($value['operator'])
				&& (!array_key_exists('object', $value) || is_string($value['object']))
				&& is_string($value['field'])
				&& \CBPHelper::isEmptyValue($value['field']);
		}

		if (
			!array_key_exists('items', $value)
			|| !is_array($value['items'])
			|| array_diff_key($value, array_flip(['items', 'type', 'isExpanded'])) !== []
			|| (array_key_exists('type', $value) && !in_array($value['type'], ['field', 'mixed'], true))
		)
		{
			return false;
		}

		foreach ($value['items'] as $item)
		{
			if (
				!is_array($item)
				|| !array_is_list($item)
				|| count($item) !== 2
				|| !in_array($item[1], ['AND', 'OR'], true)
			)
			{
				return false;
			}

			if (!self::isEmptyConditionGroupValue($item[0]))
			{
				return false;
			}
		}

		return true;
	}

	private static function sortKeysDeeply(mixed $value): mixed
	{
		if (!is_array($value))
		{
			return $value;
		}

		$sorted = array_map(self::sortKeysDeeply(...), $value);
		ksort($sorted);

		return $sorted;
	}

	public static function getElementKind(array $block): string
	{
		$type = $block['Node']['type'] ?? null;

		return in_array($type, self::OWN_ELEMENT_KINDS, true) ? $type : self::NODE_ELEMENT_KIND;
	}

	private static function createBlockEntry(int|string $id, array $block, TemplateChangeKind $kind): TemplateChangeEntry
	{
		return new TemplateChangeEntry(
			TemplateChangeElementType::Block,
			(string)$id,
			self::getBlockTitle($block),
			$kind,
		);
	}

	private static function readPath(array $source, array $path): mixed
	{
		$value = $source;
		foreach ($path as $key)
		{
			if (!is_array($value) || !array_key_exists($key, $value))
			{
				return null;
			}

			$value = $value[$key];
		}

		return $value;
	}

	private static function readPathAsString(array $source, array $path): ?string
	{
		$value = self::readPath($source, $path);

		return is_string($value) ? $value : null;
	}

	private static function withoutPath(array $source, array $path): array
	{
		$key = array_shift($path);
		if (!array_key_exists($key, $source))
		{
			return $source;
		}

		if ($path === [])
		{
			unset($source[$key]);
		}
		elseif (is_array($source[$key]))
		{
			$source[$key] = self::withoutPath($source[$key], $path);
		}

		return $source;
	}

	public static function getBlockTitle(array $block): ?string
	{
		$title = $block[NodesToTemplate::ELEMENT_PROPERTIES][NodesToTemplate::PROPERTY_TITLE] ?? null;

		return is_string($title) && !\CBPHelper::isEmptyValue($title) ? $title : null;
	}

	private static function readArray(array $state, string $field): array
	{
		return is_array($state[$field] ?? null) ? $state[$field] : [];
	}

	private static function readNullableString(array $state, string $field): ?string
	{
		$value = $state[$field] ?? null;

		return is_string($value) ? $value : null;
	}
}
