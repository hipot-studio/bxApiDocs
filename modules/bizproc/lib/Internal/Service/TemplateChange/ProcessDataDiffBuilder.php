<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeElementType;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeKind;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeOperation;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\ProcessData\Service\ProcessDataReferenceRewriter;
use Bitrix\Bizproc\Workflow\Template\SourceType;

final class ProcessDataDiffBuilder
{
	private const SECTIONS = [
		'PARAMETERS' => [TemplateChangeElementType::Parameter, SourceType::Parameter],
		'VARIABLES' => [TemplateChangeElementType::Variable, SourceType::Variable],
		'CONSTANTS' => [TemplateChangeElementType::Constant, SourceType::Constant],
	];
	private const INPUT_HALF_SECTION = 'PARAMETERS';
	private const PAIRED_SECTION = 'VARIABLES';

	private const TYPE = 'Type';
	private const DEFAULT = 'Default';
	private const OPTIONS = 'Options';
	private const ATTRIBUTES = [self::TYPE, self::DEFAULT, 'Required', 'Multiple', self::OPTIONS];

	private const LIST_SEPARATOR = ', ';

	private readonly ProcessDataReferenceRewriter $rewriter;

	public function __construct(
		private readonly HistoryValueFormatter $values,
		private readonly ?int $valueLengthLimit = TemplateChangeEntry::VALUE_LENGTH_LIMIT,
	)
	{
		$this->rewriter = new ProcessDataReferenceRewriter();
	}

	public function diff(array $prevState, array $nextState): ProcessDataDiff
	{
		$prevFields = self::readFields($prevState);
		$nextFields = self::readFields($nextState);

		[$keyEntries, $prevFields] = $this->diffKeys($prevFields, $nextFields);

		$entries = [];
		foreach (self::SECTIONS as $section => [$elementType])
		{
			$prevSection = $prevFields[$section];
			$nextSection = $nextFields[$section];

			foreach (array_keys($prevSection + $nextSection) as $key)
			{
				$key = (string)$key;
				if (array_key_exists($key, $keyEntries[$section]))
				{
					array_push($entries, ...$keyEntries[$section][$key]);

					continue;
				}

				if (array_key_exists($key, $prevSection) && array_key_exists($key, $nextSection))
				{
					$entries = [
						...$entries,
						...$this->diffElement(
							$elementType,
							$key,
							self::fieldOf($section, $key),
							$prevSection[$key],
							$nextSection[$key],
						),
					];

					continue;
				}

				$isAdded = array_key_exists($key, $nextSection);
				$element = $isAdded ? $nextSection[$key] : $prevSection[$key];
				$default = $this->formatAttribute(
					self::DEFAULT,
					FieldType::normalizeProperty($element),
					self::fieldOf($section, $key),
					$isAdded ? $this->values : $this->values->previous(),
				);
				$entries[] = new TemplateChangeEntry(
					$elementType,
					$key,
					self::elementTitle($element, $key),
					$isAdded ? TemplateChangeKind::Added : TemplateChangeKind::Removed,
					$isAdded ? null : $default,
					$isAdded ? $default : null,
					valueLengthLimit: $this->valueLengthLimit,
				);
			}
		}

		return new ProcessDataDiff($entries, $prevFields['TEMPLATE']);
	}

	private static function readFields(array $state): array
	{
		$fields = [];
		foreach (['TEMPLATE', ...array_keys(self::SECTIONS)] as $field)
		{
			$fields[$field] = is_array($state[$field] ?? null) ? $state[$field] : [];
		}

		return $fields;
	}

	/**
	 * @return array{0: array<string, array<string, TemplateChangeEntry[]>>, 1: array}
	 */
	private function diffKeys(array $prevFields, array $nextFields): array
	{
		$entries = array_fill_keys(array_keys(self::SECTIONS), []);

		foreach (self::SECTIONS as $section => [$elementType, $sourceType])
		{
			$added = array_diff_key($nextFields[$section], $prevFields[$section]);
			foreach (array_diff_key($prevFields[$section], $nextFields[$section]) as $key => $element)
			{
				$key = (string)$key;
				$isPair = $section === self::PAIRED_SECTION
					&& array_key_exists($key, $prevFields[self::INPUT_HALF_SECTION]);
				$isInputHalf = $section === self::INPUT_HALF_SECTION
					&& array_key_exists($key, $prevFields[self::PAIRED_SECTION]);
				$objects = $this->rewriter->referenceObjects($sourceType, $isPair);
				if ($isInputHalf || !$this->isReferenced($prevFields, $objects, $key))
				{
					continue;
				}
				if ($this->isReferenced($nextFields, $objects, $key))
				{
					continue;
				}

				$newKey = $this->findNewKey($element, $added, $nextFields, $objects);
				$rewritten = $this->rewriter->rewriteFields($prevFields, $objects, $key, $newKey);
				$usedIn = self::usedIn($prevFields['TEMPLATE'], $rewritten['TEMPLATE']);
				$prevFields = $rewritten;

				$entries[$section][$key] = [
					new TemplateChangeEntry(
						$elementType,
						$newKey ?? $key,
						self::elementTitle($element, $key),
						$newKey === null ? TemplateChangeKind::Removed : TemplateChangeKind::Updated,
						$key,
						$newKey,
						$usedIn,
						operation: $newKey === null
							? TemplateChangeOperation::KeyRemoved
							: TemplateChangeOperation::KeyRenamed,
						usedIn: $usedIn,
					),
				];
				if ($newKey !== null)
				{
					$entries[$section][$newKey] = [];
					unset($added[$newKey]);
				}
				if ($isPair)
				{
					$entries[self::INPUT_HALF_SECTION][$key] = [];
					$entries[self::INPUT_HALF_SECTION][$newKey ?? $key] = [];
				}
			}
		}

		return [$entries, $prevFields];
	}

