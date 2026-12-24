<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockOutputService;
use Bitrix\Bizproc\Public\Service\Template\ExpressionReferenceScanner;
use Bitrix\Bizproc\Public\Service\Template\TemplateBlockMetadataPolicy;
use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinition;
use Bitrix\Bizproc\Workflow\Template\Fragment\ReferenceRewriter;
use Bitrix\Bizproc\Workflow\Template\SourceType;

final class DependencyCollector
{
	public function collect(array $template, string $definitionId, string $kind, string $id): array
	{
		if ($kind === 'Inputs')
		{
			$definition = $template[0]['Properties']['TemplateBlocks'][$definitionId] ?? [];
			$references = [];
			foreach ($this->collectInputReferences($definition['Children'] ?? []) as $reference)
			{
				if ($this->matchesReferenceField($reference['fieldId'], $id))
				{
					$references[] = array_replace($reference, ['fieldId' => $id]);
				}
			}
			$contract = $definition['Contract'] ?? [];
			foreach ($contract['ControlOutputs'] ?? [] as $port)
			{
				$prefix = array_key_exists('Outputs', $port) ? 'ControlOutputs.' . $port['Id'] . '.' : '';
				foreach (TemplateBlockOutputService::forPort($contract, $port['Id']) as $outputId => $descriptor)
				{
					foreach ($this->referencePaths($descriptor['Source'] ?? null, TemplateBlockDefinition::INPUT_OBJECT,
						$id, $prefix . 'Outputs.' . $outputId . '.Source') as $parameter)
					{
						$references[] = ['fieldId' => $id, 'parameter' => $parameter];
					}
				}
			}
			$unique = [];
			foreach ($references as $reference)
			{
				$unique[serialize($reference)] = $reference;
			}
			$references = array_values($unique);
			$dependencies = [];
			foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $usage)
			{
				if (($usage['Type'] ?? '') === 'NodeSubWorkflowActivity'
					&& ($usage['Properties']['DefinitionId'] ?? '') === $definitionId)
				{
					foreach ($references as $reference)
					{
						$dependencies[] = $reference + ['usageId' => $usage['Name']];
					}
				}
			}

			return $dependencies === [] ? $references : $dependencies;
		}
		$dependencies = [];
		// A definition description is literal text: an example reference in it is no consumer.
		$executable = TemplateBlockMetadataPolicy::withoutLiteralMetadata($template, 'template');
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $usage)
		{
			if (($usage['Type'] ?? '') !== 'NodeSubWorkflowActivity'
				|| ($usage['Properties']['DefinitionId'] ?? '') !== $definitionId)
			{
				continue;
			}
			$name = $usage['Name'];
			if ($kind === 'Outputs')
			{
				foreach (ActivityUsageAnalyzer::collectTemplateActivities($executable) as $activity)
				{
					foreach ($this->referencePaths($activity['Properties'] ?? [], $name, $id, 'Properties') as $parameter)
					{
						$dependencies[] = [
							'usageId' => $name,
							'activityName' => $activity['Name'],
							'fieldId' => $id,
							'parameter' => $parameter,
						];
					}
				}
			}
			else
			{
				foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $activity)
				{
					foreach ($activity['Properties']['Links'] ?? [] as $link)
					{
						$index = $kind === 'ControlInputs' ? 1 : 0;
						if (($link[$index] ?? '') === $name . ':' . $id)
						{
							$dependencies[] = ['usageId' => $name, 'activityName' => $activity['Name'], 'endpoint' => $link];
						}
					}
				}
			}
		}

		return $dependencies;
	}

	/** @return list<array{activityName: string, fieldId: string, parameter: string}> */
	public function collectInputReferences(array $activities): array
	{
		return $this->collectObjectReferences($activities, TemplateBlockDefinition::INPUT_OBJECT);
	}

	/** @return list<array{activityName: string, fieldId: string, parameter: string}> */
	public function collectObjectReferences(array $activities, string $referenceObject): array
	{
		return $this->collectObjectsReferences($activities, [$referenceObject])[$referenceObject];
	}

	/**
	 * Collects the references to several objects in one pass over the activities.
	 *
	 * @param list<string> $referenceObjects
	 * @return array<string, list<array{activityName: string, fieldId: string, parameter: string}>>
	 */
	public function collectObjectsReferences(array $activities, array $referenceObjects): array
	{
		$requested = [];
		foreach ($referenceObjects as $referenceObject)
		{
			$requested[strtolower($referenceObject)][] = $referenceObject;
		}
		$references = array_fill_keys($referenceObjects, []);
		foreach (ActivityUsageAnalyzer::collectTemplateActivities($activities) as $activity)
		{
			foreach ($activity['Properties'] ?? [] as $property => $value)
			{
				$path = 'Properties.' . $property;
				[$fields, $index] = $this->propertyReferences($value, $path, (string)$property);
				foreach ($fields as [$object, $field])
				{
					$owners = $requested[strtolower($object)] ?? [];
					if ($owners === [])
					{
						continue;
					}
					$paths = array_keys($index[strtolower($object)][$this->fieldIndexKey($field)] ?? []);
					foreach ($paths === [] ? [$path] : $paths as $parameter)
					{
						$reference = ['activityName' => $activity['Name'] ?? '', 'fieldId' => $field,
							'parameter' => $parameter];
						foreach ($owners as $owner)
						{
							$references[$owner][serialize($reference)] = $reference;
						}
					}
				}
			}
		}

		return array_map('array_values', $references);
	}

	private function referencePaths(mixed $value, string $object, string $field, string $path): array
	{
		[, $index] = $this->propertyReferences($value, $path);

		return array_keys($index[strtolower($object)][$this->fieldIndexKey($field)] ?? []);
	}

	private function propertyReferences(mixed $value, string $path, ?string $property = null): array
	{
		$decoded = $this->decodeRules($value, $property === null ? str_ends_with($path, '.Rules') : $property === 'Rules');
		$fields = [];
		foreach (ExpressionReferenceScanner::collectReferences($property) as $reference)
		{
			$fields[serialize($reference)] = $reference;
		}
		// Preserve scanner discovery order before adding contextual field pairs.
		$fieldReferences = $this->fieldReferences($decoded, $property ?? substr($path, strrpos($path, '.') + 1));
		$index = $this->indexReferencePaths($value, $decoded, $path, $fields, $fieldReferences);
		foreach ($fieldReferences as $reference)
		{
			$fields[serialize($reference)] = $reference;
		}

		return [array_values($fields), $index];
	}

	private function indexReferencePaths(
		mixed $value, mixed $decoded, string $path, array &$fields, ?array $fieldReferences = null,
	): array
	{
		$index = [];
		if (!is_array($value))
		{
			$references = ExpressionReferenceScanner::collectReferences($decoded);
			foreach ($references as $reference)
			{
				$fields[serialize($reference)] = $reference;
				$this->indexReference($index, $reference, $path);
			}
			if (is_string($value) && str_ends_with($path, '.Rules'))
			{
				foreach ($fieldReferences ?? $this->fieldReferences($decoded, 'Rules') as $reference)
				{
					$this->indexReference($index, $reference, $path);
				}
			}

			return $index;
		}

		$isPair = array_is_list($value) && count($value) === 2;
		$object = $isPair ? $value[0] : ($value['object'] ?? null);
		$field = $isPair ? $value[1] : ($value['fieldId'] ?? $value['field'] ?? null);
		if (is_string($object) && is_string($field))
		{
			$reference = [$object, $field];
			$fields[serialize($reference)] = $reference;
			$this->indexReference($index, $reference, $path);
		}
		// A matching pair reports its container instead of its nested field properties.
		$pairIndex = $index;
		foreach ($value as $key => $item)
		{
			$childPath = $path . '.' . $key;
			foreach ([[(string)$key, (string)$key], [$item, $decoded[$key]]] as [$original, $child])
			{
				foreach ($this->indexReferencePaths($original, $child, $childPath, $fields) as $object => $fieldPaths)
				{
					foreach ($fieldPaths as $field => $paths)
					{
						if (!isset($pairIndex[$object][$field]))
						{
							$index[$object][$field] = ($index[$object][$field] ?? []) + $paths;
						}
					}
				}
			}
		}

		return $index;
	}

	private function fieldReferences(mixed $value, string $property): array
	{
		if (!is_array($value))
		{
			return [];
		}
		$references = [];
		foreach ((new ReferenceRewriter())->collectTemplateBlockFieldReferences([[
			'Properties' => [$property => $value],
		]]) as $entry)
		{
			$references[] = [$entry['object'], $entry['field']];
		}

		return $references;
	}

	private function indexReference(array &$index, array $reference, string $path): void
	{
		[$object, $field] = $reference;
		$field = SourceType::getObjectSourceType(TemplateBlockDefinition::INPUT_OBJECT, $field)[2];
		if (str_ends_with($field, '_printable'))
		{
			$field = substr($field, 0, -10);
		}
		// Field paths also depend on their prefixes, as in matchesReferenceField().
		$field = strtolower($field);
		while (true)
		{
			$index[strtolower($object)][$field][$path] = true;
			$dot = strrpos($field, '.');
			if ($dot === false)
			{
				break;
			}
			$field = substr($field, 0, $dot);
		}
	}

	private function fieldIndexKey(string $field): string
	{
		return strtolower(SourceType::getObjectSourceType(TemplateBlockDefinition::INPUT_OBJECT, $field)[2]);
	}

	private function matchesReferenceField(string $reference, string $field): bool
	{
		$reference = SourceType::getObjectSourceType(TemplateBlockDefinition::INPUT_OBJECT, $reference)[2];
		$field = SourceType::getObjectSourceType(TemplateBlockDefinition::INPUT_OBJECT, $field)[2];

		return ExpressionReferenceScanner::matchesField($reference, $field);
	}

	private function decodeRules(mixed $value, bool $rules = false): mixed
	{
		if ($rules && is_string($value))
		{
			$decoded = json_decode($value, true);
			if (is_array($decoded))
			{
				$value = $decoded;
			}
		}
		if (is_array($value))
		{
			foreach ($value as $key => $item)
			{
				$value[$key] = $this->decodeRules($item, $key === 'Rules');
			}
		}

		return $value;
	}
}
