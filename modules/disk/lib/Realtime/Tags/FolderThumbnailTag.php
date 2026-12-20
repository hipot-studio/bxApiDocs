<?php
declare(strict_types=1);

namespace Bitrix\Disk\Realtime\Tags;

use Bitrix\Main\Loader;
use CPullWatch;

/**
 * Watch tag of a folder whose items wait for their thumbnails: the event `thumbnailReady` comes to it.
 */
final class FolderThumbnailTag extends Tag
{
	public function __construct(private readonly int $folderId)
	{
	}

	public function getFolderId(): int
	{
		return $this->folderId;
	}

	public function getName(): string
	{
		return "disk_thumbnail_folder_{$this->getFolderId()}";
	}

	public function subscribe(int $userId): void
	{
		if ($userId > 0 && Loader::includeModule('pull'))
		{
			CPullWatch::Add($userId, $this->getName(), true);
		}
	}
}