	private function isReferenced(array $fields, array $objects, string $key): bool
	{
		return $this->rewriter->rewriteFields($fields, $objects, $key, null) !== $fields;
	}

	private function findNewKey(mixed $element, array $added, array $nextFields, array $objects): ?string
	{
		foreach ($added as $key => $candidate)
		{
			$key = (string)$key;
			if (TemplateChangeDiffBuilder::isSameValue($element, $candidate)
				&& $this->isReferenced($nextFields, $objects, $key)
			)
			{
				return $key;
			}
		}

		return null;
	}

	private static function usedIn(array $prevTemplate, array $rewrittenTemplate): ?string
	{
		$rewrittenBlocks = TemplateChangeDiffBuilder::indexBlocksById($rewrittenTemplate);

		$titles = [];
		foreach (TemplateChangeDiffBuilder::indexBlocksById($prevTemplate) as $id => $block)
		{
			if (($rewrittenBlocks[$id] ?? null) !== $block)
			{
				$titles[] = TemplateChangeDiffBuilder::getBlockTitle($block) ?? (string)$id;
			}
		}

		return $titles === [] ? null : implode(self::LIST_SEPARATOR, $titles);
	}

	/**
	 * @return TemplateChangeEntry[]
	 */
	private function diffElement(
		TemplateChangeElementType $elementType,
		string $key,
		string $field,
		mixed $prevElement,
		mixed $nextElement,
	): array
	{
		if (TemplateChangeDiffBuilder::isSameValue($prevElement, $nextElement))
		{
			return [];
		}

		$title = self::elementTitle($nextElement, $key);
		$prev = FieldType::normalizeProperty($prevElement);
		$next = FieldType::normalizeProperty($nextElement);
		$isRetyped = !TemplateChangeDiffBuilder::isSameValue($prev[self::TYPE], $next[self::TYPE]);

		$entries = [];
		foreach (self::ATTRIBUTES as $attribute)
		{
			$isSame = TemplateChangeDiffBuilder::isSameValue($prev[$attribute], $next[$attribute]);
			if ($isSame || ($attribute === self::OPTIONS && $isRetyped))
			{
				continue;
			}

			$entries[] = new TemplateChangeEntry(
				$elementType,
				$key,
				$title,
				TemplateChangeKind::Updated,
				$this->formatAttribute($attribute, $prev, $field, $this->values->previous()),
				$this->formatAttribute($attribute, $next, $field, $this->values),
				settingKey: $attribute,
				valueLengthLimit: $this->valueLengthLimit,
			);
		}

		return $entries ?: [new TemplateChangeEntry($elementType, $key, $title, TemplateChangeKind::Updated)];
	}

	private function formatAttribute(
		string $attribute,
		array $property,
		string $field,
		HistoryValueFormatter $values,
	): ?string
	{
		if ($attribute === self::TYPE)
		{
			return $property[self::TYPE] === null ? null : $values->typeName($property[self::TYPE]);
		}

		$descriptor = $attribute === self::DEFAULT
			? ['type' => $property[self::TYPE], 'options' => $property[self::OPTIONS], 'field' => $field]
			: null;
		$texts = $values->format($property[$attribute], $descriptor);

		return $texts === [] ? null : implode($attribute === self::OPTIONS ? self::LIST_SEPARATOR : "\n", $texts);
	}

	/**
	 * The field the labels of the options of a data element are kept under, see {@see HistoryValueFormatter}.
	 */
	public static function fieldOf(string $section, string $key): string
	{
		return $section . '.' . $key;
	}

	private static function elementTitle(mixed $element, string $key): string
	{
		$title = is_array($element) ? ($element['Name'] ?? null) : null;

		return is_string($title) && !\CBPHelper::isEmptyValue($title) ? $title : $key;
	}
}
