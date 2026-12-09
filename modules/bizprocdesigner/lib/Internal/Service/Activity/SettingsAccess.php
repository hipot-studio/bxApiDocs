<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;
use Bitrix\Main\Result;

class SettingsAccess
{
	private readonly TemplateEditAccess $templateAccess;

	public function __construct(?TemplateEditAccess $templateAccess = null)
	{
		$this->templateAccess = $templateAccess ?? new TemplateEditAccess();
	}

	public function authorize(
		int $templateId,
		int $userId,
		array $authoringDocumentType,
		int $draftId = 0,
	): Result
	{
		$result = new Result();
		if (
			$templateId < 0
			|| $draftId < 0
			|| array_keys($authoringDocumentType) !== [0, 1, 2]
			|| array_filter($authoringDocumentType, static fn(mixed $part): bool => !is_string($part) || $part === '') !== []
		)
		{
			return $this->deny($result);
		}

		if ($templateId === 0)
		{
			if (
				$draftId > 0
				|| !\CBPDocument::CanUserOperateDocumentType(
					\CBPCanUserOperateOperation::CreateWorkflow,
					$userId,
					$authoringDocumentType,
				)
			)
			{
				return $this->deny($result);
			}

			return $result->setData([
				'documentType' => $authoringDocumentType,
				'templateType' => null,
				'templateId' => 0,
				'draftId' => 0,
			]);
		}

		$template = $this->templateAccess->resolve($templateId)
			?? WorkflowTemplateTable::query()
				->where('ID', $templateId)
				->where('SYSTEM_CODE', '')
				->setSelect(['ID', 'TYPE', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
				->setLimit(1)
				->exec()
				->fetchObject()
		;
		if (
			$template === null
			|| $authoringDocumentType !== $template->getDocumentComplexType()
			|| !$this->templateAccess->canEdit($template, $userId)
		)
		{
			return $this->deny($result);
		}

		if ($draftId > 0)
		{
			$draft = WorkflowTemplateDraftTable::query()
				->where('ID', $draftId)
				->setSelect(['ID', 'TEMPLATE_ID'])
				->setLimit(1)
				->fetch()
			;
			if (is_array($draft) && (int)$draft['TEMPLATE_ID'] !== $templateId)
			{
				return $this->deny($result);
			}
			if (!$draft)
			{
				$draftId = 0;
			}
		}

		return $result->setData([
			'documentType' => $template->getDocumentComplexType(),
			'templateType' => $template->getType(),
			'templateId' => (int)$template->getId(),
			'draftId' => $draftId,
		]);
	}

	private function deny(Result $result): Result
	{
		return $result->addError(ErrorMessage::ACCESS_DENIED->getCodedError());
	}
}
