<?php
declare(strict_types=1);

namespace Bitrix\Disk\Realtime\Tags;

use Bitrix\Main\Loader;

final class FileThumbnailTag extends Tag
{
	public function __construct(
		private readonly int $objectId,
		private readonly int $contentId,
	)
	{
	}

	public function getName(): string
	{
		return "disk_thumbnail_file_{$this->objectId}_{$this->contentId}";
	}

	/** @param self[] $tags */
	public static function subscribeMulti(int $userId, array $tags): void
	{
		if ($userId > 0 && $tags !== [] && Loader::includeModule('pull'))
		{
			\CPullWatch::AddMulti($userId, array_map(static fn(self $tag): string => $tag->getName(), $tags), true);
		}
	}

	public function subscribe(int $userId): void
	{
		if ($userId > 0 && Loader::includeModule('pull'))
		{
			\CPullWatch::Add($userId, $this->getName(), true);
		}
	}
}
