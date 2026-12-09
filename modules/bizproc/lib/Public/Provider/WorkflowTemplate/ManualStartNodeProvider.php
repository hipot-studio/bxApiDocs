<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartNodeService;
use Bitrix\Bizproc\Public\Dto\ManualStartNodeTemplate;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;

/**
 * The single answer to "may the employee start the template by the node of the manual start from the Automation
 * section": the catalog of such templates and the check of a start without a document.
 */
final class ManualStartNodeProvider
{
	public function __construct(
		private readonly ManualStartNodeService $service = new ManualStartNodeService(),
	)
	{}

	/**
	 * @return list<ManualStartNodeTemplate> ordered by the name of the template
	 */
	public function getStartableTemplates(int $userId, string $nameQuery = ''): array
	{
		$templates = [];
		foreach ($this->service->findStartableTemplateRows($userId, $nameQuery) as $row)
		{
			$templateId = (int)$row['ID'];
			$templates[] = new ManualStartNodeTemplate(
				id: $templateId,
				name: (string)$row['NAME'],
				description: (string)$row['DESCRIPTION'],
				modifiedBy: (int)$row['USER_ID'],
				isPinned: $row['PINNED_ID'] !== null,
			);
		}

		return $templates;
	}

	public function canStart(int $userId, int $templateId): bool
	{
		return $this->service->canStart($userId, $templateId);
	}

	public function resolveTriggerName(int $userId, int $templateId): ?string
	{
		return $this->service->resolveTriggerName($userId, $templateId);
	}

	public function isDocumentlessStartAllowed(
		int $userId,
		int $templateId,
		array $documentType,
		?string $triggerType,
	): bool
	{
		return $this->service->isDocumentlessStartAllowed($userId, $templateId, $documentType, $triggerType);
	}

	public function getTriggerType(): string
	{
		return ManualStartNodeService::TRIGGER_TYPE;
	}

	public function getDocumentType(): array
	{
		return Workflow::getComplexType();
	}
}
