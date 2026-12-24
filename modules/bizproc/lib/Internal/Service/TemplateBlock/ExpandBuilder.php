<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Public\Service\Template\ExpressionReferenceScanner;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockInputService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockOutputService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockValueService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockUsageValueService;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Fragment\ReferenceRewriter;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\ArgumentException;

final class ExpandBuilder
{
	// Objects the engine reads without the activity Base.Field path, see ActivityRuntimePropertyGetter.
	private const NON_ACTIVITY_OBJECTS = [
		'Workflow', 'User', 'Template', SourceType::System, SourceType::Parameter, SourceType::Variable,
		SourceType::Constant, SourceType::GlobalConstant, SourceType::GlobalVariable, SourceType::DocumentField,
	];

	public function build(array $blocks, array $connections, array $definition, string $usageId,
		?\Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockValueService $valueService = null,
	): array
	{
		$byId = array_column($blocks, null, 'id');
		$usage = $byId[$usageId] ?? null;
		if ($usage === null || ($usage['activity']['Type'] ?? '') !== 'NodeSubWorkflowActivity')
		{
			throw new ArgumentException('Template block usage does not exist', 'usageId');
		}
		if (($usage['activity']['Properties']['DefinitionId'] ?? null) !== ($definition['id'] ?? null))
		{
			throw new ArgumentException('Template block definition does not match the usage', 'templateBlocks');
		}
		$inner = $definition['blocks'];
		if ($inner === [])
		{
			throw new ArgumentException('Template block has no activities', 'templateBlocks');
		}
		$activities = array_column($inner, 'activity');
		$occupied = [];
		foreach ($blocks as $block)
		{
			$this->collectNames($block['activity'], $occupied);
		}
		do
		{
			$rewritten = (new ReferenceRewriter())->rewriteTemplateBlock($activities, []);
			$names = [];
			$this->collectNameMap($activities, $rewritten['nodes'], $names);
		}
		while (array_intersect(array_values($names), array_keys($occupied)) !== []
			|| count(array_unique($names)) !== count($names));

		$contract = $definition['contract'];
		$properties = $usage['activity']['Properties'];
		$shape = TemplateBlockUsageValueService::validate($properties, $contract);
		if (!$shape->isSuccess())
		{
			$error = $shape->getErrors()[0];
			throw $this->inputIssue(['code' => $error->getCode(), 'message' => $error->getMessage(),
				'definitionId' => $definition['id'], 'usageId' => $usageId] + $error->getCustomData());
		}
		$values = $properties['InputValues'] ?? [];
		$links = array_map(static fn(array $connection): array => [
			$connection['sourceBlockId'] . ':' . $connection['sourcePortId'],
			$connection['targetBlockId'] . ':' . $connection['targetPortId'],
		], $connections);
		$connected = TemplateBlockInputService::connectedPorts($links, $usageId);
		$reachability = [];
		$outputEntries = [];
		$explicitOutputs = array_filter($contract['ControlOutputs'],
			static fn(array $port): bool => array_key_exists('Outputs', $port)) !== [];
		if ($contract['ControlInputs'] !== [] || $explicitOutputs)
		{
			$native = (new NodesToTemplate($inner, $definition['connections']))->convert()[0];
			$nativeDefinition = [
				'Id' => $definition['id'], 'Title' => $definition['title'] ?? '',
				'Children' => $native['Children'], 'Links' => $native['Properties']['Links'], 'Contract' => $contract,
			];
			$analysis = (new InputAvailabilityAnalyzer())->analyze($nativeDefinition);
			$reachability = $analysis->getData()['reachability'];
			$outputEntries = $analysis->getData()['outputEntries'];
			if (!$analysis->isSuccess())
			{
				throw $this->inputIssue($analysis->getData()['issues'][0] + ['usageId' => $usageId]);
			}
		}
		$portValues = [];
		$portDescriptors = [];
		$declaredPorts = array_column($contract['ControlInputs'], 'Id');
		// Classify activity names from this graph without consulting runtime source values.
		$literalValueService = new TemplateBlockValueService(
			static function (array $source) use ($occupied, $names): false|null {
				return $source[0] !== SourceType::Activity || isset($occupied[$source[1]]) || isset($names[$source[1]])
					|| $source[1] === TemplateBlockDefinition::INPUT_OBJECT ? false : null;
			},
		);
		$valueService ??= new TemplateBlockValueService();
		foreach ($connected as $portId)
		{
			$portInputs = TemplateBlockUsageValueService::forPort($properties, $portId);
			$portDescriptors[$portId] = TemplateBlockInputService::forPort($contract, $portId);
			foreach ($portDescriptors[$portId] as $id => $descriptor)
			{
				$resolved = $valueService->resolve($descriptor, $portInputs, $id);
				if (!$resolved->isSuccess())
				{
					$error = $resolved->getErrors()[0];
					throw $this->inputIssue([
						'code' => $error->getCode(), 'message' => $error->getMessage(),
						'definitionId' => $definition['id'], 'usageId' => $usageId,
						'parameter' => TemplateBlockUsageValueService::parameter($properties, $portId, $id),
						'portId' => $portId, 'fieldId' => $id,
					] + (array)$error->getCustomData());
				}
				$portValues[$portId][$id] = $resolved->getData()['value'];
			}
		}
		$references = [];
		foreach ((new DependencyCollector())->collectInputReferences($activities) as $reference)
		{
			$references[$reference['activityName']][] = $reference;
		}
		$inputs = [];
		foreach ($names as $before => $after)
		{
			$inputs[$after] = $this->consumerInputs($contract, $values, $portValues,
				array_values(array_intersect($connected, $reachability[$before] ?? [])),
				$references[$before] ?? [], $definition['id'], $usageId,
				($reachability[$before] ?? []) ?: $declaredPorts, $valueService, $literalValueService, $portDescriptors);
		}
		$deltaX = ($usage['position']['x'] ?? 0) - ($inner[0]['position']['x'] ?? 0);
		$deltaY = ($usage['position']['y'] ?? 0) - ($inner[0]['position']['y'] ?? 0);
		foreach ($inner as $index => &$block)
		{
			$activity = $this->rewriteInputActivities($rewritten['nodes'][$index], $inputs);
			$block['id'] = $activity['Name'];
			$block['activity'] = $activity;
			if (isset($block['node']['outputVisibility']))
			{
				$visibility = $block['node']['outputVisibility'];
				$block['node']['outputVisibility'] = $this->renameOutputOwners($visibility, $names);
			}
			$block['position']['x'] += $deltaX;
			$block['position']['y'] += $deltaY;
		}
		unset($block);

		if ($explicitOutputs)
		{
			$template = [['Name' => 'Template', 'Type' => 'NodeWorkflowActivity', 'Properties' => [
				'TemplateBlocks' => [$definition['id'] => $nativeDefinition], 'Links' => $links,
			], 'Children' => array_column($blocks, 'activity')]];
			$availability = TemplateBlockOutputService::validateAvailability($template);
			foreach ($availability->getData()['issues'] as $issue)
			{
				if ($issue['usageId'] === $usageId)
				{
					throw $this->inputIssue($issue);
				}
			}
			$outputs = $this->consumerOutputs($blocks, $contract, $values, $portValues, $connected,
				$outputEntries, $availability->getData()['reachability'][$usageId], $names,
				$definition['id'], $usageId, $valueService, $literalValueService, $portDescriptors);
		}
		else
		{
			$outputs = [];
			foreach ($contract['Outputs'] as $id => $descriptor)
			{
				$references = (new DependencyCollector())->collectInputReferences([
					['Name' => '', 'Properties' => ['Source' => $descriptor['Source']]],
				]);
				foreach ($references as &$reference)
				{
					$reference['parameter'] = 'Outputs.' . $id . '.Source';
				}
				unset($reference);
				$inputs = $this->consumerInputs($contract, $values, $portValues, $connected, $references,
					$definition['id'], $usageId, $declaredPorts, $valueService, $literalValueService, $portDescriptors);
				$source = $this->rewriteValue($descriptor['Source'], TemplateBlockDefinition::INPUT_OBJECT, $inputs);
				$source = (new ReferenceRewriter())->rewriteTemplateBlock([
					['Name' => '', 'Properties' => ['Source' => $source]],
				], [], $names)['nodes'][0]['Properties']['Source'];
				$outputs[$usageId . ':' . $id] = $source;
			}
		}
		$remaining = [];
		foreach ($blocks as $block)
		{
			if ($block['id'] !== $usageId)
			{
				$block['activity'] = $explicitOutputs
					? $this->rewriteOutputActivities($block['activity'], $usageId, $outputs)
					: $this->rewriteActivity($block['activity'], $usageId, $outputs);
				$remaining[] = $block;
			}
		}
		$inputPorts = array_column($contract['ControlInputs'], 'Targets', 'Id');
		$outputPorts = array_column($contract['ControlOutputs'], 'Sources', 'Id');
		$expandedConnections = [];
		$connectionIds = [];
		foreach ($connections as $connection)
		{
			$sources = [$connection['sourceBlockId'] . ':' . $connection['sourcePortId']];
			$targets = [$connection['targetBlockId'] . ':' . $connection['targetPortId']];
			if ($connection['sourceBlockId'] === $usageId)
			{
				$sources = $outputPorts[$connection['sourcePortId']] ?? null;
				if ($sources === null)
				{
					throw new ArgumentException('Template block output port does not exist', 'connections');
				}
				$sources = array_map(fn(string $end): string => $this->renameEnd($end, $names), $sources);
			}
			if ($connection['targetBlockId'] === $usageId)
			{
				$targets = $inputPorts[$connection['targetPortId']] ?? null;
				if ($targets === null)
				{
					throw new ArgumentException('Template block input port does not exist', 'connections');
				}
				$targets = array_map(fn(string $end): string => $this->renameEnd($end, $names), $targets);
			}
			foreach ($sources as $source)
			{
				foreach ($targets as $target)
				{
					$copy = $connection;
					[$copy['sourceBlockId'], $copy['sourcePortId']] = explode(':', $source, 2);
					[$copy['targetBlockId'], $copy['targetPortId']] = explode(':', $target, 2);
					$this->appendConnection($expandedConnections, $connectionIds, $copy);
				}
			}
		}
		foreach ($definition['connections'] as $connection)
		{
			$source = $this->renameEnd($connection['sourceBlockId'] . ':' . $connection['sourcePortId'], $names);
			$target = $this->renameEnd($connection['targetBlockId'] . ':' . $connection['targetPortId'], $names);
			[$connection['sourceBlockId'], $connection['sourcePortId']] = explode(':', $source, 2);
			[$connection['targetBlockId'], $connection['targetPortId']] = explode(':', $target, 2);
			$this->appendConnection($expandedConnections, $connectionIds, $connection);
		}

		return ['blocks' => array_merge($remaining, $inner), 'connections' => $expandedConnections];
	}

