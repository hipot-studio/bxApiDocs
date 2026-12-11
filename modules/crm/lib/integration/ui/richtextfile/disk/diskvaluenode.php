<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

final class DiskValueNode
{
	public function __construct(
		public readonly string $fileId,
		public readonly ?int $width,
		public readonly ?int $height,
		public readonly int $offset,
		public readonly int $length,
		private readonly int $fileIdOffset,
		private readonly int $fileIdLength,
	)
	{
	}

	public function getFileIdRange(): array
	{
		return [$this->fileIdOffset, $this->fileIdLength];
	}
}
