<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Activity\Dto\NodePorts;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Workflow\Template\Fragment\ReferenceRewriter;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Result;

final class CollapseBuilder
{
	public function __construct(private readonly CollapseAnalyzer $analyzer = new CollapseAnalyzer())
	{}

	public function build(
		array $blocks,
		array $connections,
		array $selectedIds,
		string $title,
		?Result $analysis = null,
	): array
	{
		$analysis ??= $this->analyzer->analyze($blocks, $connections, $selectedIds);
		if (!$analysis->isSuccess())
		{
			throw new ArgumentException($analysis->getErrors()[0]->getMessage(), 'selectedIds');
		}
		$selected = array_fill_keys($selectedIds, true);
		$inner = [];
		$remaining = [];
		foreach ($blocks as $block)
		{
			if (isset($selected[$block['id']]))
			{
				$inner[] = $block;
			}
			else
			{
				$remaining[] = $block;
			}
		}
		$usedNames = [];
		foreach ($blocks as $block)
		{
			$this->collectNames($block['activity'], $usedNames);
		}
		$usageName = $this->createName($usedNames);
		$usedNames[$usageName] = true;
		$definitionId = $this->createName($usedNames);
		$contract = ['ControlInputs' => [], 'ControlOutputs' => [], 'Inputs' => [], 'Outputs' => []];
		$inputValues = [];
		$inputMap = [];
		$outputMap = [];
		foreach ($analysis->getData()['references']['inputs'] as $reference => $entry)
		{
			$id = TemplateBlockDefinition::nextInputId($contract);
			$contract['Inputs'][$id] = $entry['descriptor'];
			$inputValues[$id] = '{=' . $reference . '}';
			$inputMap[$reference] = [TemplateBlockDefinition::INPUT_OBJECT, $id];
		}
		foreach ($analysis->getData()['references']['outputs'] as $reference => $entry)
		{
			$id = TemplateBlockDefinition::nextOutputId($contract);
			$contract['Outputs'][$id] = $entry['descriptor'] + ['Source' => '{=' . $reference . '}'];
			$outputMap[$reference] = [$usageName, $id];
		}
		foreach ($inner as &$block)
		{
			$block['activity'] = $this->rewriteActivity($block['activity'], $inputMap);
		}
		unset($block);
		foreach ($remaining as &$block)
		{
			$block['activity'] = $this->rewriteActivity($block['activity'], $outputMap);
		}
		unset($block);

		[$innerLinks, $outerLinks] = $this->buildControlContract($connections, $selected, $inner, $usageName, $contract);
		$projection = $contract['Outputs'];
		$returnProperties = [];
		foreach ($projection as $id => &$descriptor)
		{
			unset($descriptor['Source']);
			$returnProperties[] = $descriptor + ['Id' => $id];
		}
		unset($descriptor);
		$ports = [];
		foreach (['ControlInputs' => 'input', 'ControlOutputs' => 'output'] as $key => $type)
		{
			foreach ($contract[$key] as $port)
			{
				$ports[] = ['id' => $port['Id'], 'type' => $type, 'title' => $port['Title'], 'isActive' => true];
			}
		}
		$usage = [
			'id' => $usageName,
			'type' => 'templateBlock',
			'position' => $inner[0]['position'],
			'dimensions' => $inner[0]['dimensions'],
			'ports' => $ports,
			'node' => ['type' => 'templateBlock', 'servedByUnifiedPanel' => false],
			'activity' => [
				'Type' => 'NodeSubWorkflowActivity', 'Name' => $usageName, 'Activated' => 'Y',
				'Properties' => [
					'Title' => $title, 'DefinitionId' => $definitionId, 'InputValues' => $inputValues,
					'Outputs' => $projection,
				],
				'ReturnProperties' => $returnProperties,
			],
		];
		$remaining[] = $usage;

		return [
			'definition' => [
				'id' => $definitionId, 'title' => $title, 'contract' => $contract,
				'blocks' => $inner, 'connections' => $innerLinks,
			],
			'usage' => $usage,
			'blocks' => $remaining,
			'connections' => $outerLinks,
		];
	}