	private function consumerOutputs(
		array $blocks,
		array $contract,
		array $values,
		array $portValues,
		array $connected,
		array $outputEntries,
		array $reachability,
		array $names,
		string $definitionId,
		string $usageId,
		TemplateBlockValueService $valueService,
		TemplateBlockValueService $literalValueService,
		array &$portDescriptors,
	): array
	{
		$outputs = [];
		$descriptors = [];
		$sources = [];
		$collector = new DependencyCollector();
		$ports = array_column($contract['ControlOutputs'], null, 'Id');
		foreach ($collector->collectObjectReferences(array_column($blocks, 'activity'), $usageId) as $reference)
		{
			$field = SourceType::getObjectSourceType($usageId, $reference['fieldId'])[2];
			$id = explode('.', $field, 2)[0];
			$consumer = $reference['activityName'];
			$key = $usageId . ':' . $id;
			$first = true;
			foreach ($reachability[$consumer] ?? [] as $portId)
			{
				$descriptors[$portId] ??= TemplateBlockOutputService::forPort($contract, $portId);
				if (!array_key_exists($id, $sources[$portId] ?? []))
				{
					$source = $descriptors[$portId][$id]['Source'];
					$references = $collector->collectInputReferences([['Name' => $consumer,
						'Properties' => ['Source' => $source]]]);
					foreach ($references as &$inputReference)
					{
						$inputReference['parameter'] = (array_key_exists('Outputs', $ports[$portId])
							? 'ControlOutputs.' . $portId . '.' : '') . 'Outputs.' . $id . '.Source';
					}
					unset($inputReference);
					$entries = array_key_exists('Outputs', $ports[$portId])
						? $outputEntries[$portId] : array_column($contract['ControlInputs'], 'Id');
					$inputs = $this->consumerInputs($contract, $values, $portValues,
						array_values(array_intersect($connected, $entries)), $references, $definitionId, $usageId,
						$entries, $valueService, $literalValueService, $portDescriptors);
					$source = $this->rewriteValue($source, TemplateBlockDefinition::INPUT_OBJECT, $inputs);
					$sources[$portId][$id] = (new ReferenceRewriter())->rewriteTemplateBlock([
						['Name' => '', 'Properties' => ['Source' => $source]],
					], [], $names)['nodes'][0]['Properties']['Source'];
				}
				$source = $sources[$portId][$id];
				if (!$first && $outputs[$consumer][$key] !== $source)
				{
					throw $this->inputIssue(['code' => 'TemplateBlockOutputAmbiguous',
						'message' => 'Template block output has different sources at this consumer',
						'definitionId' => $definitionId, 'usageId' => $usageId, 'activityName' => $consumer,
						'fieldId' => $id, 'portId' => $portId, 'parameter' => $reference['parameter']]);
				}
				$outputs[$consumer][$key] = $source;
				$first = false;
			}
		}

		return $outputs;
	}

