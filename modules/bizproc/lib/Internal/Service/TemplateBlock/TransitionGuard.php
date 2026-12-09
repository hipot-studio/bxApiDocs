<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Public\Service\Template\ExpressionReferenceScanner;
use Bitrix\Bizproc\Public\Service\Template\TemplateBlockMetadataPolicy;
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
			$activities = null;
			foreach (['Inputs', 'Outputs', 'ControlInputs', 'ControlOutputs'] as $kind)
			{
				$oldFields = $old['Contract'][$kind];
				$newFields = $candidate['Contract'][$kind] ?? [];
				// A restored snapshot replaces the block as a whole, so an input it drops matters only while the
				// snapshot itself still refers to it. Ports and outputs are consumed outside the block by usages.
				$scope = $restoring && $kind === 'Inputs' ? $candidateTemplate : $oldTemplate;
				if (str_starts_with($kind, 'Control'))
				{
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
							? !is_string($replacement['Source'] ?? '')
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
							$lost = ($replacement[$ends] ?? []) === [];
							foreach ($replacement[$ends] ?? [] as $endpoint)
							{
								$lost = $lost || !TemplateBlockDefinition::endpointExists($candidate['Children'] ?? [], $endpoint);
							}
						}
						if (!$lost && $kind === 'Outputs')
						{
							$source = $replacement['Source'] ?? '';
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
							'activityName' => $dependency['activityName'], 'parameter' => 'TemplateBlocks',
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
				foreach ($analyzer->analyze($candidate)->getData()['issues'] as $issue)
				{
					if ($issue['reason'] !== 'UNAVAILABLE' || isset($oldIssues[$this->issueKey($issue)]))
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

		return $result->setData(['issues' => $issues, 'warnings' => $warnings]);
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
				|| !is_array($definition['Contract']['Inputs'] ?? null))
			{
				return (string)$definitionId;
			}
			foreach ($definition['Contract']['ControlInputs'] as $port)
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
		$children = static function (array $activities) use (&$children): array {
			return array_map(static fn(array $activity): array => [
				$activity['Name'], $activity['Properties'] ?? [], $children($activity['Children'] ?? []),
			], $activities);
		};

		return [array_keys($definition['Contract']['Inputs']), $ports, $children($definition['Children']),
			$definition['Links'], array_column($definition['Contract']['Outputs'], 'Source')];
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
		$outerTemplate = $template;
		unset($outerTemplate[0]['Properties']['TemplateBlocks']);
		// A definition description is literal text: an example reference in it reads nothing.
		$executable = TemplateBlockMetadataPolicy::withoutLiteralMetadata($template, 'template');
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
