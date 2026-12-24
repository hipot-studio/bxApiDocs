<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Service\Activity\ActivityLinkService;
use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockOutputService;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

final class InputAvailabilityAnalyzer
{
	public function analyze(array $definition): Result
	{
		$definition = TemplateBlockDefinition::fromArray($definition, 'transition')->toArray();
		$contract = $definition['Contract'];
		$activities = array_column(ActivityUsageAnalyzer::collectTemplateActivities($definition['Children']), null, 'Name');
		$edges = $this->collectEdges($activities, $definition['Links']);
		$reachability = array_fill_keys(array_keys($activities), []);
		$inputs = [];
		foreach ($contract['ControlInputs'] as $port)
		{
			$inputs[$port['Id']] = array_key_exists('Inputs', $port) ? $port['Inputs'] : $contract['Inputs'];
			$queue = array_map(static fn(string $target): string => ActivityLinkService::parseLink($target)[0],
				$port['Targets']);
			$visited = [];
			while ($queue !== [])
			{
				$name = array_pop($queue);
				if (isset($visited[$name]) || !isset($activities[$name]))
				{
					continue;
				}
				$visited[$name] = true;
				$reachability[$name][] = $port['Id'];
				array_push($queue, ...array_keys($edges[$name] ?? []));
			}
		}

		$issues = [];
		$collector = new DependencyCollector();
		foreach ($collector->collectInputReferences($definition['Children']) as $reference)
		{
			array_push($issues, ...$this->referenceIssues(
				$definition, $reference, $reachability[$reference['activityName']] ?? [], $inputs,
			));
		}
		$outputEntries = $this->outputEntries($contract, $reachability, array_keys($inputs));
		foreach ($contract['ControlOutputs'] as $port)
		{
			$explicit = array_key_exists('Outputs', $port);
			$ports = $explicit ? $outputEntries[$port['Id']] : array_keys($inputs);
			$prefix = $explicit ? 'ControlOutputs.' . $port['Id'] . '.' : '';
			foreach (TemplateBlockOutputService::forPort($contract, $port['Id']) as $outputId => $descriptor)
			{
				foreach ($this->valueReferences($collector, $descriptor['Source'] ?? null,
					$prefix . 'Outputs.' . $outputId . '.Source') as $reference)
				{
					array_push($issues, ...$this->referenceIssues($definition, $reference, $ports, $inputs));
				}
			}
		}
		foreach ($this->defaults($contract) as $default)
		{
			foreach ($this->valueReferences($collector, $default['value'], $default['parameter']) as $reference)
			{
				array_push($issues, ...$this->referenceIssues($definition, $reference, [$default['portId']], $inputs));
			}
		}
		$unique = [];
		foreach ($issues as $issue)
		{
			$unique[serialize($issue)] = $issue;
		}
		$issues = array_values($unique);
		$result = new Result();
		foreach ($issues as $issue)
		{
			$result->addError(new Error($issue['message'], $issue['code'], $issue));
		}

		return $result->setData(['reachability' => $reachability, 'outputEntries' => $outputEntries, 'issues' => $issues]);
	}

	private function outputEntries(array $contract, array $reachability, array $inputPorts): array
	{
		$entries = [];
		foreach ($contract['ControlOutputs'] as $port)
		{
			$leading = [];
			foreach ($port['Sources'] as $endpoint)
			{
				[$name] = ActivityLinkService::parseLink($endpoint);
				foreach ($reachability[$name] ?? [] as $inputPort)
				{
					$leading[$inputPort] = true;
				}
			}
			$entries[$port['Id']] = array_values(array_filter($inputPorts,
				static fn(string $inputPort): bool => isset($leading[$inputPort])));
		}

		return $entries;
	}

	private function referenceIssues(array $definition, array $reference, array $ports, array $inputs): array
	{
		$field = SourceType::getObjectSourceType(TemplateBlockDefinition::INPUT_OBJECT, $reference['fieldId'])[2];
		$fieldId = explode('.', $field, 2)[0];
		$known = isset($definition['Contract']['Inputs'][$fieldId]);
		if (!$known && $ports === [])
		{
			$ports = [''];
		}
		$issues = [];
		foreach ($ports as $portId)
		{
			if (!$known || !array_key_exists($fieldId, $inputs[$portId]))
			{
				$issues[] = $this->issue($definition['Id'], $reference['activityName'], $reference['parameter'],
					$portId, $fieldId, $known ? 'UNAVAILABLE' : 'UNKNOWN_FIELD');
			}
		}

		return $issues;
	}

	private function valueReferences(DependencyCollector $collector, mixed $value, string $parameter): array
	{
		$references = $collector->collectInputReferences([['Name' => '', 'Properties' => ['Value' => $value]]]);
		foreach ($references as &$reference)
		{
			$reference['parameter'] = $parameter . substr($reference['parameter'], strlen('Properties.Value'));
		}
		unset($reference);

		return $references;
	}

	private function defaults(array $contract): iterable
	{
		foreach ($contract['ControlInputs'] as $port)
		{
			$explicit = array_key_exists('Inputs', $port);
			foreach ($explicit ? $port['Inputs'] : $contract['Inputs'] as $id => $descriptor)
			{
				if (!array_key_exists('Default', $descriptor)
					|| (!$explicit && ($descriptor['Type'] ?? null) === FieldType::DOCUMENT))
				{
					continue;
				}
				yield [
					'value' => $descriptor['Default'],
					'portId' => $port['Id'],
					'parameter' => ($explicit ? 'ControlInputs.' . $port['Id'] . '.' : '') . 'Inputs.' . $id . '.Default',
				];
			}
		}
	}

	private function collectEdges(array $activities, array $links): array
	{
		$edges = [];
		foreach ($activities as $name => $activity)
		{
			foreach ($activity['Children'] ?? [] as $child)
			{
				$edges[$name][$child['Name']] = true;
			}
			if (is_array($activity['Properties']['Links'] ?? null))
			{
				array_push($links, ...$activity['Properties']['Links']);
			}
		}
		foreach ($links as $link)
		{
			if (!is_array($link) || !is_string($link[0] ?? null) || !is_string($link[1] ?? null))
			{
				continue;
			}
			[$source, $sourcePort] = ActivityLinkService::parseLink($link[0]);
			[$target, $targetPort] = ActivityLinkService::parseLink($link[1]);
			if (($this->isPort($sourcePort, 'o') && $this->isPort($targetPort, 'i'))
				|| $this->isPort($sourcePort, 'a'))
			{
				$edges[$source][$target] = true;
			}
			if ($this->isPort($targetPort, 'a'))
			{
				$edges[$target][$source] = true;
			}
		}

		return $edges;
	}

	private function isPort(string $id, string $prefix): bool
	{
		return preg_match('/^' . $prefix . '[0-9]+$/D', $id) === 1;
	}

	private function issue(
		string $definitionId,
		string $activityName,
		string $parameter,
		string $portId,
		string $fieldId,
		string $reason,
	): array
	{
		return [
			'code' => 'TemplateBlockInputScope',
			'message' => Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_INPUT_SCOPE'),
			'definitionId' => $definitionId,
			'activityName' => $activityName,
			'parameter' => $parameter,
			'portId' => $portId,
			'fieldId' => $fieldId,
			'reason' => $reason,
		];
	}
}
