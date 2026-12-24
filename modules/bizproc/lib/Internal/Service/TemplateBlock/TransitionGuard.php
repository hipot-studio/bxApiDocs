<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Public\Service\Template\ExpressionReferenceScanner;
use Bitrix\Bizproc\Public\Service\Template\TemplateBlockMetadataPolicy;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockOutputService;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Error;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

final class TransitionGuard
{
	public function checkTransition(array $oldTemplate, array $candidateTemplate, bool $restoring = false): Result
	{
		$result = new Result();
		$issues = [];
		$invalidParent = $this->invalidInputRuleParent($candidateTemplate);
		if ($invalidParent !== null)
		{
			try
			{
				TemplateBlockDefinitionCollection::fromTemplate($candidateTemplate, 'transition');
			}
			catch (ArgumentException $exception)
			{
				return $this->definitionRefusal($exception, $invalidParent);
			}
		}
		$candidates = $candidateTemplate[0]['Properties']['TemplateBlocks'] ?? [];
		foreach ($oldTemplate[0]['Properties']['TemplateBlocks'] ?? [] as $definitionId => $old)
		{
			if (!isset($candidates[$definitionId]) && $this->isUnusedDefinition($oldTemplate, $definitionId, $old))
			{
				continue;
			}
			$candidate = $candidates[$definitionId] ?? [];
			$explicitOutputs = $this->hasOutputAssignments($candidate);
			$activities = null;
			foreach (['Inputs', 'Outputs', 'ControlInputs', 'ControlOutputs'] as $kind)
			{
				$oldFields = $old['Contract'][$kind];
				$newFields = $candidate['Contract'][$kind] ?? [];
				$scope = $kind === 'Inputs' && ($restoring || isset($candidates[$definitionId]))
					? $candidateTemplate
					: $oldTemplate;
				if (str_starts_with($kind, 'Control'))
				{
					$scope = isset($candidates[$definitionId]) ? $candidateTemplate : $oldTemplate;
					$oldFields = array_column($oldFields, null, 'Id');
					$newFields = array_column($newFields, null, 'Id');
				}
				foreach ($oldFields as $id => $field)
				{
					$dependencies = null;
					$replacement = $newFields[$id] ?? null;
					$lost = $replacement === null;
					if (!$lost && $kind !== 'Inputs')
					{
						$ends = $kind === 'ControlInputs' ? 'Targets' : 'Sources';
						$endpoints = $replacement[$ends] ?? [];
						$unsafe = !is_array($candidate['Children'] ?? []);
						$unsafe = $unsafe || ($kind === 'Outputs'
							? (!$explicitOutputs && !is_string($replacement['Source'] ?? ''))
							: (!is_array($endpoints) || array_filter($endpoints,
								static fn(mixed $endpoint): bool => !is_string($endpoint)) !== []));
						if ($unsafe)
						{
							$dependencies = (new DependencyCollector())->collect($scope, $definitionId, $kind, $id);
							if ($dependencies === [])
							{
								continue;
							}
						}
					}
					try
					{
						if (!$lost && str_starts_with($kind, 'Control'))
						{
							$ends = $kind === 'ControlInputs' ? 'Targets' : 'Sources';
							$unchangedEmpty = array_key_exists($ends, $field) && $field[$ends] === []
								&& array_key_exists($ends, $replacement) && $replacement[$ends] === [];
							$lost = !$unchangedEmpty && ($replacement[$ends] ?? []) === [];
							foreach ($replacement[$ends] ?? [] as $endpoint)
							{
								$lost = $lost || !TemplateBlockDefinition::endpointExists($candidate['Children'] ?? [], $endpoint);
							}
						}
						if (!$lost && $kind === 'Outputs' && !$explicitOutputs)
						{
							$source = $replacement['Source'] ?? '';
							if ($source === '')
							{
								continue;
							}
							$lost = preg_match(\CBPActivity::ValuePattern, $source, $match) !== 1;
							$activities ??= array_column(
								ActivityUsageAnalyzer::collectTemplateActivities($candidate['Children'] ?? []), null, 'Name',
							);
							$activity = $activities[$match['object'] ?? ''] ?? null;
							$isInput = ($match['object'] ?? '') === TemplateBlockDefinition::INPUT_OBJECT;
							$lost = $lost || (!$isInput && $activity === null);
							if (!$lost)
							{
								$fields = $isInput ? ($candidate['Contract']['Inputs'] ?? []) : (
									($activity['Type'] ?? '') === 'NodeSubWorkflowActivity'
										? ($activity['Properties']['Outputs'] ?? [])
										: \CBPRuntime::getRuntime()->getActivityReturnProperties($activity)
								);
								// The engine resolves Base.Field through the base property when no whole key matches.
								$field = $match['field'];
								$lost = !isset($fields[$field])
									&& !(str_contains($field, '.') && isset($fields[strstr($field, '.', true)]));
							}
						}
					}
					catch (\Throwable $exception)
					{
						$dependencies ??= (new DependencyCollector())->collect($scope, $definitionId, $kind, $id);
						if ($dependencies === [])
						{
							continue;
						}

						throw $exception;
					}
					if (!$lost)
					{
						continue;
					}
					$dependencies ??= (new DependencyCollector())->collect($scope, $definitionId, $kind, $id);
					if ($dependencies === [])
					{
						continue;
					}
					foreach ($dependencies as $dependency)
					{
						$issue = [
							'code' => 'TemplateBlockDependency', 'definitionId' => $definitionId,
							'usageId' => $dependency['usageId'] ?? '',
							'activityName' => $dependency['activityName'] ?? '', 'parameter' => 'TemplateBlocks',
							'kind' => $kind, 'dependencies' => [$dependency],
							str_starts_with($kind, 'Control') ? 'portId' : 'fieldId' => $id,
						];
						$issues[] = $issue;
						$result->addError(new Error(
							Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_DEPENDENCY'), 'TemplateBlockDependency', $issue,
						));
					}
				}
			}
		}

		$this->checkExitConflicts($oldTemplate, $candidates, $result, $issues);

		$warnings = [];
		if ($result->isSuccess())
		{
			try
			{
				foreach ($candidates as $definitionId => $candidate)
				{
					foreach ($candidate['Contract']['ControlInputs'] ?? [] as $port)
					{
						TemplateBlockDefinition::validateInputPort($candidate['Contract'], $port['Id'], (string)$definitionId);
					}
					foreach ($candidate['Contract']['ControlOutputs'] ?? [] as $port)
					{
						TemplateBlockDefinition::validateOutputPort(
							$candidate['Contract'], $port['Id'], (string)$definitionId, 'transition',
						);
					}
				}
			}
			catch (ArgumentException $exception)
			{
				if (!method_exists($exception, 'getErrors'))
				{
					throw $exception;
				}
				foreach ($exception->getErrors() as $issue)
				{
					$result->addError(new Error($issue['message'], $issue['code'], $issue));
					$issues[] = $issue;
				}

				return $result->setData(['issues' => $issues, 'warnings' => []]);
			}
			$inputLinks = [];
			foreach ($oldTemplate[0]['Properties']['TemplateBlocks'] ?? [] as $definitionId => $old)
			{
				$candidate = $candidates[$definitionId] ?? null;
				if ($candidate === null)
				{
					continue;
				}
				array_push($warnings, ...$this->ruleWarnings($old, $candidate));
				if ((!$this->hasAssignments($old) && !$this->hasAssignments($candidate))
					|| $this->availabilityShape($old) === $this->availabilityShape($candidate))
				{
					continue;
				}
				$analyzer = new InputAvailabilityAnalyzer();
				$previous = $analyzer->analyze($old)->getData()['issues'];
				$oldIssues = [];
				foreach ($previous as $issue)
				{
					$oldIssues[$this->issueKey($issue)] = true;
				}
				$usages = null;
				$usedPorts = [];
				foreach ($analyzer->analyze($candidate)->getData()['issues'] as $issue)
				{
					if ($issue['reason'] !== 'UNAVAILABLE' || isset($oldIssues[$this->issueKey($issue)]))
					{
						continue;
					}
					$portId = $issue['portId'] ?? '';
					// Data of an input no usage enters yet is a publication error, not a reason to refuse the edit.
					$usedPorts[$portId] ??= $portId === ''
						|| $this->isUsedInput(
							$inputLinks['old'] ??= $this->inputLinks($oldTemplate),
							(string)$definitionId,
							$portId,
						)
						|| $this->isUsedInput(
							$inputLinks['candidate'] ??= $this->inputLinks($candidateTemplate),
							(string)$definitionId,
							$portId,
						);
					if (!$usedPorts[$portId])
					{
						continue;
					}
					$usages ??= array_filter(ActivityUsageAnalyzer::collectTemplateActivities($oldTemplate),
						static fn(array $activity): bool => ($activity['Type'] ?? '') === 'NodeSubWorkflowActivity'
							&& ($activity['Properties']['DefinitionId'] ?? '') === $definitionId);
					foreach ($usages === [] ? [['Name' => '']] : $usages as $usage)
					{
						$dependency = array_replace($issue, ['usageId' => $usage['Name']]);
						$refusal = array_replace($dependency, [
							'code' => 'TemplateBlockDependency', 'kind' => 'Inputs', 'usageId' => $usage['Name'],
							'dependencies' => [$dependency],
						]);
						$issues[] = $refusal;
						$result->addError(new Error(
							Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_DEPENDENCY'), 'TemplateBlockDependency', $refusal,
						));
					}
				}
			}
		}

		if ($result->isSuccess())
		{
			try
			{
				$this->checkOutputTransition($oldTemplate, $candidateTemplate, $result, $issues);
			}
			catch (ArgumentException $exception)
			{
				return $this->definitionRefusal($exception, '');
			}
		}

		return $result->setData(['issues' => $issues, 'warnings' => $warnings]);
	}

