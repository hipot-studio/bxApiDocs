<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\File;
use RuntimeException;

final class DiskCopyPlan
{
	/** @param array<int, array{values: list<string>, objectIds: list<string>}> $fields */
	public function __construct(
		public readonly int $userId,
		public readonly int $entityTypeId,
		public readonly array $fields,
		private readonly array $createdObjectIds,
	)
	{
	}

	public function cleanup(): void
	{
		foreach (array_reverse($this->createdObjectIds) as $objectId)
		{
			$file = File::loadById($objectId);
			if ($file instanceof File && !$file->delete($this->userId))
			{
				throw new RuntimeException('Could not remove a failed CRM Disk copy.');
			}
		}
	}
}
