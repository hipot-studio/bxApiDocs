<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\SetupTemplate;

use Bitrix\Bizproc\Internal\Service\AiAgentGrid\CopyLaunchAccessService;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateConstantsAccessPolicyInterface;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplatePersistAccessService;

final class AgentSetupTemplateConstantsAccessPolicy implements TemplateConstantsAccessPolicyInterface
{
	public function __construct(
		private readonly CopyLaunchAccessService $copyLaunchAccessService,
		private readonly TemplatePersistAccessService $templatePersistAccessService,
	) {}

	public function canWrite(int $templateId, array $documentType, int $userId): bool
	{
		if (!$this->templatePersistAccessService->isExistingTemplateOfDocumentType($templateId, $documentType))
		{
			return false;
		}

		$user = new \CBPWorkflowTemplateUser($userId);

		return $this->copyLaunchAccessService->canUseSetupWizard(
			$templateId,
			$userId,
			$user->isAdmin(),
		);
	}
}
