<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

final class ManualStartTemplateAvailabilityService
{
	private const TEMPLATE_IDS_BATCH_SIZE = 300;

	private const NO_TEMPLATE_ID = 0;

	/**
	 * Common registry metadata reused within this service's list/form operation. Actor-dependent pilot
	 * choices never enter this cache. An optional list projection owns their reuse for that operation;
	 * the default form/start service resolves them anew before every membership decision.
	 * @var array<string, array<string, true>>
	 */
	private array $availabilityCache = [];

	private ?array $manualStartTriggerTypes = null;

	public function __construct(
		private readonly ?int $actorId = null,
		private readonly ?string $surface = null,
		private readonly ?ManualStartTemplateMetadataService $metadata = null,
	)
	{
	}

	public function restrictToManualStart(Query $query): Query
	{
		$triggerTypes = $this->getManualStartTriggerTypes();
		if (!$triggerTypes)
		{
			return $query->where('ID', self::NO_TEMPLATE_ID);
		}

		$manualStartTemplateIds = WorkflowTemplateTriggerTable::query()
			->setSelect(['TEMPLATE_ID'])
			->whereIn('TRIGGER_TYPE', $triggerTypes)
		;

		return $query->whereIn('ID', $manualStartTemplateIds);
	}

	/**
	 * Narrows $query to the templates that carry a manual start trigger on $documentType itself.
	 */
	public function restrictToManualStartOn(
		Query $query, array $documentType, ?int $actorId = null, ?string $surface = null,
	): Query
	{
		$actorId ??= $this->actorId;
		$surface ??= $this->surface;
		$triggerTypes = $this->getManualStartTriggerTypes();
		if (count($documentType) !== 3 || (!$triggerTypes && ($actorId === null || $surface === null)))
		{
			return $query->where('ID', self::NO_TEMPLATE_ID);
		}

		[$moduleId, $entity, $type] = array_values($documentType);
		$manualStartTemplateIds = WorkflowTemplateTriggerTable::query()
			->setSelect(['TEMPLATE_ID'])
			->whereIn('TRIGGER_TYPE', $triggerTypes ?: [''])
			->where('MODULE_ID', $moduleId)
			->where('ENTITY', $entity)
			->where('DOCUMENT_TYPE', $type)
		;

		if ($actorId !== null && $surface !== null)
		{
			$metadata = $this->metadata ?? new ManualStartTemplateMetadataService();
			$commonIds = array_map('intval', array_column((clone $manualStartTemplateIds)->fetchAll(), 'TEMPLATE_ID'));
			$overrides = $metadata->getOverrides($commonIds, $actorId, $surface);
			$matching = $metadata->findMatchingTemplateIds($documentType, $actorId, $surface);
			$common = Query::filter()->whereIn('ID', $manualStartTemplateIds);
			if ($overrides)
			{
				$common->whereNotIn('ID', array_keys($overrides));
			}

			return $query->where(Query::filter()->logic('or')
				->where($common)->whereIn('ID', $matching ?: [self::NO_TEMPLATE_ID]));
		}

		return $query->whereIn('ID', $manualStartTemplateIds);
	}

	public function prepareDocumentTypeDiscoveryQuery(Query $query): Query
	{
		$triggerTypes = $this->getManualStartTriggerTypes();
		if (!$triggerTypes)
		{
			return $query->where('ID', self::NO_TEMPLATE_ID);
		}

		$query
			->registerRuntimeField(
				(new Reference(
					'MANUAL_START_TRIGGER',
					WorkflowTemplateTriggerTable::class,
					Join::on('this.ID', 'ref.TEMPLATE_ID')
						->whereColumn('this.MODULE_ID', 'ref.MODULE_ID')
						->whereColumn('this.ENTITY', 'ref.ENTITY')
						->whereColumn('this.DOCUMENT_TYPE', 'ref.DOCUMENT_TYPE'),
				))->configureJoinType('inner'),
			)
			->whereIn('MANUAL_START_TRIGGER.TRIGGER_TYPE', $triggerTypes)
		;

		$byteKeyExpression = $query->getEntity()->getConnection()->getType() === 'pgsql'
			? "encode(convert_to(%s, 'UTF8'), 'hex')"
			: 'HEX(%s)';
		foreach (['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'] as $field)
		{
			$templateKey = 'MANUAL_START_' . $field . '_KEY';
			$triggerKey = 'MANUAL_START_TRIGGER_' . $field . '_KEY';
			$query
				->registerRuntimeField(new ExpressionField($templateKey, $byteKeyExpression, $field))
				->registerRuntimeField(new ExpressionField(
					$triggerKey,
					$byteKeyExpression,
					'MANUAL_START_TRIGGER.' . $field,
				))
				->whereColumn($templateKey, $triggerKey)
				// Byte keys also prevent DISTINCT from merging different case or trailing spaces.
				->addSelect($templateKey)
			;
		}

		return $query;
	}

