<?php

namespace Bitrix\Sign\Result\HandOut;

use Bitrix\Sign\Result\SuccessResult;

/**
 * What the download point of a handed-out file is to serve: either one stored snapshot, or an archive
 * of a kit built for this very request. The archive is never stored - AC-039 rests on the snapshots
 * being immutable, not on the archive being kept - so it comes back as a path to a temporary file.
 */
class IssuedFileDownloadResult extends SuccessResult
{
	private function __construct(
		public readonly string $fileName,
		public readonly ?int $fileId = null,
		public readonly ?string $archivePath = null,
	)
	{
	}

	public static function createForFile(int $fileId, string $fileName): self
	{
		return new self($fileName, fileId: $fileId);
	}

	public static function createForArchive(string $archivePath, string $fileName): self
	{
		return new self($fileName, archivePath: $archivePath);
	}

	public function isArchive(): bool
	{
		return $this->archivePath !== null;
	}
}
