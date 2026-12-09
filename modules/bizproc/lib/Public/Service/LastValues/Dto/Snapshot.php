<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\LastValues\Dto;

final class Snapshot
{
	public function __construct(
		public readonly string $state,
		public readonly ?string $reason = null,
		public readonly int $id = 0,
		public readonly int $templateId = 0,
		public readonly string $blockId = '',
		public readonly string $workflowId = '',
		public readonly int $versionKey = 0,
		public readonly ?string $versionHash = null,
		public readonly string $captureKind = '',
		public readonly array $values = [],
		public readonly array $documentValues = [],
		public readonly array $triggerValues = [],
		public readonly array $schema = [],
		public readonly array $omitted = [],
		public readonly ?int $triggeredAt = null,
		public readonly ?int $completedAt = null,
		public readonly array $sourceDocumentId = [],
	)
	{
	}
}