	/**
	 * @param array<int, array{0: string, 1: string, 2: string}> $templateDocumentTypes
	 *
	 * @return int[]
	 */
	public function getAvailableTemplateIds(
		array $templateDocumentTypes, ?int $actorId = null, ?string $surface = null,
	): array
	{
		$actorId ??= $this->actorId;
		$surface ??= $this->surface;
		$templateDocumentTypes = $this->normalizeTemplateDocumentTypes($templateDocumentTypes);
		if (!$templateDocumentTypes)
		{
			return [];
		}

		$metadata = $this->metadata ?? new ManualStartTemplateMetadataService();
		$overrides = $actorId !== null && $surface !== null
			? $metadata->getOverrides(array_keys($templateDocumentTypes), $actorId, $surface)
			: [];
		$this->ensureAvailabilityLoaded(array_diff_key($templateDocumentTypes, $overrides));

		$result = [];
		foreach ($templateDocumentTypes as $templateId => $documentType)
		{
			if (isset($overrides[$templateId])
				? $metadata->matches($overrides[$templateId], $documentType)
				: ($this->availabilityCache[$this->makeCacheKey($templateId, $documentType)] ?? []))
			{
				$result[] = $templateId;
			}
		}

		return $result;
	}

	/**
	 * Whether $triggerType names a manual start trigger this very template carries on $documentType. The
	 * code is compared with the stored triggers of the template only, so a code that comes from a request
	 * never reaches the loading of an activity file.
	 */
	public function isManualStartTriggerOf(
		int $templateId, array $documentType, string $triggerType, ?int $actorId = null, ?string $surface = null,
		?string $sectionPath = null,
	): bool
	{
		$actorId ??= $this->actorId;
		$surface ??= $this->surface;
		$templateDocumentTypes = $this->normalizeTemplateDocumentTypes([$templateId => $documentType]);
		if (!$templateDocumentTypes || $triggerType === '')
		{
			return false;
		}

		if ($actorId !== null && $surface !== null)
		{
			$metadata = $this->metadata ?? new ManualStartTemplateMetadataService();
			$overrides = $metadata->getOverrides([$templateId], $actorId, $surface);
			if (isset($overrides[$templateId]))
			{
				return $metadata->matches($overrides[$templateId], $documentType, $triggerType, null, $sectionPath);
			}
		}

		$this->ensureAvailabilityLoaded($templateDocumentTypes);

		$key = $this->makeCacheKey($templateId, $templateDocumentTypes[$templateId]);

		return isset($this->availabilityCache[$key][$triggerType]);
	}

	/**
	 * The templates of $templateIds that carry a manual start trigger on any document type.
	 *
	 * @return list<int>
	 */
	public function getTemplateIdsWithManualTrigger(array $templateIds): array
	{
		$templateIds = array_values(array_unique(array_map('intval', $templateIds)));
		if (!$templateIds)
		{
			return [];
		}

		$triggerTypes = $this->getManualStartTriggerTypes();
		if (!$triggerTypes)
		{
			return [];
		}

		$foundIds = [];
		foreach (array_chunk($templateIds, self::TEMPLATE_IDS_BATCH_SIZE) as $templateIdsChunk)
		{
			$rows = WorkflowTemplateTriggerTable::query()
				->setSelect(['TEMPLATE_ID'])
				->setDistinct()
				->whereIn('TEMPLATE_ID', $templateIdsChunk)
				->whereIn('TRIGGER_TYPE', $triggerTypes)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$foundIds[(int)$row['TEMPLATE_ID']] = true;
			}
		}

