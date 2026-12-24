<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

use Bitrix\Disk\Driver;

/**
 * Tags of the notifications about a sync conflict. The tag of a confirm notification routes the press
 * of its button, the sub tag carries the versions the press acts on.
 */
final class SyncConflictNotifyTags
{
	private const OVERWRITTEN = 'SYNC_CONFLICT';
	private const VERSIONS = 'SYNC_CONFLICT_VERSION';
	private const COPY = 'SYNC_CONFLICT_COPY';
	private const RESTORE_RESULT = 'SYNC_CONFLICT_RESTORE';

	public static function overwritten(int $fileId, int $recipientId): string
	{
		return self::build(self::OVERWRITTEN, $fileId, $recipientId);
	}

	/**
	 * The stored content of the conflict write is pinned: a later write may join the conflict version,
	 * and then only the content, not the id of the version, tells that the head has moved.
	 */
	public static function versions(int $overwrittenVersionId, int $conflictVersionId, int $conflictFileId): string
	{
		return self::build(self::VERSIONS, $overwrittenVersionId, $conflictVersionId, $conflictFileId);
	}

	public static function copy(int $originalId, int $recipientId): string
	{
		return self::build(self::COPY, $originalId, $recipientId);
	}

	/**
	 * The notification of how a press of "Restore" ended, one per file and user who pressed.
	 */
	public static function restoreResult(int $fileId, int $userId): string
	{
		return self::build(self::RESTORE_RESULT, $fileId, $userId);
	}

	public static function isOverwritten(string $tag): bool
	{
		return str_starts_with($tag, Driver::INTERNAL_MODULE_ID . '|' . self::OVERWRITTEN . '|');
	}

	/**
	 * @return array{fileId: int, recipientId: int}|null
	 */
	public static function parseOverwritten(string $tag): ?array
	{
		$ids = self::parse(self::OVERWRITTEN, $tag, 2);

		return $ids === null ? null : ['fileId' => $ids[0], 'recipientId' => $ids[1]];
	}

	/**
	 * @return array{overwrittenVersionId: int, conflictVersionId: int, conflictFileId: int}|null
	 */
	public static function parseVersions(string $subTag): ?array
	{
		$ids = self::parse(self::VERSIONS, $subTag, 3);

		if ($ids === null)
		{
			return null;
		}

		return ['overwrittenVersionId' => $ids[0], 'conflictVersionId' => $ids[1], 'conflictFileId' => $ids[2]];
	}

	private static function build(string $kind, int ...$ids): string
	{
		return Driver::INTERNAL_MODULE_ID . '|' . $kind . '|' . implode('|', $ids);
	}

	/**
	 * @return int[]|null
	 */
	private static function parse(string $kind, string $tag, int $count): ?array
	{
		$pattern = '/^' . Driver::INTERNAL_MODULE_ID . '\|' . $kind . str_repeat('\|(\d+)', $count) . '$/D';
		if (preg_match($pattern, $tag, $matches) !== 1)
		{
			return null;
		}

		return array_map('intval', array_slice($matches, 1));
	}
}
