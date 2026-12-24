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
 * Template block definitions live in the root properties, and a usage on the canvas carries a copy of its
 * definition the server builds on every save. The copy is no edit, so it is left out, and a definition is
 * compared the way the root is, its lines placed inside it. Collapsing nodes into a block and expanding it
 * back move the same nodes, so the journal tells of the operation rather than of every node and connection.
 */
final class TemplateBlocksDiffBuilder
{
	private const USAGE_TYPE = 'NodeSubWorkflowActivity';
	private const DEFINITIONS_PROPERTY = 'TemplateBlocks';
	private const DEFINITION_ID_PROPERTY = 'DefinitionId';
	private const DESCRIPTION_PROPERTY = 'Description';
	private const MATERIALIZED_PROPERTIES = [
		'Links',
		'InputNames',
		'OutputNames',
		'InputTypes',
		'Outputs',
		'MaterializationError',
	];
	private const ELEMENT_KIND = 'templateBlock';

	public function __construct(
		private readonly ?int $valueLengthLimit = TemplateChangeEntry::VALUE_LENGTH_LIMIT,
	) {}

	/**
	 * @param callable(array, array): TemplateChangeEntry[] $diffInner compares the blocks and connections of
	 *     two templates
	 * @return TemplateChangeEntry[]
	 */
	public function diff(array $prevTemplate, array $nextTemplate, callable $diffInner): array
	{
		$prevDefinitions = self::readDefinitions($prevTemplate);
		$nextDefinitions = self::readDefinitions($nextTemplate);

		$rootEntries = $diffInner(
			self::withoutMaterializedUsages($prevTemplate),
			self::withoutMaterializedUsages($nextTemplate),
		);
		$prevBlocks = TemplateChangeDiffBuilder::indexBlocksById($prevTemplate);
		$nextBlocks = TemplateChangeDiffBuilder::indexBlocksById($nextTemplate);

		$folded = [];
		$hiddenBlocks = [];
		$hiddenDefinitions = [];
		foreach ([
			[TemplateChangeOperation::Collapsed, $prevBlocks, $nextBlocks, $nextDefinitions, $prevDefinitions],
			[TemplateChangeOperation::Expanded, $nextBlocks, $prevBlocks, $prevDefinitions, $nextDefinitions],
		] as [$operation, $plainSide, $usageSide, $usageDefinitions, $plainDefinitions])
		{
			$plainBlocks = array_diff_key($plainSide, $usageSide);
			foreach (array_diff_key($usageSide, $plainSide) as $usageId => $usage)
			{
				$definitionId = self::readDefinitionId($usage);
				$definition = $definitionId === null ? null : ($usageDefinitions[$definitionId] ?? null);
				$matched = $definition === null ? null : self::matchChildren($definition, $plainBlocks);
				if ($matched === null)
				{
					continue;
				}

				$plainBlocks = array_diff_key($plainBlocks, array_flip($matched));
				$hiddenBlocks += array_fill_keys([(string)$usageId, ...$matched], true);
				if (!isset($plainDefinitions[$definitionId]))
				{
					$hiddenDefinitions[$definitionId] = true;
				}

				$title = self::readTitle($definition) ?? TemplateChangeDiffBuilder::getBlockTitle($usage);
				$folded[] = new TemplateChangeEntry(
					TemplateChangeElementType::TemplateBlock,
					$definitionId,
					$title,
					TemplateChangeKind::Updated,
					elementKind: self::ELEMENT_KIND,
					path: [self::step($definitionId, $title)],
					operation: $operation,
				);
			}
		}

		return [
			...array_values(array_filter(
				$rootEntries,
				static fn(TemplateChangeEntry $entry): bool => !self::touchesBlocks($entry, $hiddenBlocks),
			)),
			...$folded,
			...$this->diffDefinitions(
				array_diff_key($prevDefinitions, $hiddenDefinitions),
				array_diff_key($nextDefinitions, $hiddenDefinitions),
				$diffInner,
			),
		];
	}