		return array_values(array_filter($templateIds, static fn (int $id): bool => isset($foundIds[$id])));
	}

	/**
	 * @return list<array{name: string, type: string, documentType: array{0: string, 1: string, 2: string}}>
	 *     ordered by the trigger name
	 */
	public function getManualStartTriggers(int $templateId): array
	{
		if ($templateId <= 0)
		{
			return [];
		}

		$rows = WorkflowTemplateTriggerTable::query()
			->setSelect(['TRIGGER_NAME', 'TRIGGER_TYPE', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
			->where('TEMPLATE_ID', $templateId)
			->setOrder(['TRIGGER_NAME' => 'ASC'])
			->fetchAll()
		;

		$triggers = [];
		foreach ($rows as $row)
		{
			$triggerType = (string)$row['TRIGGER_TYPE'];
			if ($this->isManualStartTrigger($triggerType))
			{
				$triggers[] = [
					'name' => (string)$row['TRIGGER_NAME'],
					'type' => $triggerType,
					'documentType' => [
						(string)$row['MODULE_ID'],
						(string)$row['ENTITY'],
						(string)$row['DOCUMENT_TYPE'],
					],
				];
			}
		}

		return $triggers;
	}

	private function ensureAvailabilityLoaded(array $templateDocumentTypes): void
	{
		$unknownTemplateIds = [];
		foreach ($templateDocumentTypes as $templateId => $documentType)
		{
			if (!array_key_exists($this->makeCacheKey($templateId, $documentType), $this->availabilityCache))
			{
				$unknownTemplateIds[] = $templateId;
			}
		}

		if ($unknownTemplateIds)
		{
			$this->loadAvailability($unknownTemplateIds, $templateDocumentTypes);
		}
	}

	private function normalizeTemplateDocumentTypes(array $templateDocumentTypes): array
	{
		$result = [];
		foreach ($templateDocumentTypes as $templateId => $documentType)
		{
			$templateId = (int)$templateId;
			if ($templateId > 0 && count($documentType) === 3)
			{
				$result[$templateId] = array_values($documentType);
			}
		}

		return $result;
	}

	private function loadAvailability(array $templateIds, array $templateDocumentTypes): void
	{
		foreach ($templateIds as $templateId)
		{
			$documentType = $templateDocumentTypes[$templateId];
			$this->availabilityCache[$this->makeCacheKey($templateId, $documentType)] = [];
		}

		foreach (array_chunk($templateIds, self::TEMPLATE_IDS_BATCH_SIZE) as $templateIdsChunk)
		{
			$iterator = WorkflowTemplateTriggerTable::query()
				->setSelect(['TEMPLATE_ID', 'TRIGGER_TYPE', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
				->whereIn('TEMPLATE_ID', $templateIdsChunk)
				->exec()
			;

			while ($row = $iterator->fetch())
			{
				$templateId = (int)$row['TEMPLATE_ID'];
				$documentType = [$row['MODULE_ID'], $row['ENTITY'], $row['DOCUMENT_TYPE']];
				$triggerType = (string)$row['TRIGGER_TYPE'];
				if (
					($templateDocumentTypes[$templateId] ?? null) === $documentType
					&& $this->isManualStartTrigger($triggerType)
				)
				{
					$this->availabilityCache[$this->makeCacheKey($templateId, $documentType)][$triggerType] = true;
				}
			}
		}
	}

	private function getManualStartTriggerTypes(): array
	{
		if ($this->manualStartTriggerTypes !== null)
		{
			return $this->manualStartTriggerTypes;
		}

		$storedTypes = WorkflowTemplateTriggerTable::query()
			->setSelect(['TRIGGER_TYPE'])
			->setDistinct()
			->exec()
			->fetchAll()
		;

		$this->manualStartTriggerTypes = [];
		foreach ($storedTypes as $row)
		{
			$triggerType = (string)$row['TRIGGER_TYPE'];
			if ($this->isManualStartTrigger($triggerType))
			{
				$this->manualStartTriggerTypes[] = $triggerType;
			}
		}

		return $this->manualStartTriggerTypes;
	}

	private function isManualStartTrigger(string $triggerType): bool
	{
		\CBPRuntime::getRuntime()->includeActivityFile('ManualStartTrigger');
		\CBPRuntime::getRuntime()->includeActivityFile($triggerType);

		$className = 'CBP' . $triggerType;

		return class_exists($className) && is_a($className, \CBPManualStartTrigger::class, true);
	}

	private function makeCacheKey(int $templateId, array $documentType): string
	{
		return $templateId . ':' . implode('|', $documentType);
	}
}
