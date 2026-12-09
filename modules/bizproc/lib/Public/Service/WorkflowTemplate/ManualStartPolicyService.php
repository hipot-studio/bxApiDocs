<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartAccessService;
use Bitrix\Bizproc\Public\Dto\ManualStartContext;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Starter\Dto\ContextDto;

final class ManualStartPolicyService
{
	public function __construct(
		private readonly ManualStartAccessService $access = new ManualStartAccessService(),
		private readonly TemplateAccessService $templateAccess = new TemplateAccessService(),
	)
	{}

	public function isModelActiveOn(array $documentType, ?ManualStartContext $context): bool
	{
		return $this->access->isModelActiveOn($documentType, $this->runtimeContextOf($context));
	}

	public function isPolicyApplied(
		int $templateId,
		array $documentType,
		?ManualStartContext $context,
		?string $templateType = null,
	): bool
	{
		return $this->access->isPolicyApplied(
			$templateId,
			$documentType,
			$this->runtimeContextOf($context),
			$templateType,
		);
	}

	/**
	 * Call it with the user whose canStart() follows over the same list.
	 */
	public function prewarm(
		int $userId,
		array $templateTypes,
		array $documentType,
		?ManualStartContext $context,
	): void
	{
		$this->access->prewarm($userId, $templateTypes, $documentType, $this->runtimeContextOf($context));
	}

	public function canReachManualStarts(
		int $userId,
		array $documentType,
		?array $documentId,
		?ManualStartContext $context,
		array $parameters = [],
	): bool
	{
		return $this->access->canReachManualStarts(
			$userId,
			$documentType,
			$documentId,
			$this->runtimeContextOf($context),
			$parameters,
		);
	}

	/**
	 * Visibility of a start entry that lists no templates yet: the model is active on the document type and
	 * the user holds the manual start right on at least one template. One read of the roles, no template read.
	 */
	public function hasAnyManualStartRight(int $userId, array $documentType, ?ManualStartContext $context): bool
	{
		return $this->isModelActiveOn($documentType, $context)
			&& $this->templateAccess->canManualStartAny($userId)
		;
	}

	/**
	 * Whether the start list of the document offers the user a template to start by the manual start right:
	 * one query, whatever the number of templates.
	 */
	public function hasStartableManualTemplate(
		int $userId,
		array $documentType,
		?array $documentId,
		?ManualStartContext $context,
		array $parameters = [],
	): bool
	{
		return $this->access->hasStartableTemplate(
			$userId,
			$documentType,
			$documentId,
			$this->runtimeContextOf($context),
			$parameters,
		);
	}

	public function canStart(
		int $userId,
		int $templateId,
		array $documentType,
		?array $documentId = null,
		array $parameters = [],
	): bool
	{
		return $this->access->canStart($userId, $templateId, $documentType, $documentId, $parameters);
	}

	private function runtimeContextOf(?ManualStartContext $context): ?ContextDto
	{
		return $context === null
			? null
			: ContextDto::manualWebEntry($context->moduleId, $context->surface)
		;
	}
}
