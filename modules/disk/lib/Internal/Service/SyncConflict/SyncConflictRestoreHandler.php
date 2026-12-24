<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Version;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Handles the press of the "Restore" button of the notification to the author of a version
 * that a sync conflict overwrote.
 */
final class SyncConflictRestoreHandler
{
	private const CONTENT_CONFLICT_CODE = 'content_version_conflict';

	private readonly SyncConflictRestoreResultNotifier $resultNotifier;

	public function __construct(?SyncConflictRestoreResultNotifier $resultNotifier = null)
	{
		$this->resultNotifier = $resultNotifier ?? new SyncConflictRestoreResultNotifier();
	}

	/**
	 * @param string $tag Tag of the confirm notification.
	 * @param string $value Value of the pressed button.
	 * @param array $notify Row of the notification.
	 * @param int $userId The user who pressed the button.
	 * @return array{result: bool, text: string}|null Null when the tag is not ours.
	 */
	public function handle(string $tag, string $value, array $notify, int $userId): ?array
	{
		if (!SyncConflictNotifyTags::isOverwritten($tag))
		{
			return null;
		}

		if ($value !== 'Y')
		{
			return ['result' => true, 'text' => ''];
		}

		$answer = $this->restore($tag, $notify, $userId);
		$url = $answer['url'] ?? null;
		unset($answer['url']);
		$this->tellResult($tag, $userId, $answer['text'], $url);

		return $answer;
	}

	/**
	 * @return array{result: bool, text: string, url?: string}
	 */
	private function restore(string $tag, array $notify, int $userId): array
	{
		$target = SyncConflictNotifyTags::parseOverwritten($tag);
		$versions = SyncConflictNotifyTags::parseVersions((string)($notify['NOTIFY_SUB_TAG'] ?? ''));
		if ($target === null || $versions === null)
		{
			return $this->refuse('DISK_SYNC_CONFLICT_RESTORE_FAILED');
		}

		if ($userId <= 0 || $userId !== $target['recipientId'])
		{
			return $this->refuse('DISK_SYNC_CONFLICT_RESTORE_DENIED');
		}

		$file = File::loadById($target['fileId']);
		if (!$file)
		{
			return $this->refuse('DISK_SYNC_CONFLICT_RESTORE_FAILED');
		}

		if (!$file->canManageVersions($file->getStorage()->getSecurityContext($userId)))
		{
			return $this->refuse('DISK_SYNC_CONFLICT_RESTORE_DENIED');
		}

		// a file in the trash takes no version: it has changed since the conflict
		if ($file->isDeleted())
		{
			return $this->refuseChanged($file);
		}

		$overwritten = Version::loadById($versions['overwrittenVersionId']);
		$conflict = Version::loadById($versions['conflictVersionId']);
		if (
			!$overwritten
			|| !$conflict
			|| (int)$overwritten->getObjectId() !== $target['fileId']
			|| (int)$conflict->getObjectId() !== $target['fileId']
			|| (int)$file->getLastVersion()?->getId() !== (int)$conflict->getId()
			// a later write may have joined the conflict version: same id, other content
			|| (int)$conflict->getFileId() !== $versions['conflictFileId']
		)
		{
			return $this->refuseChanged($file);
		}

		// The write lands only while the conflict version is still the head one
		if (!$file->restoreFromVersion($overwritten, $userId, null, $versions['conflictFileId']))
		{
			foreach ($file->getErrors() as $error)
			{
				if ($error->getCode() === self::CONTENT_CONFLICT_CODE)
				{
					return $this->refuseChanged($file);
				}
			}

			return $this->refuse('DISK_SYNC_CONFLICT_RESTORE_FAILED');
		}

		return ['result' => true, 'text' => (string)Loc::getMessage('DISK_SYNC_CONFLICT_RESTORE_DONE')];
	}

	private function refuseChanged(File $file): array
	{
		$url = (string)Driver::getInstance()->getUrlManager()->getPathFileHistory($file);

		$answer = $this->refuse('DISK_SYNC_CONFLICT_RESTORE_CHANGED', ['#URL#' => htmlspecialcharsbx($url)]);

		return $answer + ['url' => $url];
	}

	/**
	 * IM drops the confirm notification on the press and shows not the answer: it is told by a notification.
	 * The answer of the press does not depend on it.
	 */
	private function tellResult(string $tag, int $userId, string $text, ?string $url): void
	{
		if ($userId <= 0 || $text === '')
		{
			return;
		}

		try
		{
			$fileId = SyncConflictNotifyTags::parseOverwritten($tag)['fileId'] ?? 0;
			$this->resultNotifier->notify($fileId, $userId, $text, $url);
		}
		catch (\Throwable $exception)
		{
			try
			{
				LoggerFactory::create('sync_conflict')->error(
					'Sync conflict restore result notification failed: {message}',
					['message' => $exception->getMessage()],
				);
			}
			catch (\Throwable)
			{
				// Logging must not change the answer of the press.
			}
		}
	}

	private function refuse(string $code, array $replace = []): array
	{
		return ['result' => false, 'text' => (string)Loc::getMessage($code, $replace)];
	}
}
