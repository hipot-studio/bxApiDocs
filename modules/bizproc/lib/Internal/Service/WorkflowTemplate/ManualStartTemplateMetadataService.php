<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotAudienceService;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotTemplateSettings;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\PilotVersionResolver;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;

/**
 * Read-only metadata of the version selected for a manual start. A form, confirmation and the next
 * list operation each select afresh; only an explicitly owned list projection reuses its choices.
 */
final class ManualStartTemplateMetadataService
{
	private const BATCH_SIZE = 300;

	/** Explicitly owned by one list operation; null records a checked common/absent choice. */
	private array $operationOverrides = [];
	private bool $operationScoped = false;

	public function forListOperation(): self
	{
		$operation = clone $this;
		$operation->operationScoped = true;
		$operation->operationOverrides = [];

		return $operation;
	}

	private readonly PilotVersionResolver $resolver;

	public function __construct(
		private readonly PilotVersionRepository $repository = new PilotVersionRepository(),
		PilotAudienceService $audience = new PilotAudienceService(),
		?PilotVersionResolver $resolver = null,
		private readonly PilotTemplateSettings $settings = new PilotTemplateSettings(),
	)
	{
		$this->resolver = $resolver ?? new PilotVersionResolver($repository, $audience);
	}

	/**
	 * Absence means common metadata. An override with no triggers explicitly suppresses common fallback.
	 * Only persisted activity types reach the activity loader; request trigger codes are never parsed.
	 *
	 * @return array<int, array{revision:string, documentType:array, triggers:array, sections:array}>
	 */
	public function getOverrides(array $templateIds, int $actorId, string $surface): array
	{
		if (!$this->operationScoped)
		{
			return $this->projectOverrides($templateIds, $actorId, $surface, false);
		}

		$key = serialize([$actorId, $surface]);
		$this->operationOverrides[$key] ??= [];
		$known = &$this->operationOverrides[$key];
		$ids = array_values(array_filter(array_unique(array_map('intval', $templateIds)),
			static fn(int $id): bool => $id > 0));
		$missing = array_values(array_filter($ids, static fn(int $id): bool => !array_key_exists($id, $known)));
		if ($missing)
		{
			$overrides = $this->projectOverrides($missing, $actorId, $surface, false);
			foreach ($missing as $id)
			{
				$known[$id] = $overrides[$id] ?? null;
			}
		}

		$result = [];
		foreach ($ids as $id)
		{
			if ($known[$id] !== null)
			{
				$result[$id] = $known[$id];
			}
		}

		return $result;
	}

	/**
	 * Executable event rows from the same fresh choice as the manual metadata. An empty row list is
	 * authoritative: a common trigger must not leak into a selected scheme that has no such trigger.
	 *
	 * @return array<int, array{revision:string, rows:array}>
	 */
	public function getEventOverrides(array $templateIds, int $actorId, string $surface): array
	{
		return $this->projectOverrides($templateIds, $actorId, $surface, true);
	}