	private function rewriteOutputActivities(array $activity, string $usageId, array $outputs): array
	{
		$children = $activity['Children'] ?? null;
		unset($activity['Children']);
		$activity = $this->rewriteActivity($activity, $usageId, $outputs[$activity['Name']] ?? []);
		if ($children !== null)
		{
			$activity['Children'] = array_map(fn(array $child): array =>
				$this->rewriteOutputActivities($child, $usageId, $outputs), $children);
		}

		return $activity;
	}

	private function consumerInputs(
		array $contract,
		array $values,
		array $portValues,
		array $ports,
		array $references,
		string $definitionId,
		string $usageId,
		array $possiblePorts,
		TemplateBlockValueService $valueService,
		TemplateBlockValueService $literalValueService,
		array &$portDescriptors,
	): array
	{
		$inputs = [];
		foreach (array_keys($contract['Inputs']) as $id)
		{
			$inputs[TemplateBlockDefinition::INPUT_OBJECT . ':' . $id] = array_key_exists($id, $values) ? $values[$id] : null;
		}
		$unconnected = [];
		foreach ($references as $reference)
		{
			$field = SourceType::getObjectSourceType(TemplateBlockDefinition::INPUT_OBJECT, $reference['fieldId'])[2];
			$id = explode('.', $field, 2)[0];
			$key = TemplateBlockDefinition::INPUT_OBJECT . ':' . $id;
			if ($ports === [] && !array_key_exists($id, $values) && array_key_exists($id, $contract['Inputs']))
			{
				if (!array_key_exists($id, $unconnected))
				{
					$unconnected[$id] = $this->unconnectedInput($contract, $possiblePorts, [
						'definitionId' => $definitionId, 'usageId' => $usageId,
						'activityName' => $reference['activityName'], 'parameter' => $reference['parameter'], 'fieldId' => $id,
					], $valueService, $literalValueService, $portDescriptors);
				}
				$inputs[$key] = $unconnected[$id];

				continue;
			}
			$first = true;
			foreach ($ports as $portId)
			{
				$value = $portValues[$portId][$id] ?? null;
				if (!$first && $inputs[$key] !== $value)
				{
					throw $this->inputIssue([
						'code' => 'TemplateBlockInputAmbiguous',
						'message' => 'Template block input has different values at this consumer',
						'definitionId' => $definitionId, 'usageId' => $usageId,
						'activityName' => $reference['activityName'], 'parameter' => $reference['parameter'],
						'fieldId' => $id, 'portId' => $portId,
					]);
				}
				$inputs[$key] = $value;
				$first = false;
			}
		}

		return $inputs;
	}