	private function buildControlContract(
		array $connections,
		array $selected,
		array $inner,
		string $usageName,
		array &$contract,
	): array
	{
		$byId = array_column($inner, null, 'id');
		$innerLinks = [];
		$outerLinks = [];
		$inputs = [];
		$outputs = [];
		$hasInternalInput = [];
		foreach ($connections as $connection)
		{
			$from = $connection['sourceBlockId'];
			$to = $connection['targetBlockId'];
			$fromSelected = isset($selected[$from]);
			$toSelected = isset($selected[$to]);
			if ($fromSelected && $toSelected)
			{
				$innerLinks[] = $connection;
				if (preg_match('/^i[0-9]+$/D', $connection['targetPortId']) === 1)
				{
					$hasInternalInput[$to] = true;
				}

				continue;
			}
			if ($toSelected)
			{
				$endpoint = $to . ':' . $connection['targetPortId'];
				if (!isset($inputs[$endpoint]))
				{
					$inputs[$endpoint] = 'i' . count($inputs);
					$contract['ControlInputs'][] = [
						'Id' => $inputs[$endpoint],
						'Title' => $this->portTitle($byId[$to], $connection['targetPortId']),
						'Targets' => [$endpoint],
					];
				}
				$connection['targetBlockId'] = $usageName;
				$connection['targetPortId'] = $inputs[$endpoint];
			}
			if ($fromSelected)
			{
				$endpoint = $from . ':' . $connection['sourcePortId'];
				if (!isset($outputs[$endpoint]))
				{
					$outputs[$endpoint] = 'o' . count($outputs);
					$contract['ControlOutputs'][] = [
						'Id' => $outputs[$endpoint],
						'Title' => $this->portTitle($byId[$from], $connection['sourcePortId']),
						'Sources' => [$endpoint],
					];
				}
				$connection['sourceBlockId'] = $usageName;
				$connection['sourcePortId'] = $outputs[$endpoint];
			}
			$outerLinks[] = $connection;
		}
		if ($inputs === [])
		{
			$targets = [];
			foreach ($inner as $block)
			{
				if (!isset($hasInternalInput[$block['id']]))
				{
					$targets[] = $block['id'] . ':i0';
				}
			}
			if ($targets !== [])
			{
				$contract['ControlInputs'][] = [
					'Id' => 'i0', 'Title' => $this->portTitle($inner[0], 'i0'), 'Targets' => $targets,
				];
			}
		}

		return [$innerLinks, $outerLinks];
	}

	private function portTitle(array $block, string $id): string
	{
		foreach (NodePorts::fromArray($block['ports'] ?? [])->toArray() as $port)
		{
			if ($port['id'] === $id && is_string($port['title'] ?? null))
			{
				return $port['title'];
			}
		}

		return (string)($block['activity']['Properties']['Title'] ?? $id);
	}

	private function rewriteActivity(array $activity, array $map): array
	{
		$activity = (new ReferenceRewriter())->rewriteTemplateBlockFieldReferences([$activity], $map)[0];

		return $this->rewriteActivityExpressions($activity, $map);
	}

	private function rewriteActivityExpressions(array $activity, array $map): array
	{
		if (isset($activity['Properties']))
		{
			$activity['Properties'] = $this->rewriteValue($activity['Properties'], $map);
		}
		foreach ($activity['Children'] ?? [] as $index => $child)
		{
			$activity['Children'][$index] = $this->rewriteActivityExpressions($child, $map);
		}

		return $activity;
	}

	private function rewriteValue(mixed $value, array $map): mixed
	{
		if (is_array($value))
		{
			$result = [];
			foreach ($value as $key => $item)
			{
				$key = is_string($key) ? $this->rewriteValue($key, $map) : $key;
				$result[$key] = $this->rewriteValue($item, $map);
			}

			return $result;
		}
		if (!is_string($value))
		{
			return $value;
		}

		return preg_replace_callback(
			\CBPActivity::ValueInlinePattern,
			static function (array $match) use ($map): string {
				$reference = $match['object'][0] . ':' . $match['field'][0];
				$printable = '';
				if (strtolower(substr($match['field'][0], -10)) === '_printable')
				{
					$reference = substr($reference, 0, -10);
					$printable = substr($match['field'][0], -10);
				}
				if (!isset($map[$reference]))
				{
					return $match[0][0];
				}
				[$object, $field] = $map[$reference];
				$field .= $printable;
				$expression = substr_replace($match[0][0], $field,
					$match['field'][1] - $match[0][1], strlen($match['field'][0]));

				return substr_replace($expression, $object,
					$match['object'][1] - $match[0][1], strlen($match['object'][0]));
			},
			$value,
			flags: PREG_OFFSET_CAPTURE,
		) ?? $value;
	}

	private function collectNames(array $activity, array &$names): void
	{
		$names[$activity['Name']] = true;
		foreach ($activity['Children'] ?? [] as $child)
		{
			$this->collectNames($child, $names);
		}
	}

	private function createName(array $usedNames): string
	{
		do
		{
			$groups = [];
			for ($index = 0; $index < 4; $index++)
			{
				$groups[] = random_int(1000, 9999);
			}
			$name = 'A' . implode('_', $groups);
		}
		while (isset($usedNames[$name]));

		return $name;
	}
}