	/**
	 * Indexes the block usages and the link targets of a template in one pass,
	 * so every control input of every block is checked without walking the template again.
	 *
	 * @return array{usages: array<string, list<string>>, targets: array<string, true>}
	 */
	private function inputLinks(array $template): array
	{
		$usages = [];
		$targets = [];
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $activity)
		{
			$definitionId = $activity['Properties']['DefinitionId'] ?? '';
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity' && is_string($definitionId))
			{
				$usages[$definitionId][] = (string)($activity['Name'] ?? '');
			}
			$links = $activity['Properties']['Links'] ?? [];
			foreach (is_array($links) ? $links : [] as $link)
			{
				$target = $link[1] ?? '';
				if (is_string($target))
				{
					$targets[$target] = true;
				}
			}
		}

		return ['usages' => $usages, 'targets' => $targets];
	}

	private function isUsedInput(array $inputLinks, string $definitionId, string $portId): bool
	{
		foreach ($inputLinks['usages'][$definitionId] ?? [] as $usageId)
		{
			if (isset($inputLinks['targets'][$usageId . ':' . $portId]))
			{
				return true;
			}
		}

		return false;
	}

	private function checkExitConflicts(array $oldTemplate, array $candidates, Result $result, array &$issues): void
	{
		$previous = $oldTemplate[0]['Properties']['TemplateBlocks'] ?? [];
		foreach ($candidates as $definitionId => $candidate)
		{
			$oldSources = [];
			$oldPorts = $previous[$definitionId]['Contract']['ControlOutputs'] ?? [];
			foreach (is_array($oldPorts) ? $oldPorts : [] as $port)
			{
				if (is_array($port) && is_array($port['Sources'] ?? null))
				{
					$oldSources[(string)($port['Id'] ?? '')] = $port['Sources'];
				}
			}
			$contract = is_array($candidate) ? ($candidate['Contract'] ?? null) : null;
			foreach (TemplateBlockDefinition::exitConflicts(is_array($contract) ? $contract : []) as $conflict)
			{
				$endpoint = $conflict['endpoint'];
				$attached = array_values(array_filter($conflict['portIds'], static fn(string $portId): bool =>
					in_array($endpoint, $oldSources[$portId] ?? [], true)));
				// The port that already led from this exit keeps it; every port that newly takes it is refused.
				$owner = $attached[0] ?? $conflict['portIds'][0];
				foreach ($conflict['portIds'] as $portId)
				{
					if ($portId === $owner || in_array($portId, $attached, true))
					{
						continue;
					}
					$issue = [
						'code' => 'TemplateBlockEndpoint',
						'message' => Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_CONTROL_EXIT_SHARED'),
						'definitionId' => (string)$definitionId,
						'portId' => $portId,
						'parameter' => 'ControlOutputs.' . $portId . '.Sources',
						'endpoint' => $endpoint,
					];
					$issues[] = $issue;
					$result->addError(new Error($issue['message'], $issue['code'], $issue));
				}
			}
		}
	}

	private function hasOutputAssignments(array $definition): bool
	{
		foreach ($definition['Contract']['ControlOutputs'] ?? [] as $port)
		{
			if (array_key_exists('Outputs', $port))
			{
				return true;
			}
		}

		return false;
	}

	private function checkOutputTransition(array $old, array $candidate, Result $result, array &$issues): void
	{
		$definitions = $candidate[0]['Properties']['TemplateBlocks'] ?? [];
		$previousDefinitions = $old[0]['Properties']['TemplateBlocks'] ?? [];
		$explicit = array_filter(array_intersect_key($definitions, $previousDefinitions),
			$this->hasOutputAssignments(...));
		foreach ($previousDefinitions as $id => $definition)
		{
			if ($this->hasOutputAssignments($definition))
			{
				$explicit[$id] = $definition;
			}
		}
		if ($explicit === [])
		{
			return;
		}
		$refusals = [];
		$analyzer = new OutputAvailabilityAnalyzer();
		$before = $analyzer->analyze($old)->getData();
		$after = $analyzer->analyze($candidate)->getData();
		$oldIssues = [];
		foreach ($before['issues'] as $issue)
		{
			$oldIssues[$this->outputIssueKey($issue)] = true;
		}
		foreach ($after['issues'] as $issue)
		{
			if (isset($previousDefinitions[$issue['definitionId']], $explicit[$issue['definitionId']])
				&& !isset($oldIssues[$this->outputIssueKey($issue)]))
			{
				$this->addOutputRefusal($result, $issues, $refusals, $issue['definitionId'], $issue['portId'], $issue);
			}
		}
		$collector = new DependencyCollector();
		foreach ($explicit as $definitionId => $unused)
		{
			$definition = $definitions[$definitionId] ?? null;
			$previous = $previousDefinitions[$definitionId] ?? null;
			if ($definition === null)
			{
				continue;
			}
			$ports = array_column($definition['Contract']['ControlOutputs'], null, 'Id');
			$dependencies = [];
			foreach ($previous['Contract']['ControlOutputs'] ?? [] as $port)
			{
				$remaining = isset($ports[$port['Id']])
					? TemplateBlockOutputService::forPort($definition['Contract'], $port['Id']) : [];
				foreach (TemplateBlockOutputService::forPort($previous['Contract'], $port['Id']) as $id => $descriptor)
				{
					if (array_key_exists($id, $remaining))
					{
						continue;
					}
					$dependencies['old'][$id] ??= $collector->collect($old, $definitionId, 'Outputs', $id);
					foreach ($dependencies['old'][$id] as $dependency)
					{
						if ($this->reachesPort($before, $dependency, $port['Id']))
						{
							$this->addOutputRefusal($result, $issues, $refusals, $definitionId, $port['Id'], $dependency);
						}
					}
				}
			}
			$activities = null;
			foreach ($ports as $port)
			{
				foreach (TemplateBlockOutputService::forPort($definition['Contract'], $port['Id']) as $id => $descriptor)
				{
					if (($descriptor['Source'] ?? '') === '')
					{
						continue;
					}
					$dependencies['new'][$id] ??= $collector->collect($candidate, $definitionId, 'Outputs', $id);
					$consumers = array_filter($dependencies['new'][$id],
						fn(array $dependency): bool => $this->reachesPort($after, $dependency, $port['Id']));
					if ($consumers === [])
					{
						continue;
					}
					$activities ??= array_column(
						ActivityUsageAnalyzer::collectTemplateActivities($definition['Children']), null, 'Name');
					if ($this->outputSourceExists($descriptor['Source'], $definition, $activities))
					{
						continue;
					}
					foreach ($consumers as $dependency)
					{
						$this->addOutputRefusal($result, $issues, $refusals, $definitionId, $port['Id'], $dependency);
					}
				}
			}
		}
	}

	private function reachesPort(array $analysis, array $dependency, string $portId): bool
	{
		return in_array($portId,
			$analysis['reachability'][$dependency['usageId'] ?? ''][$dependency['activityName']] ?? [], true);
	}

	private function outputSourceExists(string $source, array $definition, array $activities): bool
	{
		if (preg_match(\CBPActivity::ValuePattern, $source, $match) !== 1)
		{
			return false;
		}
		$nativeSource = SourceType::getObjectSourceType($match['object'], $match['field']);
		if ($nativeSource[0] !== SourceType::Activity)
		{
			// Context-owned sources are validated by the write service's trusted value lookup.
			return true;
		}
		$field = $nativeSource[2];
		if ($match['object'] === TemplateBlockDefinition::INPUT_OBJECT)
		{
			$fields = $definition['Contract']['Inputs'];
		}
		else
		{
			$activity = $activities[$match['object']] ?? null;
			if ($activity === null)
			{
				return false;
			}
			$fields = ($activity['Type'] ?? '') === 'NodeSubWorkflowActivity'
				? ($activity['Properties']['Outputs'] ?? [])
				: \CBPRuntime::getRuntime()->getActivityReturnProperties($activity);
			if (!isset($fields[explode('.', $field, 2)[0]]))
			{
				try
				{
					\CBPRuntime::getRuntime()->includeActivityFile($activity['Type']);
					$native = \CBPActivity::createInstance($activity['Type'], $activity['Name'], $activity);
				}
				catch (\Throwable)
				{
					// A malformed client activity declares nothing, so its consumers get an addressed refusal.
					$native = null;
				}
				$fields += ($native?->getPropertiesTypes() ?? [])
					+ array_fill_keys($native?->getRawPropertyNames() ?? [], []);
			}
		}

		return isset($fields[$field]) || (str_contains($field, '.') && isset($fields[strstr($field, '.', true)]));
	}

	private function outputIssueKey(array $issue): string
	{
		return serialize(array_map(static fn(string $key): mixed => $issue[$key] ?? null, [
			'definitionId', 'usageId', 'portId', 'fieldId', 'activityName', 'parameter',
		]));
	}

	private function addOutputRefusal(
		Result $result, array &$issues, array &$refusals, string $definitionId, string $portId, array $dependency,
	): void
	{
		$issue = array_replace($dependency, ['code' => 'TemplateBlockDependency', 'kind' => 'Outputs',
			'definitionId' => $definitionId, 'portId' => $portId, 'parameter' => 'TemplateBlocks',
			'dependencies' => [$dependency]]);
		$key = $this->outputIssueKey($issue) . serialize($dependency['parameter']);
		if (isset($refusals[$key]))
		{
			return;
		}
		$refusals[$key] = true;
		$issues[] = $issue;
		$result->addError(new Error(Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_DEPENDENCY'),
			'TemplateBlockDependency', $issue));
	}

	private function invalidInputRuleParent(array $template): ?string
	{
		$properties = $template[0]['Properties'] ?? [];
		if (!is_array($properties)
			|| (array_key_exists('TemplateBlocks', $properties) && !is_array($properties['TemplateBlocks'])))
		{
			return '';
		}
		foreach ($properties['TemplateBlocks'] ?? [] as $definitionId => $definition)
		{
			if (!is_array($definition) || !is_string($definition['Id'] ?? null)
				|| $definition['Id'] !== (string)$definitionId || !is_array($definition['Contract'] ?? null)
				|| !is_array($definition['Contract']['ControlInputs'] ?? null)
				|| !is_array($definition['Contract']['Inputs'] ?? null)
				|| !is_array($definition['Contract']['ControlOutputs'] ?? null)
				|| !is_array($definition['Contract']['Outputs'] ?? null))
			{
				return (string)$definitionId;
			}
			foreach (array_merge($definition['Contract']['ControlInputs'], $definition['Contract']['ControlOutputs']) as $port)
			{
				if (!is_array($port) || !is_string($port['Id'] ?? null) || $port['Id'] === '')
				{
					return (string)$definitionId;
				}
			}
		}

		return null;
	}

	private function definitionRefusal(ArgumentException $exception, string $definitionId): Result
	{
		$issues = method_exists($exception, 'getErrors') ? $exception->getErrors() : [[
			'code' => 'TemplateBlockDefinition', 'message' => $exception->getMessage(),
			'parameter' => $exception->getParameter(), 'definitionId' => $definitionId,
		]];
		$result = new Result();
		foreach ($issues as $issue)
		{
			$result->addError(new Error($issue['message'], $issue['code'], $issue));
		}

		return $result->setData(['issues' => $issues, 'warnings' => []]);
	}

	private function issueKey(array $issue): string
	{
		return serialize(array_intersect_key($issue,
			array_flip(['portId', 'fieldId', 'activityName', 'parameter', 'reason'])));
	}

	private function hasAssignments(array $definition): bool
	{
		foreach ($definition['Contract']['ControlInputs'] as $port)
		{
			if (array_key_exists('Inputs', $port))
			{
				return true;
			}
		}

		return false;
	}

	private function availabilityShape(array $definition): array
	{
		$ports = [];
		foreach ($definition['Contract']['ControlInputs'] as $port)
		{
			$ports[] = [$port['Id'], $port['Targets'], array_key_exists('Inputs', $port)
				? array_keys($port['Inputs']) : null];
		}
		$outputs = [];
		foreach ($definition['Contract']['ControlOutputs'] as $port)
		{
			$explicit = array_key_exists('Outputs', $port);
			$sources = [];
			foreach (TemplateBlockOutputService::forPort($definition['Contract'], $port['Id']) as $id => $descriptor)
			{
				$sources[$id] = $descriptor['Source'] ?? null;
			}
			$outputs[] = [$port['Id'], $explicit, $explicit ? $port['Sources'] : null, $sources];
		}
		$children = static function (array $activities) use (&$children): array {
			return array_map(static fn(array $activity): array => [
				$activity['Name'], $activity['Properties'] ?? [], $children($activity['Children'] ?? []),
			], $activities);
		};

		return [array_keys($definition['Contract']['Inputs']), $ports, $children($definition['Children']),
			$definition['Links'], $outputs];
	}

	private function ruleWarnings(array $old, array $candidate): array
	{
		$rules = static function (array $definition): array {
			$rules = [];
			foreach ($definition['Contract']['ControlInputs'] as $port)
			{
				$explicit = array_key_exists('Inputs', $port);
				foreach ($explicit ? $port['Inputs'] : $definition['Contract']['Inputs'] as $id => $descriptor)
				{
					$hasDefault = array_key_exists('Default', $descriptor)
						&& ($explicit || ($descriptor['Type'] ?? '') !== 'document');
					$rules[$port['Id']][$id] = [\CBPHelper::getBool($descriptor['Required'] ?? false),
						$hasDefault, $hasDefault ? $descriptor['Default'] : null];
				}
			}

			return $rules;
		};
		$before = $rules($old);
		$warnings = [];
		foreach ($rules($candidate) as $portId => $fields)
		{
			foreach ($fields as $fieldId => $rule)
			{
				$previous = $before[$portId][$fieldId] ?? [false, false, null];
				if (($rule[0] && !$previous[0]) || array_slice($rule, 1) !== array_slice($previous, 1))
				{
					$warnings[] = ['code' => 'TemplateBlockInputRuleChanged', 'definitionId' => $candidate['Id'],
						'portId' => $portId, 'fieldId' => $fieldId,
						'parameter' => 'ControlInputs.' . $portId . '.Inputs',
					];
				}
			}
		}

		return $warnings;
	}

	private function isUnusedDefinition(array $template, string $definitionId, array $definition): bool
	{
		unset($template[0]['Properties']['TemplateBlocks'][$definitionId]);
		$activities = ActivityUsageAnalyzer::collectTemplateActivities($template);
		foreach ($template[0]['Properties']['TemplateBlocks'] ?? [] as $otherDefinition)
		{
			$activities = array_merge($activities,
				ActivityUsageAnalyzer::collectTemplateActivities($otherDefinition['Children'] ?? []));
		}
		foreach ($activities as $activity)
		{
			if (($activity['Type'] ?? '') === 'NodeSubWorkflowActivity'
				&& ($activity['Properties']['DefinitionId'] ?? '') === $definitionId)
			{
				return false;
			}
		}
		$executable = TemplateBlockMetadataPolicy::withoutLiteralMetadata($template, 'template');
		$outerTemplate = $executable;
		unset($outerTemplate[0]['Properties']['TemplateBlocks']);
		$otherDefinitions = $executable[0]['Properties']['TemplateBlocks'] ?? [];
		foreach (array_keys($definition['Contract']['Inputs'] ?? []) as $id)
		{
			if (ExpressionReferenceScanner::hasExactReference($outerTemplate, 'TemplateBlockInput', $id))
			{
				return false;
			}
		}
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($definition['Children'] ?? []) as $inner)
		{
			$fields = \CBPRuntime::getRuntime()->getActivityReturnProperties($inner);
			foreach (array_keys($fields + ($inner['Properties'] ?? [])) as $field)
			{
				$scopes = [$outerTemplate];
				foreach ($otherDefinitions as $otherDefinition)
				{
					$localNames = array_column(
						ActivityUsageAnalyzer::collectTemplateActivities($otherDefinition['Children'] ?? []), 'Name');
					if (!in_array($inner['Name'], $localNames, true))
					{
						$scopes[] = $otherDefinition;
					}
				}
				if (ExpressionReferenceScanner::hasExactReference($scopes, $inner['Name'], $field))
				{
					return false;
				}
			}
		}

		return true;
	}
}
