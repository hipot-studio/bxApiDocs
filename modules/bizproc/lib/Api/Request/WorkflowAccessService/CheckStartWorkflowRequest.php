<?php

namespace Bitrix\Bizproc\Api\Request\WorkflowAccessService;

use Bitrix\Bizproc\Public\Dto\ManualStartContext;

final class CheckStartWorkflowRequest
{
	public function __construct(
		public readonly int $userId,
		public readonly array $complexDocumentId,
		public readonly array $parameters = [],
		public readonly ?array $complexDocumentType = null,
		public readonly ?ManualStartContext $manualStartContext = null,
	) {}
}