	private function unconnectedInput(
		array $contract,
		array $ports,
		array $issue,
		TemplateBlockValueService $valueService,
		TemplateBlockValueService $literalValueService,
		array &$portDescriptors,
	): mixed
	{
		$first = true;
		$value = null;
		$id = $issue['fieldId'];
		foreach ($ports === [] ? [null] : $ports as $portId)
		{
			$descriptor = $contract['Inputs'][$id];
			if ($portId !== null)
			{
				$portDescriptors[$portId] ??= TemplateBlockInputService::forPort($contract, $portId);
				$descriptor = $portDescriptors[$portId][$id] ?? null;
			}
			$candidate = null;
			$valid = true;
			if ($descriptor !== null)
			{
				$default = array_key_exists('ValueDefault', $descriptor) ? $descriptor['ValueDefault']
					: (($descriptor['Type'] ?? null) !== FieldType::DOCUMENT ? ($descriptor['Default'] ?? null) : null);
				$descriptor['Required'] = false;
				if (is_array($default) && array_is_list($default) && count($default) === 2
					&& is_string($default[0]) && is_string($default[1])
					&& \CBPHelper::getBool($descriptor['Multiple'] ?? false))
				{
					$classification = $literalValueService->resolve(['Type' => 'string', 'Multiple' => true],
						[$id => $default], $id);
					$valid = !$classification->getData()['isDynamic'];
					if ($valid)
					{
						// Singleton lists preserve contextual type validation without a native pair lookup.
						foreach ($default as $item)
						{
							$resolved = $valueService->resolve(array_replace($descriptor, ['ValueDefault' => [$item]]), [], $id);
							if (!$resolved->isSuccess() || $resolved->getData()['isDynamic'])
							{
								$valid = false;

								break;
							}
						}
						$candidate = $default;
					}
				}
				elseif (ExpressionReferenceScanner::collectReferences($default) !== [])
				{
					$valid = false;
				}
				else
				{
					$resolved = $valueService->resolve($descriptor, [], $id);
					$valid = $resolved->isSuccess() && !$resolved->getData()['isDynamic'];
					$candidate = $resolved->getData()['value'];
				}
			}
			if (!$valid || (!$first && $value !== $candidate))
			{
				throw $this->inputIssue($issue + [
					'code' => 'TemplateBlockInputAmbiguous',
					'message' => 'Template block input has no unambiguous literal value without a connected entry',
					'portId' => $portId ?? '',
				]);
			}
			$value = $candidate;
			$first = false;
		}

		return $value;
	}

