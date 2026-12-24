<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator;

use Bitrix\Bizproc\Activity\ReturnPropertiesResolver;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\BizprocDesigner\Internal\Entity\NodeType;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentBlock;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentComplexConstruction;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\Draft;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Enum\GraphErrorCode;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Error\GraphError;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Graph\AncestorIndex;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Result\AgentWorkflowValidationResult;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class ConvertedOutputReferenceChecker
{
	private const EXPRESSION_OPENING = '{=';
	private const OPTIONAL_RETURN_MARKERS = ['FilterReturnPropertiesMap', 'ValueReturnProperties'];
	private const FIELD_CONDITION_SETTING = 'fieldcondition';
	private const TRIGGER_DOCUMENT_OUTPUT = 'ReturnDocument';
	private const LOGGER_ID = 'bizprocdesigner.aiassistant.block_catalog';
	private const LOG_FINDINGS_MAX_COUNT = 16;
	private const LOG_VALUE_MAX_LENGTH = 128;
	private const MAX_REPORTED_ISSUES = 100;
	private const MAX_REPORTED_ALLOWED_OUTPUTS = 20;
	private const NAMED_ACTION_TYPES = [
		AgentComplexConstruction::TYPE_ACTION,
		AgentComplexConstruction::TYPE_BASE_SETTINGS,
	];
	private const MAX_REPORTED_NAME_PATHS = 20;

	public function __construct(private ?LoggerInterface $logger = null)
	{
	}

	public function check(
		AgentWorkflowValidationResult $accepted,
		Draft $draft,
		mixed $submittedBlocks,
		?ValidationContext $context,
	): Result
	{
		if (!is_array($submittedBlocks))
		{
			return $accepted;
		}

		$submittedById = [];
		$positionById = [];
		foreach ($submittedBlocks as $position => $block)
		{
			$id = is_array($block) ? ($block['id'] ?? null) : null;
			if (is_string($id) && $id !== '' && !isset($submittedById[$id]))
			{
				$submittedById[$id] = $block;
				$positionById[$id] = $position;
			}
		}

		$catalog = $this->buildCatalog($draft, $submittedById, $positionById);
		$index = AncestorIndex::fromGraph($submittedBlocks, $accepted->connections->toArray());
		$processDocumentFields = self::processDocumentFieldIds($context);
		$documentTriggers = $processDocumentFields === null ? [] : self::documentTriggersOf($catalog);

		$errors = [];
		$warnings = [];
		$findings = [];
		$adjudicatedPaths = [];
		$reported = [];
		$omittedErrors = 0;
		$omittedWarnings = 0;

		foreach ($this->duplicateNameErrors($draft, $catalog, $submittedById, $positionById) as $duplicate)
		{
			self::collect($errors, $omittedErrors, $duplicate);
		}

		foreach ($submittedBlocks as $position => $block)
		{
			$consumerId = is_array($block) ? ($block['id'] ?? null) : null;
			if (!is_string($consumerId) || $consumerId === '')
			{
				continue;
			}

			$acceptedBlock = $accepted->blocks->getById($consumerId);
			$isUnchanged = $acceptedBlock !== null && $this->isUnchanged($acceptedBlock, $context);
			$judgesProcessDocument = $processDocumentFields !== null && !($catalog[$consumerId]['isTrigger'] ?? false);

			$conditionReferences = [];
			$hintedPaths = [];
			$processDocumentFieldUses = $judgesProcessDocument
				? [...self::fieldConditionFieldsIn($block['settings'] ?? null, "blocks.{$position}.settings")]
				: []
			;
			$conditionFields = self::conditionFieldsIn($block['rules'] ?? null, "blocks.{$position}.rules");
			foreach ($conditionFields as [$fieldPath, $object, $fieldId])
			{
				$hint = self::conditionFieldHint($fieldPath, $object, $fieldId, $catalog, $index);
				if ($hint !== null)
				{
					$hintedPaths["{$fieldPath}.object"] = true;
					$hintedPaths["{$fieldPath}.fieldId"] = true;
					if ($isUnchanged)
					{
						self::collect($warnings, $omittedWarnings, $hint);
					}
					else
					{
						self::collect($errors, $omittedErrors, $hint);
					}

					continue;
				}

				if ($object === SourceType::DocumentField)
				{
					if ($judgesProcessDocument)
					{
						$processDocumentFieldUses[] = ["{$fieldPath}.fieldId", $fieldId, false];
					}

					continue;
				}

				$source = SourceType::getObjectSourceType($object, $fieldId);
				if (($source[0] ?? null) !== SourceType::Activity)
				{
					continue;
				}

				$sourceId = (string)$source[1];
				$output = (string)$source[2];
				$conditionReferences[] = [
					"{$fieldPath}.object",
					$sourceId,
					str_starts_with($output, "{$sourceId}:") ? mb_substr($output, mb_strlen($sourceId) + 1) : $output,
					"{$fieldPath}.fieldId",
				];
			}

			foreach ($processDocumentFieldUses as [$fieldPath, $fieldId, $isFieldCondition])
			{
				$field = (string)(SourceType::getObjectSourceType(SourceType::DocumentField, $fieldId)[1] ?? $fieldId);
				if (in_array($field, $processDocumentFields, true))
				{
					continue;
				}

				$issue = self::processDocumentFieldIssue(
					$fieldPath,
					$field,
					self::nearestAncestorOf($consumerId, $documentTriggers, $index),
					$isUnchanged,
					$isFieldCondition,
					mb_strtolower((string)($block['type'] ?? '')) === 'whileactivity',
				);
				if ($isUnchanged)
				{
					self::collect($warnings, $omittedWarnings, $issue);
				}
				else
				{
					self::collect($errors, $omittedErrors, $issue);
				}
			}

			foreach (['settings' => false, 'rules' => true] as $field => $isRule)
			{
				$references = [...self::referencesIn($block[$field] ?? null, "blocks.{$position}.{$field}")];
				foreach ($isRule ? [...$references, ...$conditionReferences] : $references as $reference)
				{
					[$path, $sourceId, $output, $outputPath] = $reference;
					if (isset($hintedPaths[$path]))
					{
						continue;
					}

					if ($this->isDanglingPublishedName($sourceId, $catalog, $index, $context))
					{
						$key = GraphErrorCode::ExpressionBlockUnknown->value . "\0{$consumerId}\0{$sourceId}";
						if (!isset($reported[$key]))
						{
							$reported[$key] = true;
							self::collect($warnings, $omittedWarnings, GraphError::at(
								$path,
								"{$path} addresses a name the published template carried and the graph no longer has",
								GraphErrorCode::ExpressionBlockUnknown,
							));
						}

						continue;
					}

					[$error, $isAdjudicated] = $this->judge(
						$consumerId,
						$path,
						$outputPath,
						$sourceId,
						$output,
						$isRule,
						$isUnchanged,
						$catalog,
						$index,
						$context,
					);

					$adjudicatedPaths[$path] = ($adjudicatedPaths[$path] ?? true) && $isAdjudicated;
					if ($error === null)
					{
						continue;
					}

					$code = $error->getCustomData()['errorCode'] ?? null;
					$key = $code . "\0{$consumerId}\0{$sourceId}"
						. ($code === GraphErrorCode::ExpressionOutputsUnknown->value ? '' : "\0{$output}")
						. ($outputPath === $path ? '' : "\0field")
					;
					if (isset($reported[$key]))
					{
						continue;
					}

					$reported[$key] = true;
					if (
						$code === GraphErrorCode::ExpressionOutputsUnknown->value
						|| $code === GraphErrorCode::ExpressionOutputStale->value
					)
					{
						self::collect($warnings, $omittedWarnings, $error);
						if ($code === GraphErrorCode::ExpressionOutputStale->value)
						{
							$findings[] = [$code, $consumerId, $sourceId, $output];
						}

						continue;
					}

					self::collect($errors, $omittedErrors, $error);
					if ($code === GraphErrorCode::ExpressionOutputUnknown->value)
					{
						$findings[] = [$code, $consumerId, $sourceId, $output];
					}
				}
			}
		}

		$this->report($findings, $context);

		if ($errors !== [])
		{
			if ($omittedErrors > 0)
			{
				$errors[] = GraphError::unaddressed(
					"{$omittedErrors} more problems with expression references are not listed",
					GraphErrorCode::GraphElementInvalid,
				);
			}

			$failed = new Result();
			$failed->addErrors($errors);

			return $failed;
		}

		$kept = array_values(array_filter(
			$accepted->warnings,
			static fn(Error $warning): bool => !(
				($warning->getCustomData()['errorCode'] ?? null) === GraphErrorCode::ExpressionOutputsUnknown->value
				&& ($adjudicatedPaths[$warning->getCode()] ?? false)
			),
		));

		if ($omittedWarnings > 0)
		{
			$warnings[] = GraphError::unaddressed(
				"{$omittedWarnings} more expression references with unverified outputs are not listed",
				GraphErrorCode::ExpressionOutputsUnknown,
			);
		}

		return $accepted->withWarnings([...$kept, ...$warnings]);
	}

	private static function collect(array &$issues, int &$omitted, Error $issue): void
	{
		if (count($issues) < self::MAX_REPORTED_ISSUES)
		{
			$issues[] = $issue;

			return;
		}

		$omitted++;
	}

	private function isDanglingPublishedName(
		string $sourceId,
		array $catalog,
		AncestorIndex $index,
		?ValidationContext $context,
	): bool
	{
		return !isset($catalog[$sourceId])
			&& isset(($context?->baselinePublishedNames ?? [])[$sourceId])
			&& !$index->hasBlock($sourceId)
			&& $index->ruleNameOwners($sourceId) === []
			&& $index->filterOwnerOf($sourceId) === null
		;
	}

	private function judge(
		string $consumerId,
		string $path,
		string $outputPath,
		string $sourceId,
		string $output,
		bool $isRule,
		bool $isUnchanged,
		array $catalog,
		AncestorIndex $index,
		?ValidationContext $context,
	): array
	{
		$entry = $catalog[$sourceId] ?? null;
		if ($entry === null)
		{
			if (!$isRule)
			{
				return [null, false];
			}

			if (self::isFilterAddress($consumerId, $path, $sourceId, $index))
			{
				return [null, false];
			}

			$hostId = $index->hasBlock($sourceId) ? null : $index->ownerOf($sourceId);
			if (
				$hostId === null
				&& !$index->hasBlock($sourceId)
				&& !isset(($context?->baseline->addressedBlockIds() ?? [])[$sourceId])
				&& !isset(($context?->baselinePublishedNames ?? [])[$sourceId])
			)
			{
				$filterHostId = $index->filterOwnerOf($sourceId);
				$filterHint = $outputPath === $path
					? "address them as {=$filterHostId:$sourceId} or {=$filterHostId:{$sourceId}_all}"
					: "set the field as {\"object\":\"$filterHostId\",\"fieldId\":\"$sourceId\"}"
						. " or {\"object\":\"$filterHostId\",\"fieldId\":\"{$sourceId}_all\"}"
				;

				return [
					GraphError::at(
						$path,
						$filterHostId === null
							? "{$path} addresses a block the graph does not carry"
							: "{$path} addresses a filter id, which is no source of an expression:"
								. " the results of a filter belong to its complex node, {$filterHint}",
						GraphErrorCode::ExpressionBlockUnknown,
					),
					false,
				];
			}

			if ($hostId !== null && $hostId !== $consumerId && !$index->isAncestorOf($hostId, $consumerId))
			{
				return [self::notAncestor($path), false];
			}

			return [null, false];
		}

		$ownerId = $entry['owner'];
		if (
			$isRule
			&& $ownerId !== $sourceId
			&& $ownerId !== $consumerId
			&& !$index->isAncestorOf($ownerId, $consumerId)
		)
		{
			return [self::notAncestor($path), true];
		}

		if (self::namesOutput($output, $entry['outputs']))
		{
			return [null, true];
		}

		if (!$entry['authoritative'])
		{
			return [
				GraphError::at(
					$outputPath,
					"{$outputPath} the outputs of the block it addresses cannot be listed before the graph is saved",
					GraphErrorCode::ExpressionOutputsUnknown,
				),
				true,
			];
		}

		$details = ['allowedOutputs' => array_slice($entry['outputs'], 0, self::MAX_REPORTED_ALLOWED_OUTPUTS)];
		foreach ($entry['children'] as $childName)
		{
			if (!self::namesOutput($output, $catalog[$childName]['outputs']))
			{
				continue;
			}

			if (
				$index->ruleNameOwners($childName) !== []
				|| isset(($context?->baselinePublishedNames ?? [])[$childName])
			)
			{
				if ($outputPath === $path)
				{
					$details['suggestedReference'] = '{=' . $childName . ':' . $output . '}';
				}
				else
				{
					$details['suggestedField'] = ['object' => $childName, 'fieldId' => $output];
				}

				break;
			}

			$namePaths = self::unnamedActionPaths($entry['unnamedActions'], $catalog[$childName]['type']);
			if ($namePaths !== [])
			{
				$details['actionNamePaths'] = $namePaths;

				break;
			}
		}

		$hint = isset($details['actionNamePaths'])
			? '; the action that produces it has no name: set one at details.actionNamePaths'
				. ($outputPath === $path
					? ' and address the output as {=<name>:<output>}'
					: ' and set the object of the condition field to that name'
				)
			: ''
		;

		if ($isUnchanged)
		{
			return [
				GraphError::at(
					$outputPath,
					"{$outputPath} addresses an output the block it names no longer has{$hint}",
					GraphErrorCode::ExpressionOutputStale,
					$details,
				),
				true,
			];
		}

		return [
			GraphError::at(
				$outputPath,
				"{$outputPath} addresses an output the block it names does not have{$hint}",
				GraphErrorCode::ExpressionOutputUnknown,
				$details,
			),
			true,
		];
	}

	private static function unnamedActionPaths(array $unnamedActions, string $childType): array
	{
		$matching = array_filter(
			$unnamedActions,
			static fn(array $action): bool => $action['type'] === $childType,
		);
		$paths = array_column($matching !== [] ? $matching : $unnamedActions, 'path');

		return array_slice($paths, 0, self::MAX_REPORTED_NAME_PATHS);
	}

	private static function isFilterAddress(
		string $consumerId,
		string $path,
		string $sourceId,
		AncestorIndex $index,
	): bool
	{
		return $index->filterOwnerOf($sourceId) === $consumerId
			&& preg_match('/\.constructions\.\d+\.action\.document$/D', $path) === 1
		;
	}

	private static function notAncestor(string $path): Error
	{
		return GraphError::at(
			$path,
			"{$path} addresses a block that does not run before this one",
			GraphErrorCode::ExpressionBlockNotAncestor,
		);
	}

	private function duplicateNameErrors(
		Draft $draft,
		array $catalog,
		array $submittedById,
		array $positionById,
	): array
	{
		$holders = [];
		foreach ($draft->blocks as $block)
		{
			$holders[$block->id][] = [$block->id, null];
			self::collectChildNameHolders($block->activityData->children ?? [], $block->id, $holders);
		}

		$errors = [];
		foreach ($holders as $name => $holderList)
		{
			if (count($holderList) < 2)
			{
				continue;
			}

			$name = (string)$name;
			$path = self::duplicateNamePath($name, $holderList, $catalog, $submittedById, $positionById);
			$message = "the name '{$name}' is carried by more than one activity of the template:"
				. ' give the action a name of its own'
			;
			$errors[] = $path === null
				? GraphError::unaddressed($message, GraphErrorCode::GraphElementInvalid)
				: GraphError::at($path, "{$path} {$message}", GraphErrorCode::GraphElementInvalid)
			;
		}

		return $errors;
	}

	private static function collectChildNameHolders(array $children, string $hostId, array &$holders): void
	{
		foreach ($children as $child)
		{
			if (!is_array($child))
			{
				continue;
			}

			$name = $child['Name'] ?? null;
			if (is_string($name) && $name !== '')
			{
				$holders[$name][] = [$hostId, self::normalizedType($child['Type'] ?? null)];
			}

			if (is_array($child['Children'] ?? null))
			{
				self::collectChildNameHolders($child['Children'], $hostId, $holders);
			}
		}
	}

	private static function duplicateNamePath(
		string $name,
		array $holderList,
		array $catalog,
		array $submittedById,
		array $positionById,
	): ?string
	{
		$countsByHost = [];
		$typesByHost = [];
		foreach ($holderList as [$hostId, $type])
		{
			$countsByHost[$hostId] = ($countsByHost[$hostId] ?? 0) + 1;
			if ($type !== null)
			{
				$typesByHost[$hostId] ??= $type;
			}
		}

		$explicitPaths = [];
		foreach ($countsByHost as $hostId => $count)
		{
			$hostId = (string)$hostId;
			$explicitPath = null;
			$basePath = 'blocks.' . ($positionById[$hostId] ?? 0) . '.rules';
			foreach (self::actionsOf($submittedById[$hostId]['rules'] ?? null, $basePath) as $action)
			{
				if ($action['name'] === $name)
				{
					$explicitPath = $action['path'];

					break;
				}
			}

			if ($explicitPath !== null && $count === 1)
			{
				$explicitPaths[] = $explicitPath;

				continue;
			}

			$type = $typesByHost[$hostId] ?? null;
			$paths = $type === null ? [] : self::unnamedActionPaths($catalog[$hostId]['unnamedActions'] ?? [], $type);
			if ($paths !== [])
			{
				return $paths[0];
			}
		}

		return $explicitPaths[0] ?? null;
	}

	private function buildCatalog(Draft $draft, array $submittedById, array $positionById): array
	{
		$catalog = [];
		foreach ($draft->blocks as $block)
		{
			$isFallback = $block->type === NodeType::Complex
				&& $block->activityData->children === null
				&& ($submittedById[$block->id]['rules'] ?? []) !== []
			;

			try
			{
				$activity = $block->activityData->toArray();
				$outputs = self::outputIdsOf(ReturnPropertiesResolver::resolve($activity));
				$isAuthoritative = !$isFallback
					&& ($block->type === NodeType::Complex
						? !self::hasFilterWithoutReturnProperty($activity)
						: !self::hasUnexpandedMarker($activity))
				;
			}
			catch (\Throwable)
			{
				$outputs = [];
				$isAuthoritative = false;
			}

			$catalog[$block->id] = [
				'outputs' => $outputs,
				'authoritative' => $isAuthoritative,
				'isTrigger' => $block->type === NodeType::Trigger,
				'owner' => $block->id,
				'children' => [],
				'type' => '',
				'unnamedActions' => self::unnamedActionsOf(
					$submittedById[$block->id]['rules'] ?? null,
					'blocks.' . ($positionById[$block->id] ?? 0) . '.rules',
				),
			];
		}

		foreach ($draft->blocks as $block)
		{
			$this->addChildren(
				$block->activityData->children ?? [],
				$block->id,
				$catalog[$block->id]['authoritative'],
				$catalog,
			);
		}

		return $catalog;
	}

	private static function hasFilterWithoutReturnProperty(array $activity): bool
	{
		$properties = is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [];
		$map = is_array($properties['FilterReturnPropertiesMap'] ?? null)
			? $properties['FilterReturnPropertiesMap']
			: []
		;
		foreach (is_array($properties['FilterSettings'] ?? null) ? $properties['FilterSettings'] : [] as $filter)
		{
			$filterId = is_array($filter) ? ($filter['id'] ?? null) : null;
			if (is_string($filterId) && $filterId !== '' && !isset($map[$filterId]))
			{
				return true;
			}
		}

		return false;
	}

	private static function unnamedActionsOf(mixed $rules, string $basePath): array
	{
		$unnamed = [];
		foreach (self::actionsOf($rules, $basePath) as $action)
		{
			if ($action['name'] === '')
			{
				$unnamed[] = ['path' => $action['path'], 'type' => $action['type']];
			}
		}

		return $unnamed;
	}

	/**
	 * @return \Generator<int, array{path: string, type: string, name: string}> every action of the rules, its
	 *         path being the one of its `name` field
	 */
	private static function actionsOf(mixed $rules, string $basePath): \Generator
	{
		foreach (is_array($rules) ? $rules : [] as $portId => $portRules)
		{
			foreach (is_array($portRules) ? $portRules : [] as $ruleKey => $rule)
			{
				$constructions = is_array($rule) ? ($rule['constructions'] ?? null) : null;
				foreach (is_array($constructions) ? $constructions : [] as $constructionKey => $construction)
				{
					$type = is_array($construction) ? ($construction['type'] ?? null) : null;
					$action = in_array($type, self::NAMED_ACTION_TYPES, true) ? ($construction[$type] ?? null) : null;
					if (!is_array($action))
					{
						continue;
					}

					yield [
						'path' => "{$basePath}.{$portId}.{$ruleKey}.constructions.{$constructionKey}.{$type}.name",
						'type' => self::normalizedType($action['activityCode'] ?? null),
						'name' => is_string($action['name'] ?? null) ? $action['name'] : '',
					];
				}
			}
		}
	}

	private static function normalizedType(mixed $type): string
	{
		$lowered = mb_strtolower(is_string($type) ? trim($type) : '');

		return str_starts_with($lowered, 'cbp') ? mb_substr($lowered, 3) : $lowered;
	}

	private static function hasUnexpandedMarker(array $activity): bool
	{
		$description = \CBPRuntime::getRuntime()->getActivityDescription((string)($activity['Type'] ?? ''));
		foreach ((array)($description['ADDITIONAL_RESULT'] ?? []) as $markerKey)
		{
			if (
				is_string($markerKey)
				&& !in_array($markerKey, self::OPTIONAL_RETURN_MARKERS, true)
				&& !is_array($activity['Properties'][$markerKey] ?? null)
			)
			{
				return true;
			}
		}

		return false;
	}

	private function addChildren(array $children, string $hostId, bool $isAuthoritative, array &$catalog): void
	{
		foreach ($children as $child)
		{
			if (!is_array($child))
			{
				continue;
			}

			$name = $child['Name'] ?? null;
			$returnProperties = $child['ReturnProperties'] ?? null;
			if (is_string($name) && $name !== '' && !isset($catalog[$name]))
			{
				$catalog[$name] = [
					'outputs' => self::outputIdsOf(is_array($returnProperties) ? $returnProperties : []),
					'authoritative' => $isAuthoritative && is_array($returnProperties),
					'owner' => $hostId,
					'children' => [],
					'type' => self::normalizedType($child['Type'] ?? null),
					'unnamedActions' => [],
				];
				$catalog[$hostId]['children'][] = $name;
			}

			if (is_array($child['Children'] ?? null))
			{
				$this->addChildren($child['Children'], $hostId, $isAuthoritative, $catalog);
			}
		}
	}

	private static function outputIdsOf(array $returnProperties): array
	{
		$ids = [];
		foreach ($returnProperties as $key => $property)
		{
			$id = is_array($property) && is_string($property['Id'] ?? null) && $property['Id'] !== ''
				? $property['Id']
				: (string)$key
			;
			$ids[$id] = true;
		}

		return array_map('strval', array_keys($ids));
	}

	private static function namesOutput(string $field, array $outputs): bool
	{
		if (in_array($field, $outputs, true))
		{
			return true;
		}

		$head = strstr($field, '.', true);

		return $head !== false && in_array($head, $outputs, true);
	}

	private function isUnchanged(AgentBlock $block, ?ValidationContext $context): bool
	{
		if ($context === null)
		{
			return false;
		}

		foreach ([$context->handed, $context->baseline] as $projection)
		{
			$known = $projection->match($block->id, $block->type);
			if (
				$known !== null
				&& $known->settings->toArray() === $block->settings->toArray()
				&& $known->rules?->toArray() === $block->rules?->toArray()
			)
			{
				return true;
			}
		}

		return false;
	}

	private static function referencesIn(mixed $value, string $path): \Generator
	{
		if (is_array($value))
		{
			foreach ($value as $key => $item)
			{
				$itemPath = "{$path}.{$key}";
				yield from self::expressionsIn((string)$key, $itemPath);
				yield from self::referencesIn($item, $itemPath);
			}

			return;
		}

		if (is_string($value))
		{
			yield from self::expressionsIn($value, $path);
		}
	}

	private static function expressionsIn(string $text, string $path): \Generator
	{
		if (!str_contains($text, self::EXPRESSION_OPENING))
		{
			return;
		}

		foreach (\CBPActivity::findExpressions($text) as $expression)
		{
			$source = SourceType::getObjectSourceType((string)$expression['object'], (string)$expression['field']);
			if (($source[0] ?? null) === SourceType::Activity)
			{
				yield [$path, (string)($source[1] ?? ''), (string)($source[2] ?? ''), $path];
			}
		}
	}

	private static function conditionFieldsIn(mixed $rules, string $basePath): \Generator
	{
		foreach (is_array($rules) ? $rules : [] as $portId => $portRules)
		{
			foreach (is_array($portRules) ? $portRules : [] as $ruleKey => $rule)
			{
				$constructions = is_array($rule) ? ($rule['constructions'] ?? null) : null;
				foreach (is_array($constructions) ? $constructions : [] as $constructionKey => $construction)
				{
					$type = is_array($construction) ? ($construction['type'] ?? null) : null;
					$constructionPath = "{$basePath}.{$portId}.{$ruleKey}.constructions.{$constructionKey}";
					$rows = [];
					if ($type === AgentComplexConstruction::TYPE_CONDITION)
					{
						$rows["{$constructionPath}.condition"] = $construction['condition'] ?? null;
					}
					elseif ($type === AgentComplexConstruction::TYPE_LOOP)
					{
						$loopRows = $construction['loop']['conditions'] ?? null;
						foreach (is_array($loopRows) ? $loopRows : [] as $rowKey => $row)
						{
							$rows["{$constructionPath}.loop.conditions.{$rowKey}"] = $row;
						}
					}

					foreach ($rows as $rowPath => $row)
					{
						$field = is_array($row) ? ($row['field'] ?? null) : null;
						$object = is_array($field) ? ($field['object'] ?? null) : null;
						$fieldId = is_array($field) ? ($field['fieldId'] ?? null) : null;
						if (is_string($object) && $object !== '' && is_string($fieldId) && $fieldId !== '')
						{
							yield ["{$rowPath}.field", $object, $fieldId];
						}
					}
				}
			}
		}
	}

	private static function conditionFieldHint(
		string $fieldPath,
		string $object,
		string $fieldId,
		array $catalog,
		AncestorIndex $index,
	): ?Error
	{
		foreach (['object' => $object, 'fieldId' => $fieldId] as $part => $text)
		{
			if (!str_contains($text, self::EXPRESSION_OPENING))
			{
				continue;
			}

			$suggestedField = preg_match(\CBPActivity::ValuePattern, $text, $matches) === 1
				? ['object' => $matches['object'], 'fieldId' => $matches['field']]
				: null
			;

			return GraphError::at(
				"{$fieldPath}.{$part}",
				"{$fieldPath}.{$part} holds an expression, and a condition field is no expression:"
					. ' write {=<source>:<field>} as {"object":"<source>","fieldId":"<field>"}'
					. ($suggestedField === null ? '' : ', the split field is at details.suggestedField'),
				GraphErrorCode::GraphElementInvalid,
				$suggestedField === null ? null : ['suggestedField' => $suggestedField],
			);
		}

		if (
			$object !== SourceType::Activity
			|| isset($catalog[$object])
			|| $index->hasBlock($object)
			|| $index->ruleNameOwners($object) !== []
		)
		{
			return null;
		}

		[$sourceId, $output] = array_pad(explode(':', $fieldId, 2), 2, '');
		$suggestedField = $sourceId !== '' && $output !== ''
			? ['object' => $sourceId, 'fieldId' => $output]
			: null
		;

		return GraphError::at(
			"{$fieldPath}.object",
			"{$fieldPath}.object names the kind of a source, 'Activity', and not a source: object is the id of"
				. ' the block or the name of the sub-action whose output is compared, fieldId is the id of'
				. ' that output'
				. ($suggestedField === null ? '' : ', the split field is at details.suggestedField'),
			GraphErrorCode::ExpressionBlockUnknown,
			$suggestedField === null ? null : ['suggestedField' => $suggestedField],
		);
	}

	private static function processDocumentFieldIds(?ValidationContext $context): ?array
	{
		$documentType = $context?->documentType->toBizprocComplexType();
		if ($documentType !== Workflow::getComplexType())
		{
			return null;
		}

		$fields = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($documentType);

		return is_array($fields) ? array_map('strval', array_keys($fields)) : null;
	}

	private static function documentTriggersOf(array $catalog): array
	{
		$triggers = [];
		foreach ($catalog as $id => $entry)
		{
			if (($entry['isTrigger'] ?? false) && in_array(self::TRIGGER_DOCUMENT_OUTPUT, $entry['outputs'], true))
			{
				$triggers[] = (string)$id;
			}
		}

		return $triggers;
	}

	private static function nearestAncestorOf(string $consumerId, array $candidates, AncestorIndex $index): ?string
	{
		$ancestors = array_values(array_filter(
			$candidates,
			static fn(string $candidate): bool => $index->isAncestorOf($candidate, $consumerId),
		));

		$nearest = [];
		foreach ($ancestors as $candidate)
		{
			foreach ($ancestors as $other)
			{
				if ($other !== $candidate && !$index->isAncestorOf($other, $candidate))
				{
					continue 2;
				}
			}

			$nearest[] = $candidate;
		}

		return count($nearest) === 1 ? $nearest[0] : null;
	}

	private static function fieldConditionFieldsIn(mixed $settings, string $basePath): \Generator
	{
		foreach (is_array($settings) ? $settings : [] as $settingKey => $setting)
		{
			$name = is_array($setting) ? ($setting['name'] ?? null) : null;
			$rows = is_array($setting) ? ($setting['value'] ?? null) : null;
			if (!is_string($name) || mb_strtolower($name) !== self::FIELD_CONDITION_SETTING || !is_array($rows))
			{
				continue;
			}

			foreach ($rows as $rowKey => $row)
			{
				$fieldId = is_array($row) ? ($row[0] ?? null) : null;
				if (is_string($fieldId) && $fieldId !== '')
				{
					yield ["{$basePath}.{$settingKey}.value.{$rowKey}.0", $fieldId, true];
				}
			}
		}
	}

	private static function processDocumentFieldIssue(
		string $path,
		string $fieldId,
		?string $triggerId,
		bool $isUnchanged,
		bool $isFieldCondition,
		bool $isLoop,
	): Error
	{
		$triggerField = '{"object":"<trigger id>","fieldId":"' . self::TRIGGER_DOCUMENT_OUTPUT . '.<FIELD>"}';
		$message = "{$path} names a field the document of the process does not have: a process of the WORKFLOW"
			. ' type has no document of its own, and its document carries ID alone. '
			. match (true)
			{
				$isFieldCondition && $isLoop => 'fieldcondition compares the fields of that document only, so build'
					. ' the loop as the loop construction in the rules of a complex node and compare a field of the'
					. " document a trigger returned in its loop.conditions rows with the field {$triggerField}",
				$isFieldCondition => 'fieldcondition compares the fields of that document only, so compare a field'
					. ' of the document a trigger returned by a condition construction in the rules of a node - of a'
					. " switchnode for a branch - with the field {$triggerField}",
				default => "A field of the document a trigger returned is {$triggerField}",
			}
			. ($triggerId === null ? '' : ', the field of the trigger that runs before this block is at'
				. ' details.suggestedField')
		;

		return GraphError::at(
			$path,
			$message,
			$isUnchanged ? GraphErrorCode::ExpressionOutputStale : GraphErrorCode::ExpressionOutputUnknown,
			$triggerId === null
				? null
				: ['suggestedField' => [
					'object' => $triggerId,
					'fieldId' => self::TRIGGER_DOCUMENT_OUTPUT . '.' . $fieldId,
				]],
		);
	}

	private function report(array $findings, ?ValidationContext $context): void
	{
		if ($findings === [])
		{
			return;
		}

		$unknown = 0;
		$records = [];
		foreach ($findings as [$code, $consumerId, $sourceId, $output])
		{
			$unknown += $code === GraphErrorCode::ExpressionOutputUnknown->value ? 1 : 0;
			if (count($records) < self::LOG_FINDINGS_MAX_COUNT)
			{
				$records[] = $code . ' ' . self::forLog($consumerId) . ' ' . self::forLog($sourceId . ':' . $output);
			}
		}

		$cut = count($findings) - count($records);
		if ($cut > 0)
		{
			$records[] = "... and {$cut} more";
		}

		$message = 'Agent graph expression outputs: template {templateId}, user {userId}, unknown {unknown},'
			. ' stale {stale}: {findings}'
		;
		$logContext = [
			'templateId' => (int)($context?->templateId ?? 0),
			'userId' => (int)($context?->userId ?? 0),
			'unknown' => $unknown,
			'stale' => count($findings) - $unknown,
			'findings' => implode('; ', $records),
		];

		if ($unknown > 0)
		{
			$this->getLogger()->warning($message, $logContext);

			return;
		}

		$this->getLogger()->info($message, $logContext);
	}

	private static function forLog(string $value): string
	{
		$singleLine = preg_replace('/[[:cntrl:]]+/', ' ', $value) ?? '';

		return mb_strlen($singleLine) > self::LOG_VALUE_MAX_LENGTH
			? mb_substr($singleLine, 0, self::LOG_VALUE_MAX_LENGTH) . '...'
			: $singleLine
		;
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}
}