	private function projectOverrides(array $templateIds, int $actorId, string $surface, bool $eventRows): array
	{
		if ($actorId <= 0 || $surface === '')
		{
			return [];
		}

		$templateIds = array_values(array_filter(array_unique(array_map('intval', $templateIds)),
			static fn(int $id): bool => $id > 0));
		$result = [];
		foreach (array_chunk($templateIds, self::BATCH_SIZE) as $batch)
		{
			// A converter stub is not a common publication. Keep its explicit absence even after
			// the pilot stops; only a selected executable snapshot may replace this empty override.
			foreach ($this->settings->getByTemplateIds($batch) as $templateId => $settings)
			{
				if (($settings[PilotTemplateSettings::PILOT_PUBLISHED] ?? null) === PilotTemplateSettings::PILOT_PUBLISHED_VALUE
					&& ($settings[PilotTemplateSettings::COMMON_SCHEME_REVISION] ?? null) === '')
				{
					$result[$templateId] = $eventRows
						? ['revision' => '', 'rows' => []]
						: ['revision' => '', 'documentType' => [], 'triggers' => [], 'sections' => []];
				}
			}
			foreach ($this->resolver->resolveBatch($batch, $actorId, $surface) as $templateId => $choice)
			{
				$rows = [];
				$triggers = [];
				$sections = [];
				$children = $choice->executableFields['TEMPLATE'][0]['Children'] ?? [];
				foreach (WorkflowTemplateTriggerTable::filterTriggersByActivities($children) as $trigger)
				{
					$type = (string)$trigger['TRIGGER_TYPE'];
					\CBPRuntime::getRuntime()->includeActivityFile('ManualStartTrigger');
					if (!is_a('CBP' . $type, \CBPManualStartTrigger::class, true))
					{
						continue;
					}

					$configuration = $trigger['CONFIGURATION'];
					$documentType = $configuration->getDocumentComplexType()?->toArray();
					if ($documentType === null || count($documentType) !== 3)
					{
						continue;
					}

					$rows[] = [
						'TEMPLATE_ID' => $templateId,
						'TRIGGER_TYPE' => $type,
						'TRIGGER_NAME' => $trigger['TRIGGER_NAME'],
						'APPLY_RULES' => $trigger['APPLY_RULES'],
						'PARAMETERS' => $choice->executableFields['PARAMETERS'] ?? [],
						'MODULE_ID' => $documentType[0],
						'ENTITY' => $documentType[1],
						'DOCUMENT_TYPE' => $documentType[2],
						'SELECTION_KEY' => $trigger['SELECTION_KEY'] ?? null,
					];

					$triggerSections = [];
					foreach ($configuration->getSections() as $section)
					{
						$row = [
							'TRIGGER_TYPE' => $type,
							'SECTION_ID' => $section->id,
							'SECTION_PATH' => $section->path,
						];
						$triggerSections[] = $row;
						$sections[serialize($row)] = $row;
					}
					$triggers[] = ['type' => $type, 'documentType' => $documentType, 'sections' => $triggerSections];
				}

				if ($eventRows)
				{
					$result[$templateId] = ['revision' => $choice->revision, 'rows' => $rows];

					continue;
				}

				$result[$templateId] = [
					'revision' => $choice->revision,
					'documentType' => $triggers[0]['documentType'] ?? [],
					'triggers' => $triggers,
					'sections' => array_values($sections),
				];
			}
		}

		return $result;
	}

	public function findMatchingTemplateIds(
		array $documentType,
		int $actorId,
		string $surface,
		?string $sectionId = null,
		?string $sectionPath = null,
	): array
	{
		$overrides = $this->getOverrides($this->repository->findCandidateTemplateIds($documentType), $actorId, $surface);
		$result = [];
		foreach ($overrides as $templateId => $metadata)
		{
			if ($this->matches($metadata, $documentType, null, $sectionId, $sectionPath))
			{
				$result[] = $templateId;
			}
		}

		return $result;
	}

	public function matches(
		array $metadata,
		array $documentType,
		?string $triggerType = null,
		?string $sectionId = null,
		?string $sectionPath = null,
	): bool
	{
		foreach ($metadata['triggers'] as $trigger)
		{
			if ($trigger['documentType'] !== array_values($documentType)
				|| ($triggerType !== null && $trigger['type'] !== $triggerType))
			{
				continue;
			}
			if ($sectionId === null && $sectionPath === null)
			{
				return true;
			}
			foreach ($trigger['sections'] as $section)
			{
				if ($this->matchesSection($section, $sectionId, $sectionPath))
				{
					return true;
				}
			}
		}

		return false;
	}

	public function matchesSection(array $section, ?string $sectionId, ?string $sectionPath): bool
	{
		$path = $section['SECTION_PATH'] ?? null;

		return ($sectionId === null || ($section['SECTION_ID'] ?? null) === $sectionId)
			&& ($sectionPath === null || $path === null || $path === '' || (string)$path === $sectionPath);
	}
}
