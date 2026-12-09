<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\DocumentSource;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Web\Json;

final class ReplayFieldSchema
{
	/**
	 * Describes the editable input shared by the test form and the production capture.
	 *
	 * @return array{returnProperties: array, createProperties: array, replayReturnProperties: array,
	 *     replayCreateProperties: array, schemaHash: string, notReplayableCreateFields: list<string>,
	 *     createValuesClass: class-string|null}
	 */
	public function describe(array $node, array $documentType, DocumentSource $source, array $template): array
	{
		$returnProperties = $this->getReturnProperties($node);
		$createFields = $this->getCreateFields($documentType, $source, $template);
		$createProperties = $this->normalizeProperties($createFields);
		$replayCreateProperties = $this->normalizeProperties($this->keepReplayFields($createFields));
		$replayReturnProperties = $this->getReplayReturnProperties($node, $returnProperties);
		$compatibility = [
			'triggerType' => $node['Type'],
			'documentType' => array_values($documentType),
			'canCreate' => $source->canCreate,
			'createActivity' => $source->createActivityClass,
			'returns' => $this->describeCompatibility($replayReturnProperties),
			'fields' => $this->describeCompatibility($source->createActivityClass === null
				? array_intersect_key($replayCreateProperties, array_flip($source->createFieldNames))
				: $replayCreateProperties
			),
		];

		return [
			'returnProperties' => $returnProperties,
			'createProperties' => $createProperties,
			'replayReturnProperties' => $replayReturnProperties,
			'replayCreateProperties' => $replayCreateProperties,
			'schemaHash' => hash('sha256', Json::encode($this->canonicalize($compatibility))),
			'notReplayableCreateFields' => $this->findNotReplayableCreateFields($documentType, $source, $createFields),
			'createValuesClass' => $source->createActivityTranslatesValues ? $source->createActivityClass : null,
		];
	}

	/** @return list<string> */
	private function findNotReplayableCreateFields(array $documentType, DocumentSource $source, array $fields): array
	{
		if ($source->createActivityClass === null || $source->createActivityTranslatesValues)
		{
			return [];
		}
		$documentFields = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($documentType) ?? [];

		return array_map('strval', array_keys(array_diff_key($fields, $documentFields)));
	}

	private function getReturnProperties(array $node): array
	{
		$triggerClass = 'CBP' . $node['Type'];
		\CBPRuntime::getRuntime()->includeActivityFile($node['Type']);
		$resolved = array_flip($triggerClass::getTestRunResolvedReturnNames());

		return array_filter(
			\CBPRuntime::getRuntime()->getActivityReturnProperties($node),
			static fn(array $property, string|int $name): bool =>
				($property['Type'] ?? null) !== FieldType::DOCUMENT
				&& !isset($resolved[$name])
			,
			ARRAY_FILTER_USE_BOTH,
		);
	}

	private function getReplayReturnProperties(array $node, array $properties): array
	{
		$description = \CBPRuntime::getRuntime()->getActivityDescription($node['Type']);
		$declared = $description['RETURN'] ?? [];
		foreach ($description['ADDITIONAL_RESULT'] ?? [] as $propertyKey)
		{
			if (is_array($node['Properties'][$propertyKey] ?? null))
			{
				$declared = array_replace($declared, $node['Properties'][$propertyKey]);
			}
		}
		$restricted = [];
		foreach ($properties as $name => $property)
		{
			$restricted[$name] = $property + array_intersect_key(
				$declared[$name] ?? [], array_flip(['Editable', 'ReadOnly', 'System']),
			);
		}

		return array_intersect_key($properties, $this->keepReplayFields($restricted));
	}

	private function getCreateFields(array $documentType, DocumentSource $source, array $template): array
	{
		if (!$source->canCreate)
		{
			return [];
		}

		if ($source->createActivityClass !== null)
		{
			$fields = self::keepFieldsTheFormCanFill(
				$documentType, $source->createActivityClass::getTestRunDocumentFields($documentType),
			);
		}
		else
		{
			$documentFields = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($documentType) ?? [];
			$names = array_unique([...$source->createFieldNames, ...$this->findUsedDocumentFields($template)]);
			$fields = [];
			foreach ($names as $name)
			{
				if (
					is_array($documentFields[$name] ?? null)
					&& ($documentFields[$name]['Editable'] ?? true) !== false
				)
				{
					$fields[$name] = $documentFields[$name];
				}
			}
		}

		return $fields;
	}

	private function normalizeProperties(array $fields): array
	{
		$properties = [];
		foreach ($fields as $name => $property)
		{
			$property['Id'] ??= $name;
			$properties[$name] = FieldType::normalizeProperty($property);
		}

		return $properties;
	}

	/** @return array<string, array> */
	public static function keepFieldsTheFormCanFill(array $documentType, array $fields): array
	{
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();

		return array_filter(
			$fields,
			static fn(mixed $field): bool => is_array($field)
				&& ($field['BaseType'] ?? null) !== FieldType::FILE
				&& $documentService->getFieldTypeObject($documentType, $field) !== null
			,
		);
	}

	private function keepReplayFields(array $fields): array
	{
		return array_filter(
			$fields,
			static fn(array $field): bool => ($field['Editable'] ?? true) !== false
				&& empty($field['ReadOnly']) && empty($field['System'])
				&& !in_array($field['Type'] ?? null, [FieldType::FILE, FieldType::DOCUMENT], true)
				&& !in_array($field['BaseType'] ?? null, [FieldType::FILE, FieldType::DOCUMENT], true)
			,
		);
	}

	private function findUsedDocumentFields(array $template): array
	{
		$data = $template['TEMPLATE_DATA'] ?? $template;
		$entity = WorkflowTemplateTable::createObject();
		$entity->setTemplate($data['TEMPLATE'] ?? []);
		$entity->setVariables(is_array($data['VARIABLES'] ?? null) ? $data['VARIABLES'] : []);
		$entity->setParameters(is_array($data['PARAMETERS'] ?? null) ? $data['PARAMETERS'] : []);

		return array_map('strval', $entity->findUsedSourceKeys(SourceType::DocumentField));
	}

	private function describeCompatibility(array $properties): array
	{
		$fields = [];
		foreach ($properties as $name => $property)
		{
			$options = $property['Options'] ?? null;
			$settings = is_array($property['Settings'] ?? null) ? $property['Settings'] : [];
			$groupItems = [];
			foreach (is_array($settings['Groups'] ?? null) ? $settings['Groups'] : [] as $group)
			{
				if (is_array($group['items'] ?? null))
				{
					$groupItems = [...$groupItems, ...array_keys($group['items'])];
				}
			}
			$fields[$name] = [
				'Type' => $property['Type'] ?? null,
				'BaseType' => $property['BaseType'] ?? null,
				'Multiple' => $property['Multiple'] ?? false,
				'Required' => $property['Required'] ?? false,
				'Options' => is_array($options) ? $this->sortKeys(array_keys($options)) : $options,
				'Settings' => [
					'groupItems' => array_values(array_unique($this->sortKeys($groupItems))),
					'entity' => $settings['entity']['id'] ?? null,
				],
			];
		}

		return $fields;
	}

	/** @return list<string> */
	private function sortKeys(array $keys): array
	{
		$keys = array_map('strval', $keys);
		sort($keys, SORT_STRING);

		return $keys;
	}

	private function canonicalize(mixed $value): mixed
	{
		if (!is_array($value))
		{
			return $value;
		}
		if (!array_is_list($value))
		{
			ksort($value);
		}

		return array_map($this->canonicalize(...), $value);
	}
}
