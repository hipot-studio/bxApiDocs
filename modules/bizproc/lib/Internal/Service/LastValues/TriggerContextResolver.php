<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\LastValues;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Internal\Service\Activity\ComplexActivityService;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Service\TestRun\DocumentSourceResolver;
use Bitrix\Bizproc\Public\Service\TestRun\ReplayFieldSchema;
use Bitrix\Main\Type\DateTime;

final class TriggerContextResolver
{
	private const SCHEMA_LIMIT = 256;
	private const SCHEMA_TTL = 60;

	/**
	 * Schemas of exact template versions; the TTL bounds how long a change of the document fields
	 * stays unseen.
	 *
	 * @var array<string, array{expires: int, documentType: array, schema: array}>
	 */
	private static array $schemas = [];

	private readonly \Closure $describeNode;
	private readonly \Closure $resolveDocumentType;

	public function __construct(
		?\Closure $describeNode = null,
		?\Closure $resolveDocumentType = null,
		private readonly DocumentSourceResolver $sourceResolver = new DocumentSourceResolver(),
		private readonly ReplayFieldSchema $fieldSchema = new ReplayFieldSchema(),
	)
	{
		$this->describeNode = $describeNode ?? static fn(string $type) =>
			\CBPRuntime::getRuntime()->getActivityDescription($type);
		$this->resolveDocumentType = $resolveDocumentType ?? static fn(string $type, array $properties) =>
			Container::instance()->getComplexActivityService()->getConditionDocumentTypeForNode($type, $properties);
	}

	/** @return array{modified: DateTime, executableHash: string}|null */
	public static function describeVersion(array $template): ?array
	{
		if (!($template['MODIFIED'] ?? null) instanceof DateTime)
		{
			return null;
		}

		$fields = [];
		foreach (['TEMPLATE', 'PARAMETERS', 'VARIABLES', 'CONSTANTS'] as $field)
		{
			$fields[$field] = $template[$field] ?? [];
		}

		return ['modified' => $template['MODIFIED'], 'executableHash' => hash('sha256', serialize($fields))];
	}

	/** Reads the declared event channel; a missing TARGET never falls back to the root Workflow. */
	public function resolveAcceptedSource(array $template, string $blockId, TriggerParameters $parameters,
		?array $eventDocumentId): ?array
	{
		$tree = $template['TEMPLATE'] ?? [];
		$node = \CBPWorkflowTemplateLoader::findActivityByName($tree, $blockId);
		if (!is_array($node) || empty($node['Type'])
			|| !\CBPRuntime::getRuntime()->includeActivityFile($node['Type']))
		{
			return null;
		}
		$activity = \CBPActivity::createInstance($node['Type'], $blockId);
		if (!$activity instanceof BaseTrigger)
		{
			return null;
		}
		$activity->initializeFromArray($node['Properties'] ?? []);
		if (!ComplexActivityService::declaresConditionDocumentChannel($activity))
		{
			return \CBPHelper::normalizeComplexDocumentId($eventDocumentId);
		}
		$type = $activity->getConditionDocumentComplexType();
		$id = $activity->getConditionDocumentId($parameters);
		if (!ComplexActivityService::isComplexDocumentType($type)
			|| !ComplexActivityService::isComplexDocumentType($id)
			|| $id[0] !== $type[0] || $id[1] !== $type[1])
		{
			return null;
		}
		return array_values($id);
	}

	/** The source ID comes from the accepted event or the public trigger source API, never workflow parameters. */
	public function resolve(array $template, string $blockId, array $sourceId,
		?string $executableHash = null): ?array
	{
		$key = $executableHash === null ? null : ($template['ID'] ?? '') . '|' . $executableHash . '|' . $blockId;
		$described = $key === null ? null : self::$schemas[$key] ?? null;
		if ($described === null || $described['expires'] < time())
		{
			$described = $this->describe($template, $blockId, $sourceId);
			if ($described === null)
			{
				return null;
			}
			if ($key !== null)
			{
				if (count(self::$schemas) >= self::SCHEMA_LIMIT)
				{
					self::$schemas = [];
				}
				self::$schemas[$key] = $described;
			}
		}

		return $this->matchesSource($sourceId, $described['documentType']) ? $described['schema'] : null;
	}

	private function matchesSource(array $sourceId, array $documentType): bool
	{
		return count($sourceId) === 3 && (string)($sourceId[2] ?? '') !== ''
			&& $sourceId[0] === $documentType[0] && $sourceId[1] === $documentType[1];
	}

	/** @return array{expires: int, documentType: array, schema: array}|null */
	private function describe(array $template, string $blockId, array $sourceId): ?array
	{
		$tree = $template['TEMPLATE'] ?? [];
		$node = \CBPWorkflowTemplateLoader::findActivityByName($tree, $blockId);
		if (!is_array($node) || empty($node['Type']))
		{
			return null;
		}

		$documentType = ($this->resolveDocumentType)($node['Type'], $node['Properties'] ?? [])
			?? [$template['MODULE_ID'], $template['ENTITY'], $template['DOCUMENT_TYPE']];
		if (!$this->matchesSource($sourceId, $documentType))
		{
			return null;
		}
		$source = $this->sourceResolver->resolveForNode($node, $documentType, $this->describeNode);
		$schema = $this->fieldSchema->describe($node, $documentType, $source, $template);
		$isWorkflow = array_values($documentType) === Workflow::getComplexType();

		return [
			'expires' => time() + self::SCHEMA_TTL,
			'documentType' => $documentType,
			'schema' => $schema + ['documentType' => $documentType, 'needsDocument' => !$isWorkflow],
		];
	}
}
