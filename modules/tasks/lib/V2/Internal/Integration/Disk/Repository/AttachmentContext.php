<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Disk\Repository;

final class AttachmentContext
{
	/** @var array<int, int> attachmentId => entityId */
	public readonly array $entityIdsByAttachmentId;

	public function __construct(
		public readonly string $userFieldEntityType,
		array $entityIdsByAttachmentId,
	)
	{
		$normalizedEntityIdsByAttachmentId = [];
		foreach ($entityIdsByAttachmentId as $attachmentId => $entityId)
		{
			$attachmentId = (int)$attachmentId;
			$entityId = (int)$entityId;
			if ($attachmentId > 0 && $entityId > 0)
			{
				$normalizedEntityIdsByAttachmentId[$attachmentId] = $entityId;
			}
		}

		$this->entityIdsByAttachmentId = $normalizedEntityIdsByAttachmentId;
	}

	public function getAttachmentIds(): array
	{
		return array_keys($this->entityIdsByAttachmentId);
	}

	public function getEntityId(int $attachmentId): ?int
	{
		return $this->entityIdsByAttachmentId[$attachmentId] ?? null;
	}
}
