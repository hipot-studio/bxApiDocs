<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\Service;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\SetupTemplate\SetupTemplateService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;

/**
 * The addressable audience of a launched AI agent copy: the constants a member can be written into.
 *
 * Audience means a constant of type user that holds several values. A single user constant is none: a second
 * person cannot be written into it, and replacing the value would throw the previous recipient out. An agent
 * without such a constant takes no members at all, and the list shows no button for it.
 */
class AgentAudienceService
{
	private readonly SetupTemplateService $setupTemplateService;
	private static array $constantIdsByTemplate = [];

	public function __construct(?SetupTemplateService $setupTemplateService = null)
	{
		$this->setupTemplateService = $setupTemplateService ?? new SetupTemplateService();
	}

	/**
	 * @return list<string> ids of the constants a member is written into, in the order of the declaration
	 */
	public function getAudienceConstantIds(int $templateId): array
	{
		if ($templateId <= 0)
		{
			return [];
		}

		return $this->getAudienceConstantIdsByTemplates([$templateId])[$templateId] ?? [];
	}

	public function invalidate(int $templateId): void
	{
		unset(self::$constantIdsByTemplate[$templateId]);
	}

	public function acceptsMembers(int $templateId): bool
	{
		return $this->getAudienceConstantIds($templateId) !== [];
	}

	/**
	 * The answer for a whole page of the list in one query.
	 *
	 * @param array<int, int|string> $templateIds
	 * @return array<int, bool> templateId => whether the copy takes members
	 */
	public function acceptsMembersByTemplates(array $templateIds): array
	{
		$byTemplate = [];
		foreach ($this->getAudienceConstantIdsByTemplates($templateIds) as $templateId => $constantIds)
		{
			$byTemplate[$templateId] = $constantIds !== [];
		}

		return $byTemplate;
	}

	/**
	 * The same answer for rows the caller already holds, so the list of agents - which reads the template
	 * body and its constants anyway - pays no second query for the audience of its page.
	 *
	 * @param array<int, array{TEMPLATE?: mixed, CONSTANTS?: mixed}> $rowsByTemplateId
	 * @return array<int, bool> templateId => whether the copy takes members
	 */
	public function acceptsMembersByRows(array $rowsByTemplateId): array
	{
		$byTemplate = [];
		foreach ($rowsByTemplateId as $templateId => $row)
		{
			$templateId = (int)$templateId;
			if ($templateId <= 0)
			{
				continue;
			}

			self::$constantIdsByTemplate[$templateId] = $this->extractAudienceConstantIds($row);
			$byTemplate[$templateId] = self::$constantIdsByTemplate[$templateId] !== [];
		}

		return $byTemplate;
	}

	/**
	 * The same answer for rows whose constants the caller has already normalized by the setup of the body,
	 * so neither the body nor its parse is needed here.
	 *
	 * @param array<int, array> $normalizedById templateId => constants normalized by the setup of the body
	 * @return array<int, bool> templateId => whether the copy takes members
	 */
	public function acceptsMembersByNormalizedConstants(array $normalizedById): array
	{
		$byTemplate = [];
		foreach ($normalizedById as $templateId => $constants)
		{
			$templateId = (int)$templateId;
			if ($templateId <= 0)
			{
				continue;
			}

			self::$constantIdsByTemplate[$templateId] = $this->extractAudienceConstantIdsFromNormalized(
				is_array($constants) ? $constants : [],
			);
			$byTemplate[$templateId] = self::$constantIdsByTemplate[$templateId] !== [];
		}

		return $byTemplate;
	}

	/**
	 * @param array<int, int|string> $templateIds
	 * @return array<int, list<string>>
	 */
	private function getAudienceConstantIdsByTemplates(array $templateIds): array
	{
		$templateIds = $this->normalizeIds($templateIds);
		if ($templateIds === [])
		{
			return [];
		}

		$missingIds = array_values(array_filter(
			$templateIds,
			fn (int $id): bool => !array_key_exists($id, self::$constantIdsByTemplate),
		));
		if ($missingIds !== [])
		{
			$rows = WorkflowTemplateTable::query()
				->setSelect(['ID', 'TEMPLATE', 'CONSTANTS'])
				->whereIn('ID', $missingIds)
				->fetchAll()
			;
			foreach ($missingIds as $templateId)
			{
				self::$constantIdsByTemplate[$templateId] = [];
			}
			foreach ($rows as $row)
			{
				self::$constantIdsByTemplate[(int)$row['ID']] = $this->extractAudienceConstantIds($row);
			}
		}

		$byTemplate = array_intersect_key(self::$constantIdsByTemplate, array_flip($templateIds));
		return $byTemplate;
	}

	/**
	 * @return list<string>
	 */
	private function extractAudienceConstantIds(array $row): array
	{
		$constants = $this->setupTemplateService->normalizeConstantsByTemplate(
			is_array($row['TEMPLATE'] ?? null) ? $row['TEMPLATE'] : [],
			is_array($row['CONSTANTS'] ?? null) ? $row['CONSTANTS'] : [],
		);

		return $this->extractAudienceConstantIdsFromNormalized($constants);
	}

	/**
	 * @return list<string>
	 */
	private function extractAudienceConstantIdsFromNormalized(array $constants): array
	{
		$constantIds = [];
		foreach ($constants as $constantId => $constant)
		{
			if (!is_array($constant) || ($constant['Type'] ?? '') !== FieldType::USER)
			{
				continue;
			}

			// The flag arrives from the package of the node in every shape the wizard ever wrote it, so it
			// is read the same way the setup activity itself reads it.
			if (!\CBPHelper::getBool($constant['Multiple'] ?? false))
			{
				continue;
			}

			$constantIds[] = (string)$constantId;
		}

		return $constantIds;
	}

	/**
	 * @param array<int, int|string> $templateIds
	 * @return list<int>
	 */
	private function normalizeIds(array $templateIds): array
	{
		$ids = [];
		foreach ($templateIds as $templateId)
		{
			$templateId = (int)$templateId;
			if ($templateId > 0)
			{
				$ids[$templateId] = $templateId;
			}
		}

		return array_values($ids);
	}
}
