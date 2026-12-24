<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Request\WorkflowTemplateHistoryService;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeEventType;

final class RecordEventRequest
{
	/**
	 * @param TemplateChangeEntry[] $entries
	 * @param int|null $versionNumber the version the event is about, such as the restored one
	 * @param bool $isTemplateJournaled true when the caller has already made sure the template belongs to
	 * the history; the journal then spares itself a second read of the same template row
	 */
	public function __construct(
		public readonly int $templateId,
		public readonly TemplateChangeEventType $eventType,
		public readonly TemplateChangeAttribution $attribution,
		public readonly array $entries = [],
		public readonly ?int $versionNumber = null,
		public readonly bool $isTemplateJournaled = false,
	)
	{}
}
