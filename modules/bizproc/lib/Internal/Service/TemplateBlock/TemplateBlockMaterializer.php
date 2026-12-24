<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockUsageValueService;
use Bitrix\Bizproc\Workflow\Template\Fragment\ReferenceRewriter;
use Bitrix\Bizproc\Workflow\Template\SourceType;

final class TemplateBlockMaterializer
{
	public function materialize(
		array $usage,
		?TemplateBlockDefinition $definition,
		array $connectedInputPorts = [],
	): array
	{
		$shape = TemplateBlockUsageValueService::validateShape($usage['Properties'] ?? []);
		if (!$shape->isSuccess())
		{
			throw new class($shape->getErrors(), $usage) extends \Bitrix\Main\ArgumentException {
				private readonly array $issues;

				public function __construct(array $errors, array $usage)
				{
					parent::__construct('Invalid template block usage values', 'InputValuesByPort');
					$this->issues = array_map(static fn(\Bitrix\Main\Error $error): array => [
						'code' => $error->getCode(), 'message' => $error->getMessage(),
						'usageId' => $usage['Name'] ?? '', 'activityName' => $usage['Name'] ?? '',
						'definitionId' => $usage['Properties']['DefinitionId'] ?? '',
					] + $error->getCustomData(), $errors);
				}

				public function getErrors(): array
				{
					return $this->issues;
				}
			};
		}
		$usage['Children'] = [];
		$usage['Properties'] ??= [];
		unset($usage['Properties']['TemplateBlockValuePolicy'], $usage['Properties']['TemplateBlockInputPolicy'],
			$usage['Properties']['TemplateBlockOutputPolicy']);
		foreach (['Links', 'InputNames', 'OutputNames', 'InputTypes', 'Outputs',
			'InputRules', 'OutputRules', 'ConnectedInputPorts'] as $key)
		{
			$usage['Properties'][$key] = [];
		}
		$usage['Properties']['MaterializationError'] = '';
		$usage['Properties']['TemplateBlockValuePolicy'] = 1;
		$usage['Properties']['TemplateBlockInputPolicy'] = 2;
		$usage['Properties']['TemplateBlockOutputPolicy'] = 1;
		if ($definition === null)
		{
			$usage['Properties']['MaterializationError'] = 'DefinitionMissing';

			return $usage;
		}

		$name = (string)($usage['Name'] ?? '');
		$map = $this->collectNames($definition->getChildren(), $name);
		foreach ($map as $derivedName)
		{
			if (!TemplateBlockNames::fits($derivedName))
			{
				$usage['Properties']['MaterializationError'] = 'NameTooLong';

				return $usage;
			}
		}

		$contract = $definition->getContract();
		foreach ($connectedInputPorts as $portId)
		{
			TemplateBlockDefinition::validateInputPort($contract, $portId, $definition->getId());
		}
		$inputNames = [];
		$outputNames = [];
		$inputRules = [];
		$outputRules = [];
		$legacySources = [];
		foreach ($contract['ControlInputs'] as $port)
		{
			$inputNames[(int)substr($port['Id'], 1)] = $port['Targets'];
			$inputRules[$port['Id']] = array_key_exists('Inputs', $port) ? $port['Inputs'] : null;
		}
		foreach ($contract['ControlOutputs'] as $port)
		{
			TemplateBlockDefinition::validateOutputPort($contract, $port['Id'], $definition->getId(), 'structuralDraft');
			$outputRules[$port['Id']] = array_key_exists('Outputs', $port) ? $port['Outputs'] : null;
			if ($outputRules[$port['Id']] === null)
			{
				foreach ($contract['Outputs'] as $id => $descriptor)
				{
					if (array_key_exists('Source', $descriptor))
					{
						$legacySources[$id] = $descriptor['Source'];
					}
				}
			}

			foreach ($port['Sources'] as $source)
			{
				$outputNames[$source] = (int)substr($port['Id'], 1);
			}
		}
		$externalControlEndpoint = $this->hasExternalControlEndpoint(
			$definition->getLinks(), $inputNames, $outputNames, $map,
		);
		$map[TemplateBlockDefinition::INPUT_OBJECT] = $name;
		$outputs = $contract['Outputs'];
		$result = (new ReferenceRewriter())->rewriteTemplateBlock(
			[[
				'Name' => $name,
				'Properties' => [
					'InputNames' => $inputNames,
					'OutputNames' => $outputNames,
					'Sources' => $legacySources,
					'OutputRules' => $outputRules,
				],
				'Children' => $definition->getChildren(),
			]],
			$definition->getLinks(),
			$map,
		);
		$rewritten = $result['nodes'][0];
		foreach ($rewritten['Properties']['Sources'] as $id => $source)
		{
			$outputs[$id]['Source'] = $source;
		}
		if ($externalControlEndpoint || $this->hasExternalReference($result['unresolved']))
		{
			$usage['Properties']['MaterializationError'] = 'ExternalReference';

			return $usage;
		}

		$usage['Children'] = $this->withoutNodes($rewritten['Children']);
		$usage['Properties']['Links'] = $result['links'];
		$usage['Properties']['InputNames'] = $rewritten['Properties']['InputNames'];
		$usage['Properties']['OutputNames'] = $rewritten['Properties']['OutputNames'];
		$usage['Properties']['InputTypes'] = $contract['Inputs'];
		$usage['Properties']['Outputs'] = $outputs;
		$usage['Properties']['OutputRules'] = $rewritten['Properties']['OutputRules'];
		$usage['Properties']['InputRules'] = $inputRules;
		$usage['Properties']['ConnectedInputPorts'] = array_values(array_unique($connectedInputPorts));

		return $usage;
	}

	private function collectNames(array $children, string $usageName): array
	{
		$map = [];
		foreach ($children as $child)
		{
			$map[$child['Name']] = TemplateBlockNames::derive($usageName, $child['Name']);
			$map += $this->collectNames($child['Children'] ?? [], $usageName);
		}

		return $map;
	}

	private function withoutNodes(array $children): array
	{
		foreach ($children as &$child)
		{
			unset($child['Node']);
			if (isset($child['Children']))
			{
				$child['Children'] = $this->withoutNodes($child['Children']);
			}
		}
		unset($child);

		return $children;
	}

	private function hasExternalControlEndpoint(array $links, array $inputs, array $outputs, array $map): bool
	{
		$ends = array_merge(array_column($links, 0), array_column($links, 1), array_keys($outputs));
		foreach ($inputs as $targets)
		{
			array_push($ends, ...$targets);
		}
		foreach ($ends as $end)
		{
			$name = explode(':', $end, 2)[0];
			if (!isset($map[$name]))
			{
				return true;
			}
		}

		return false;
	}

	private function hasExternalReference(array $unresolved): bool
	{
		foreach ($unresolved as $entry)
		{
			$reference = $entry['reference'];
			if (preg_match(\CBPActivity::ValueInlinePattern, $reference, $match))
			{
				$source = SourceType::getObjectSourceType($match['object'], $match['field']);
				if (($source[0] ?? null) !== SourceType::Activity)
				{
					continue;
				}
			}

			return true;
		}

		return false;
	}
}