	private function inputIssue(array $issue): ArgumentException
	{
		return new class($issue) extends ArgumentException {
			public function __construct(private readonly array $issue)
			{
				parent::__construct($issue['message'], $issue['parameter']);
			}

			public function getErrors(): array
			{
				return [$this->issue];
			}
		};
	}

	private function rewriteInputActivities(array $activity, array $inputs): array
	{
		$children = $activity['Children'] ?? null;
		unset($activity['Children']);
		$activity = $this->rewriteActivity($activity, TemplateBlockDefinition::INPUT_OBJECT, $inputs[$activity['Name']]);
		if ($children !== null)
		{
			$activity['Children'] = array_map(fn(array $child): array => $this->rewriteInputActivities($child, $inputs),
				$children);
		}

		return $activity;
	}

	private function appendConnection(array &$connections, array &$ids, array $connection): void
	{
		if (isset($connection['id']) && (is_string($connection['id']) || is_int($connection['id'])))
		{
			while (isset($ids[$connection['id']]))
			{
				$connection['id'] = bin2hex(random_bytes(10));
			}
			$ids[$connection['id']] = true;
		}
		$connections[] = $connection;
	}

	private function renameEnd(string $end, array $names): string
	{
		[$name, $port] = explode(':', $end, 2);
		if (!isset($names[$name]))
		{
			throw new ArgumentException('Template block control endpoint is outside its definition', 'templateBlocks');
		}

		return $names[$name] . ':' . $port;
	}

