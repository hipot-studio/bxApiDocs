<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Bizproc\Public\Service\Activity\ActivityLinkService;
use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Public\Service\Template\TemplateBlockMetadataPolicy;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockOutputService;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class OutputAvailabilityAnalyzer
{
	public function analyze(array $template): Result
	{
		$result = new Result();
		$definitions = TemplateBlockDefinitionCollection::fromTemplate($template, 'transition');
		if (count($definitions) === 0)
		{
			return $result->setData(['reachability' => [], 'issues' => []]);
		}
		$template = $this->authoredActivities($template);
		$activities = array_column(ActivityUsageAnalyzer::collectTemplateActivities($template), null, 'Name');
		$usages = [];
		foreach ($activities as $name => $usage)
		{
			if (($usage['Type'] ?? '') === 'NodeSubWorkflowActivity')
			{
				$definition = $definitions->get($usage['Properties']['DefinitionId'] ?? '');
				if ($definition !== null)
				{
					$usages[$name] = $definition;
				}
			}
		}
		if ($usages === [])
		{
			return $result->setData(['reachability' => [], 'issues' => []]);
		}
		[$edges, $links] = $this->collectEdges($activities);
		$executable = TemplateBlockMetadataPolicy::withoutLiteralMetadata($template, 'template');
		$references = (new DependencyCollector())->collectObjectsReferences(
			$executable, array_map('strval', array_keys($usages)),
		);
		$reachability = [];
		$issues = [];
		foreach ($usages as $name => $definition)
		{
			$name = (string)$name;
			$contract = $definition->getContract();
			$fields = [];
			$explicit = false;
			$reachability[$name] = array_fill_keys(array_keys($activities), []);
			foreach ($contract['ControlOutputs'] as $port)
			{
				$portId = $port['Id'];
				$explicit = $explicit || array_key_exists('Outputs', $port);
				$fields[$portId] = TemplateBlockOutputService::forPort($contract, $portId);
				$queue = $this->exitTargets($links, $name, $portId);
				$visited = [$name => true];
				while ($queue !== [])
				{
					$target = array_pop($queue);
					if (isset($visited[$target]) || !isset($activities[$target]))
					{
						continue;
					}
					$visited[$target] = true;
					$reachability[$name][$target][] = $portId;
					array_push($queue, ...array_keys($edges[$target] ?? []));
				}
			}
			foreach ($references[$name] as $reference)
			{
				$field = SourceType::getObjectSourceType($name, $reference['fieldId'])[2];
				$fieldId = explode('.', $field, 2)[0];
				$known = array_key_exists($fieldId, $contract['Outputs']);
				if (!$explicit && $known)
				{
					continue;
				}
				$ports = $reachability[$name][$reference['activityName']] ?? [];
				foreach ($ports === [] ? [''] : $ports as $portId)
				{
					if (!$known || !array_key_exists($fieldId, $fields[$portId] ?? []))
					{
						$issues[] = $this->issue($definition->getId(), $name, $reference, $portId, $fieldId,
							$known ? 'UNAVAILABLE' : 'UNKNOWN_FIELD');
					}
				}
			}
		}
		$unique = [];
		foreach ($issues as $issue)
		{
			$unique[serialize($issue)] = $issue;
		}
		$issues = array_values($unique);
		foreach ($issues as $issue)
		{
			$result->addError(new Error($issue['message'], $issue['code'], $issue));
		}

		return $result->setData(['reachability' => $reachability, 'issues' => $issues]);
	}

	private function authoredActivities(array $activities): array
	{
		foreach ($activities as &$activity)
		{
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity')
			{
				// The write boundary regenerates this subtree from the definition before it can execute.
				unset($activity['Children']);
				foreach (['Links', 'InputNames', 'OutputNames', 'InputTypes', 'Outputs', 'MaterializationError',
					'InputRules', 'ConnectedInputPorts', 'TemplateBlockValuePolicy', 'TemplateBlockInputPolicy',
					'OutputRules', 'TemplateBlockOutputPolicy'] as $key)
				{
					unset($activity['Properties'][$key]);
				}
			}
			elseif (isset($activity['Children']))
			{
				$activity['Children'] = $this->authoredActivities($activity['Children']);
			}
		}
		unset($activity);

		return $activities;
	}

	private function exitTargets(array $links, string $usageName, string $portId): array
	{
		$targets = [];
		foreach ($links as $link)
		{
			if ($link[0] === $usageName . ':' . $portId)
			{
				[$target, $targetPort] = ActivityLinkService::parseLink($link[1]);
				if ($this->isPort($targetPort, 'i'))
				{
					$targets[] = $target;
				}
			}
		}

		return $targets;
	}

	private function collectEdges(array $activities): array
	{
		$edges = [];
		$links = [];
		foreach ($activities as $name => $activity)
		{
			foreach ($activity['Children'] ?? [] as $child)
			{
				$edges[$name][$child['Name']] = true;
			}
			foreach ($activity['Properties']['Links'] ?? [] as $link)
			{
				if (!is_array($link) || !is_string($link[0] ?? null) || !is_string($link[1] ?? null))
				{
					continue;
				}
				$links[] = $link;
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
		}

		return [$edges, $links];
	}

	private function isPort(string $portId, string $prefix): bool
	{
		return preg_match('/^' . $prefix . '[0-9]+$/D', $portId) === 1;
	}

	private function issue(
		string $definitionId,
		string $usageId,
		array $reference,
		string $portId,
		string $fieldId,
		string $reason,
	): array
	{
		return [
			'code' => 'TemplateBlockOutputScope',
			'message' => 'Template block output is not available in this exit scope',
			'definitionId' => $definitionId,
			'usageId' => $usageId,
			'portId' => $portId,
			'fieldId' => $fieldId,
			'activityName' => $reference['activityName'],
			'parameter' => $reference['parameter'],
			'reason' => $reason,
		];
	}
}
