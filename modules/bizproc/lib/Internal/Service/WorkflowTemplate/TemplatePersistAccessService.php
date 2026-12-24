<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Api\Service\WorkflowTemplateHistoryService;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ErrorCollection;

final class TemplatePersistAccessService
{
	private array $templateAccessInfo = [];

	public function __construct(
		private readonly WorkflowAccessService $workflowAccessService = new WorkflowAccessService(),
		private readonly TemplateAccessService $templateAccessService = new TemplateAccessService(),
		private readonly WorkflowTemplateHistoryService $historyService = new WorkflowTemplateHistoryService(),
	) {}

	public function canPersist(
		int $templateId,
		array $documentType,
		int $userId,
		bool $publish,
		array $fields = [],
		?ErrorCollection $accessErrors = null,
	): bool
	{
		$template = $this->getTemplateAccessInfo($templateId);
		if ($templateId > 0 && $template === null)
		{
			return false;
		}

		$resultType = \CBPWorkflowTemplateLoader::getLoader()->getTemplateType($fields, $templateId);
		$robotTypes = [WorkflowTemplateType::Robots->value, WorkflowTemplateType::CustomRobots->value];
		if ($template === null && in_array($resultType, $robotTypes, true))
		{
			return false;
		}

		if ($template !== null)
		{
			if (!\CBPHelper::isEqualDocument($template['documentType'], $documentType))
			{
				return false;
			}

			if ($template['isNodes'])
			{
				return $publish
					? $this->templateAccessService->canPublish($templateId, $userId, $documentType)
					: $this->templateAccessService->canEdit($templateId, $userId, $documentType);
			}

			if (in_array($template['type'], $robotTypes, true) || in_array($resultType, $robotTypes, true))
			{
				return \CBPDocument::CanUserOperateDocumentType(
					\CBPCanUserOperateOperation::CreateAutomation,
					$userId,
					$documentType,
					[
						'DocumentStatus' => $template['documentStatus'],
						...($accessErrors === null ? [] : ['AccessErrors' => $accessErrors]),
					],
				);
			}
		}

		return $this->workflowAccessService->canCreateWorkflow($documentType, $userId);
	}

	public function isExistingTemplateOfDocumentType(int $templateId, array $documentType): bool
	{
		$template = $this->getTemplateAccessInfo($templateId);

		return $template !== null && \CBPHelper::isEqualDocument($template['documentType'], $documentType);
	}

	/**
	 * A catalogue template of the node editor: the stored row is a Nodes one and carries a system code.
	 * Classic rows stamped with a system code (REST applications) are not catalogue ones.
	 */
	public function isSystemNodesTemplate(int $templateId): bool
	{
		return $this->getTemplateAccessInfo($templateId)['isSystemNodes'] ?? false;
	}

	/** @return array{documentType: string[], isNodes: bool, isSystemNodes: bool, inHistory: bool}|null */
	public function getTemplateAccessInfo(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		if (array_key_exists($templateId, $this->templateAccessInfo))
		{
			return $this->templateAccessInfo[$templateId];
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(['TYPE', 'SYSTEM_CODE', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'DOCUMENT_STATUS'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		$this->templateAccessInfo[$templateId] = $row ? [
			'documentType' => [(string)$row['MODULE_ID'], (string)$row['ENTITY'], (string)$row['DOCUMENT_TYPE']],
			'documentStatus' => (string)$row['DOCUMENT_STATUS'],
			'type' => $row['TYPE'],
			'isNodes' => $row['TYPE'] === WorkflowTemplateType::Nodes->value,
			'isSystemNodes' => $row['TYPE'] === WorkflowTemplateType::Nodes->value && $row['SYSTEM_CODE'] !== null,
			'inHistory' => $this->historyService->isTemplateRowInHistory($row),
		] : null;

		return $this->templateAccessInfo[$templateId];
	}

	public function resetTemplateAccessInfo(int $templateId): void
	{
		unset($this->templateAccessInfo[$templateId]);
	}
}