	/**
	 * Hidden outputs are keyed by the activities that publish them, and the expansion renames those activities;
	 * a key left on the old name would no longer match any output, and the editor drops such keys on save.
	 */
	private function renameOutputOwners(mixed $visibility, array $names): mixed
	{
		if (!is_array($visibility) || !is_array($visibility['excluded'] ?? null))
		{
			return $visibility;
		}
		foreach ($visibility['excluded'] as &$key)
		{
			foreach (['ownerId', 'publicationOwnerId'] as $field)
			{
				if (is_array($key) && is_string($key[$field] ?? null) && isset($names[$key[$field]]))
				{
					$key[$field] = $names[$key[$field]];
				}
			}
		}
		unset($key);

		return $visibility;
	}

	private function collectNames(array $activity, array &$names): void
	{
		$names[$activity['Name']] = true;
		foreach ($activity['Children'] ?? [] as $child)
		{
			$this->collectNames($child, $names);
		}
	}

	private function collectNameMap(array $before, array $after, array &$names): void
	{
		foreach ($before as $index => $activity)
		{
			$names[$activity['Name']] = $after[$index]['Name'];
			$this->collectNameMap($activity['Children'] ?? [], $after[$index]['Children'] ?? [], $names);
		}
	}

	private function rewriteActivity(array $activity, string $object, array $replacements): array
	{
		$rewriter = new ReferenceRewriter();
		$fieldMap = [];
		foreach ($rewriter->collectTemplateBlockFieldReferences([$activity], [$object]) as $entry)
		{
			if ($entry['object'] !== $object)
			{
				continue;
			}
			$field = $entry['field'];
			if (strtolower(substr($field, -10)) === '_printable')
			{
				$field = substr($field, 0, -10);
			}
			$key = $object . ':' . $field;
			if (!array_key_exists($key, $replacements))
			{
				$fieldMap[$key] = $this->resolveFieldPath($object, $field, $replacements);

				continue;
			}
			$source = $replacements[$key];
			if (
				!is_string($source)
				|| preg_match(\CBPActivity::ValuePattern, $source, $match) !== 1
				|| !empty($match['mod1'])
			)
			{
				throw new ArgumentException('Template block input checked by a condition must be a field', 'InputValues');
			}
			$fieldMap[$key] = [$match['object'], $match['field']];
		}
		$activity = $rewriter->rewriteTemplateBlockFieldReferences([$activity], $fieldMap, [$object])[0];

		return $this->rewriteActivityExpressions($activity, $object, $replacements);
	}

	private function rewriteActivityExpressions(array $activity, string $object, array $replacements): array
	{
		if (isset($activity['Properties']))
		{
			$activity['Properties'] = $this->rewriteValue($activity['Properties'], $object, $replacements);
		}
		foreach ($activity['Children'] ?? [] as $index => $child)
		{
			$activity['Children'][$index] = $this->rewriteActivityExpressions($child, $object, $replacements);
		}

		return $activity;
	}

	private function rewriteValue(mixed $value, string $object, array $replacements): mixed
	{
		if (is_array($value))
		{
			$rewritten = [];
			foreach ($value as $key => $item)
			{
				$newKey = is_string($key) ? $this->rewriteValue($key, $object, $replacements) : $key;
				if (!is_string($newKey) && !is_int($newKey))
				{
					throw new ArgumentException('Template block input cannot be used as an array key', 'InputValues');
				}
				$rewritten[$newKey] = $this->rewriteValue($item, $object, $replacements);
			}

			return $rewritten;
		}
		if (!is_string($value))
		{
			return $value;
		}
		if (preg_match(\CBPActivity::ValuePattern, $value, $match) === 1 && $match['object'] === $object)
		{
			$rewritten = $this->replaceExpression($match, $replacements);
			$this->assertExpandedValue($rewritten, $object);

			return $rewritten;
		}

		$rewritten = preg_replace_callback(
			\CBPActivity::ValueInlinePattern,
			function (array $match) use ($object, $replacements): string {
				if ($match['object'] !== $object)
				{
					return $match[0];
				}
				$value = $this->replaceExpression($match, $replacements);
				if (!is_scalar($value) && $value !== null)
				{
					throw new ArgumentException('Template block array input cannot be interpolated', 'InputValues');
				}

				return (string)$value;
			},
			$value,
		) ?? $value;
		$this->assertExpandedValue($rewritten, $object);

		return $rewritten;
	}

