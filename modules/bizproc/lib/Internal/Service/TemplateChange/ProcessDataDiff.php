<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;

final class ProcessDataDiff
{
	/**
	 * @param TemplateChangeEntry[] $entries
	 */
	public function __construct(
		public readonly array $entries,
		public readonly array $rewrittenPrevTemplate,
	) {}
}
