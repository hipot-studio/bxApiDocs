<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Activity\Dto\NodePorts;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Workflow\Template\Fragment\ReferenceRewriter;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

final class CollapseBuilder
{
	private const MAX_CONTROL_PORT_TITLE_LENGTH = 255;
	private const CONTROL_PORT_TITLE_SEPARATOR = ': ';
	private const MAX_CONTROL_PORT_TITLE_SUFFIX = ' (' . PHP_INT_MAX . ')';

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
		$inputTitles = [];
		$outputTitles = [];
		$nodeTitles = [];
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
						'Title' => $this->controlPortTitle(
							$byId[$to],
							$connection['targetPortId'],
							$nodeTitles,
							$inputTitles,
							isInput: true,
						),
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
						'Title' => $this->controlPortTitle(
							$byId[$from],
							$connection['sourcePortId'],
							$nodeTitles,
							$outputTitles,
							isInput: false,
						),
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
			$firstTarget = null;
			foreach ($inner as $block)
			{
				if (!isset($hasInternalInput[$block['id']]))
				{
					$targets[] = $block['id'] . ':i0';
					$firstTarget ??= $block;
				}
			}
			if ($firstTarget !== null)
			{
				$contract['ControlInputs'][] = [
					'Id' => 'i0',
					'Title' => $this->controlPortTitle($firstTarget, 'i0', $nodeTitles, $inputTitles, isInput: true),
					'Targets' => $targets,
				];
			}
		}

		return [$innerLinks, $outerLinks];
	}

	private function nodeTitle(array $block): string
	{
		$activity = $block['activity'];
		$nodeTitle = $activity['Properties']['Title'] ?? '';
		$nodeTitle = is_string($nodeTitle) ? trim($nodeTitle) : '';
		if ($nodeTitle === $block['id'] || $nodeTitle === ($activity['Name'] ?? null))
		{
			return '';
		}

		return $this->limitTitle($nodeTitle, self::MAX_CONTROL_PORT_TITLE_LENGTH);
	}

	private function controlPortTitle(
		array $block,
		string $id,
		array &$nodeTitles,
		array &$usedTitles,
		bool $isInput,
	): string
	{
		$nodeTitle = $nodeTitles[$block['id']] ??= $this->nodeTitle($block);
		$portTitle = '';
		foreach (NodePorts::fromArray($block['ports'] ?? [])->toArray() as $port)
		{
			if ($port['id'] !== $id)
			{
				continue;
			}

			$title = trim($port['title']);
			if ($title !== $id && preg_match('/^[io][0-9]+$/D', $title) !== 1)
			{
				$portTitle = $this->limitTitle($title, self::MAX_CONTROL_PORT_TITLE_LENGTH);
			}

			break;
		}

		if ($nodeTitle === '' && $portTitle === '')
		{
			$portTitle = $isInput
				? (string)Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_COLLAPSE_DEFAULT_INPUT_TITLE')
				: (string)Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_COLLAPSE_DEFAULT_OUTPUT_TITLE')
			;
		}

		return $this->reserveTitle($nodeTitle, $portTitle, $usedTitles);
	}

	private function reserveTitle(string $nodeTitle, string $portTitle, array &$usedTitles): string
	{
		$separator = $nodeTitle !== '' && $portTitle !== '' ? self::CONTROL_PORT_TITLE_SEPARATOR : '';
		$availableLength = self::MAX_CONTROL_PORT_TITLE_LENGTH - strlen(self::MAX_CONTROL_PORT_TITLE_SUFFIX);
		$availableLength -= strlen($separator);
		[$nodeTitle, $portTitle] = $this->limitTitleParts($nodeTitle, $portTitle, $availableLength);
		$title = $nodeTitle . $separator . $portTitle;
		$uniqueTitle = $title;
		$suffix = $usedTitles[$title] ?? 2;
		while (isset($usedTitles[$uniqueTitle]))
		{
			$uniqueTitle = $title . ' (' . $suffix . ')';
			$suffix++;
		}
		$usedTitles[$title] = $suffix;
		$usedTitles[$uniqueTitle] ??= 2;

		return $uniqueTitle;
	}

	private function limitTitleParts(string $nodeTitle, string $portTitle, int $availableLength): array
	{
		if ($nodeTitle === '' || $portTitle === '')
		{
			return [$this->limitTitle($nodeTitle, $availableLength), $this->limitTitle($portTitle, $availableLength)];
		}

		$nodeBudget = max(
			intdiv($availableLength, 2),
			$availableLength - mb_strlen($portTitle, 'UTF-8'),
		);
		$nodeTitle = $this->limitTitle($nodeTitle, $nodeBudget);
		$portBudget = $availableLength - mb_strlen($nodeTitle, 'UTF-8');

		return [$nodeTitle, $this->limitTitle($portTitle, $portBudget)];
	}

	private function limitTitle(string $title, int $maxLength): string
	{
		return rtrim(mb_substr($title, 0, $maxLength, 'UTF-8'));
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