	private function assertExpandedValue(mixed $value, string $object): void
	{
		if (is_string($value) && preg_match('/\{=\s*' . preg_quote($object, '/') . '\s*:/i', $value) === 1)
		{
			throw new ArgumentException('Template block reference cannot be expanded', 'templateBlocks');
		}
	}

	private function replaceExpression(array $match, array $replacements): mixed
	{
		$field = $match['field'];
		$printable = strtolower(substr($field, -10)) === '_printable' ? substr($field, -10) : '';
		if ($printable !== '')
		{
			$field = substr($field, 0, -10);
		}
		$key = $match['object'] . ':' . $field;
		if (array_key_exists($key, $replacements))
		{
			$value = $replacements[$key];
		}
		else
		{
			[$sourceObject, $sourceField] = $this->resolveFieldPath($match['object'], $field, $replacements);
			$value = '{=' . $sourceObject . ':' . $sourceField . '}';
		}
		if (is_string($value) && preg_match(\CBPActivity::ValuePattern, $value, $source) === 1)
		{
			$field = $source['field'] . $printable;
			$rewritten = preg_replace_callback(
				\CBPActivity::ValueInlinePattern,
				static function (array $parts) use ($source, $field): string {
					$expression = substr_replace($parts[0][0], $field,
						$parts['field'][1] - $parts[0][1], strlen($parts['field'][0]));

					return substr_replace($expression, $source['object'],
						$parts['object'][1] - $parts[0][1], strlen($parts['object'][0]));
				},
				$match[0],
				flags: PREG_OFFSET_CAPTURE,
			) ?? $match[0];
			if (!empty($source['mod1']))
			{
				if (!empty($match['mod1']) && ($match['mod1'] !== $source['mod1']
					|| ($match['mod2'] ?? '') !== ($source['mod2'] ?? '')))
				{
					throw new ArgumentException('Template block input has conflicting type modifiers', 'InputValues');
				}
				if (empty($match['mod1']))
				{
					$modifier = ' > ' . $source['mod1'];
					if (!empty($source['mod2']))
					{
						$modifier .= ', ' . $source['mod2'];
					}
					$rewritten = substr($rewritten, 0, strrpos($rewritten, '}')) . $modifier . '}';
				}
			}

			return $rewritten;
		}
		if ($printable !== '' || !empty($match['mod1']))
		{
			throw new ArgumentException('Template block input modifier requires a field expression', 'InputValues');
		}
		if (!is_array($value) && !is_scalar($value) && $value !== null)
		{
			throw new ArgumentException('Template block input value has an unsupported type', 'InputValues');
		}

		return $value;
	}

	/**
	 * Base.Field without a whole key reads Field through the Base property, the way the engine reads an activity
	 * property, so the path moves onto the source Base is bound to; only an activity source reads it the same way.
	 *
	 * @return array{string, string}
	 */
	private function resolveFieldPath(string $object, string $field, array $replacements): array
	{
		$base = strstr($field, '.', true);
		if ($base === false || !array_key_exists($object . ':' . $base, $replacements))
		{
			throw new ArgumentException('Template block data field does not exist', 'templateBlocks');
		}
		$source = $replacements[$object . ':' . $base];
		if (
			!is_string($source)
			|| preg_match(\CBPActivity::ValuePattern, $source, $match) !== 1
			|| !empty($match['mod1'])
			|| str_contains($match['field'], '.')
			|| strtolower(substr($match['field'], -10)) === '_printable'
			|| in_array($match['object'], self::NON_ACTIVITY_OBJECTS, true)
		)
		{
			throw new ArgumentException('Template block reference cannot be expanded', 'templateBlocks');
		}

		return [$match['object'], $match['field'] . substr($field, strlen($base))];
	}
}