	/**
	 * @return TemplateChangeEntry[]
	 */
	private function diffDefinitions(array $prevDefinitions, array $nextDefinitions, callable $diffInner): array
	{
		$entries = [];
		foreach ($nextDefinitions + $prevDefinitions as $id => $definition)
		{
			$id = (string)$id;
			$prev = $prevDefinitions[$id] ?? null;
			$next = $nextDefinitions[$id] ?? null;
			$title = self::readTitle($next ?? []) ?? self::readTitle($prev ?? []);

			if ($prev === null || $next === null)
			{
				$entries[] = self::definitionEntry(
					$id,
					$title,
					$prev === null ? TemplateChangeKind::Added : TemplateChangeKind::Removed,
				);

				continue;
			}

			$prevTitle = self::readTitle($prev);
			if (!TemplateChangeDiffBuilder::isSameValue($prevTitle, $title))
			{
				$entries[] = self::definitionEntry(
					$id,
					$title,
					TemplateChangeKind::Updated,
					$prevTitle,
					TemplateChangeOperation::Renamed,
				);
			}

			$descriptionEntry = $this->diffDescription($id, $title, $prev, $next);
			if ($descriptionEntry !== null)
			{
				$entries[] = $descriptionEntry;
			}

			foreach ($diffInner(self::asTemplate($prev), self::asTemplate($next)) as $entry)
			{
				$entries[] = self::placeInside($entry, $id, $title);
			}
		}

		return $entries;
	}

	private function diffDescription(string $id, ?string $title, array $prev, array $next): ?TemplateChangeEntry
	{
		$prevDescription = self::readDescription($prev);
		$nextDescription = self::readDescription($next);
		$isUnchanged = TemplateChangeDiffBuilder::isSameValue($prevDescription, $nextDescription)
			|| (
				TemplateChangeDiffBuilder::isEmptyHistoryValue($prevDescription)
				&& TemplateChangeDiffBuilder::isEmptyHistoryValue($nextDescription)
			)
		;
		if ($isUnchanged)
		{
			return null;
		}

		return new TemplateChangeEntry(
			TemplateChangeElementType::BlockSetting,
			$id,
			$title,
			TemplateChangeKind::Updated,
			$prevDescription,
			$nextDescription,
			Loc::getMessage('BIZPROC_TEMPLATE_CHANGE_TEMPLATE_BLOCK_DESCRIPTION') ?? self::DESCRIPTION_PROPERTY,
			self::DESCRIPTION_PROPERTY,
			valueLengthLimit: $this->valueLengthLimit,
			elementKind: self::ELEMENT_KIND,
			path: [self::step($id, $title)],
		);
	}

	private static function readDescription(array $definition): ?string
	{
		$description = $definition[self::DESCRIPTION_PROPERTY] ?? null;

		return is_string($description) ? $description : null;
	}

	private static function placeInside(
		TemplateChangeEntry $entry,
		string $definitionId,
		?string $title,
	): TemplateChangeEntry
	{
		$path = $entry->path;
		$isNodeLine = $entry->elementId !== null && $entry->elementType !== TemplateChangeElementType::Connection;
		if ($isNodeLine && ($path[0]['type'] ?? null) !== TemplateChangeElementType::Block->value)
		{
			array_unshift($path, [
				'type' => $entry->elementKind ?? TemplateChangeElementType::Block->value,
				'id' => $entry->elementId,
				'title' => $entry->elementTitle,
			]);
		}

		return $entry->withPlace(
			[self::step($definitionId, $title), ...$path],
			implode(
				RulesDiffBuilder::PLACE_SEPARATOR,
				array_filter([$title, $entry->elementTitle], static fn(?string $part): bool => $part !== null),
			),
		);
	}

	private static function definitionEntry(
		string $id,
		?string $title,
		TemplateChangeKind $kind,
		?string $oldTitle = null,
		?TemplateChangeOperation $operation = null,
	): TemplateChangeEntry
	{
		return new TemplateChangeEntry(
			TemplateChangeElementType::TemplateBlock,
			$id,
			$title,
			$kind,
			$oldTitle,
			$operation === null ? null : $title,
			elementKind: self::ELEMENT_KIND,
			path: [self::step($id, $title)],
			operation: $operation,
		);
	}

