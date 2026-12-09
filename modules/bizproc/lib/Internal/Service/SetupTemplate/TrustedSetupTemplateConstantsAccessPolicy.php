<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\SetupTemplate;

use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateConstantsAccessPolicyInterface;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplatePersistAccessService;

final class TrustedSetupTemplateConstantsAccessPolicy implements TemplateConstantsAccessPolicyInterface
{
	public function __construct(
		private readonly TemplatePersistAccessService $templatePersistAccessService,
	) {}

	public function canWrite(int $templateId, array $documentType, int $userId): bool
	{
		return $this->templatePersistAccessService->isExistingTemplateOfDocumentType($templateId, $documentType);
	}
}
