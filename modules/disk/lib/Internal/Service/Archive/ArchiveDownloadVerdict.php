<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Archive;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

/**
 * What the archive gate decided: whether the archive may be built and how many files it leaves out.
 */
final class ArchiveDownloadVerdict
{
	public const ERROR_ALL_FORBIDDEN = 'ARCHIVE_ALL_FILES_FORBIDDEN';

	public function __construct(
		public readonly bool $allowed,
		public readonly int $skippedFileCount = 0,
		public readonly bool $isEverythingForbidden = false,
	)
	{
	}

	public function getError(): ?Error
	{
		if (!$this->isEverythingForbidden)
		{
			return null;
		}

		return new Error(
			(string)Loc::getMessage('DISK_ARCHIVE_DOWNLOAD_VERDICT_ERROR_ALL_FORBIDDEN'),
			self::ERROR_ALL_FORBIDDEN,
		);
	}
}