	/**
	 * A node keeps its id when it is collapsed and gets a new one when it is expanded, its type and title
	 * staying the same, so the nodes of the definition are found by id first and by both of them after.
	 *
	 * @return string[]|null ids of the plain blocks the definition holds, null unless it holds every one
	 *     of its nodes
	 */
	private static function matchChildren(array $definition, array $plainBlocks): ?array
	{
		$children = $definition[NodesToTemplate::ELEMENT_CHILDREN] ?? null;
		if (!is_array($children) || $children === [])
		{
			return null;
		}

		$matched = [];
		foreach ($children as $child)
		{
			$id = TemplateChangeDiffBuilder::getBlockId($child);
			if ($id === null)
			{
				return null;
			}
			if (!isset($plainBlocks[$id]))
			{
				$id = self::findAlike($child, $plainBlocks);
			}
			if ($id === null)
			{
				return null;
			}

			$matched[] = $id;
			unset($plainBlocks[$id]);
		}

		return $matched;
	}

	private static function findAlike(array $child, array $blocks): ?string
	{
		$title = TemplateChangeDiffBuilder::getBlockTitle($child);
		foreach ($blocks as $id => $block)
		{
			if (($block['Type'] ?? null) === ($child['Type'] ?? null)
				&& TemplateChangeDiffBuilder::getBlockTitle($block) === $title
			)
			{
				return (string)$id;
			}
		}

		return null;
	}

	private static function touchesBlocks(TemplateChangeEntry $entry, array $blockIds): bool
	{
		if ($blockIds === [])
		{
			return false;
		}

		if ($entry->elementType !== TemplateChangeElementType::Connection)
		{
			return $entry->elementType === TemplateChangeElementType::Block
				&& in_array($entry->kind, [TemplateChangeKind::Added, TemplateChangeKind::Removed], true)
				&& isset($blockIds[(string)$entry->elementId]);
		}

		foreach (explode('>', (string)$entry->settingKey) as $end)
		{
			if (isset($blockIds[strstr($end . NodesToTemplate::LINK_DELIMITER, NodesToTemplate::LINK_DELIMITER, true)]))
			{
				return true;
			}
		}

		return false;
	}

	private static function readDefinitions(array $template): array
	{
		$definitions = $template[0][NodesToTemplate::ELEMENT_PROPERTIES][self::DEFINITIONS_PROPERTY] ?? null;

		return is_array($definitions) ? array_filter($definitions, 'is_array') : [];
	}

	private static function readDefinitionId(array $block): ?string
	{
		$id = $block[NodesToTemplate::ELEMENT_PROPERTIES][self::DEFINITION_ID_PROPERTY] ?? null;

		return ($block['Type'] ?? null) === self::USAGE_TYPE && is_string($id) && $id !== '' ? $id : null;
	}

	private static function readTitle(array $definition): ?string
	{
		$title = $definition['Title'] ?? null;

		return is_string($title) && !\CBPHelper::isEmptyValue($title) ? $title : null;
	}

	private static function asTemplate(array $definition): array
	{
		$children = $definition[NodesToTemplate::ELEMENT_CHILDREN] ?? null;
		$links = $definition['Links'] ?? null;

		return [[
			NodesToTemplate::ELEMENT_PROPERTIES => ['Links' => is_array($links) ? $links : []],
			NodesToTemplate::ELEMENT_CHILDREN => is_array($children) ? $children : [],
		]];
	}

	private static function withoutMaterializedUsages(array $template): array
	{
		foreach ($template[0][NodesToTemplate::ELEMENT_CHILDREN] ?? [] as $index => $block)
		{
			if (!is_array($block) || ($block['Type'] ?? null) !== self::USAGE_TYPE)
			{
				continue;
			}

			unset($block[NodesToTemplate::ELEMENT_CHILDREN]);
			foreach (self::MATERIALIZED_PROPERTIES as $property)
			{
				unset($block[NodesToTemplate::ELEMENT_PROPERTIES][$property]);
			}
			$template[0][NodesToTemplate::ELEMENT_CHILDREN][$index] = $block;
		}

		return $template;
	}

	private static function step(string $id, ?string $title): array
	{
		return ['type' => TemplateChangeElementType::TemplateBlock->value, 'id' => $id, 'title' => $title];
	}
}
