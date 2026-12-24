<?php

namespace Bitrix\Bizproc\Api\Request\WorkflowTemplateService;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublicationIntent;

final class SaveTemplateRequest
{
	public function __construct(
		public readonly int $templateId,
		public readonly array $parameters,
		public readonly array $fields,
		public readonly \CBPWorkflowTemplateUser $user,
		public readonly bool $checkAccess = true,
		public readonly int $draftId = 0,
		public readonly ?int $draftRevision = null,
		public readonly bool $useEditConflictGuard = false,
		public readonly ?TemplatePublicationIntent $publicationIntent = null,
		public readonly ?TemplateChangeAttribution $attribution = null,
		public readonly bool $reportAccessErrors = false,
		// Puts an existing inactive template to work in the transaction of the publication, see the response.
		public readonly bool $activate = false,
	)
	{}
}
