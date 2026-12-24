<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class ConflictNotifier
{
	public static function getNotificationTag(File $copy, int $recipientId): string
	{
		return 'DISK|VIBEOFFICE_CONFLICT|' . $copy->getId() . '|' . $recipientId;
	}

	/** @param DocumentSession[] $sessions */
	public function notify(
		?File $original,
		File $copy,
		int $ownerId,
		CopyReason $reason,
		array $sessions = [],
		?int $originalObjectId = null,
	): Result
	{
		$originalObjectId = (int)($original?->getId() ?? $originalObjectId);
		if ($ownerId <= 0 || (int)$copy->getCreatedBy() !== $ownerId)
		{
			return (new Result())->addError(new Error('The conflict copy owner is unavailable.', 'vibeoffice_notify_failed'));
		}
		$sessionIds = [];
		foreach ($sessions as $session)
		{
			if ((int)$session->getUserId() === $ownerId)
			{
				$sessionIds[] = (int)$session->getId();
			}
		}
		$publicData = [
			'object' => ['id' => $originalObjectId],
			'event' => 'conflict',
			'documentSessionIds' => $sessionIds,
		];
		$original?->makeObjectEvent('vibeoffice', $publicData)->sendToObjectChannel();
		if (!$copy->canRead($copy->getStorage()->getSecurityContext($ownerId)))
		{
			return new Result();
		}
		$driver = Driver::getInstance();
		$url = $driver->getUrlManager()->getPathFileDetail($copy);
		if ($originalObjectId > 0)
		{
			$driver->sendEvent($ownerId, 'vibeoffice', $publicData + ['url' => $url]);
		}
		$key = match ($reason)
		{
			CopyReason::ChangedOutside => 'DISK_VIBEOFFICE_CONFLICT_NOTIFICATION',
			CopyReason::StaleSession => 'DISK_VIBEOFFICE_CONFLICT_NOTIFICATION_STALE_SESSION',
			CopyReason::TooLarge => 'DISK_VIBEOFFICE_CONFLICT_NOTIFICATION_TOO_LARGE',
			CopyReason::Format => 'DISK_VIBEOFFICE_CONFLICT_NOTIFICATION_FORMAT',
			CopyReason::OriginalDeleted => 'DISK_VIBEOFFICE_CONFLICT_NOTIFICATION_ORIGINAL_DELETED',
			CopyReason::Undelivered => 'DISK_VIBEOFFICE_CONFLICT_NOTIFICATION_UNDELIVERED',
		};
		$message = static function (?string $languageId = null) use ($key, $url): string {
			return (string)Loc::getMessage($key, [
				'#LINK_START#' => '<a href="' . htmlspecialcharsbx($url) . '">',
				'#LINK_END#' => '</a>',
				'#COPY_URL#' => '',
			], $languageId);
		};
		$messageOut = static function (?string $languageId = null) use ($key, $url): string {
			return (string)Loc::getMessage($key, [
				'#LINK_START#' => '',
				'#LINK_END#' => '',
				'#COPY_URL#' => "\n" . $url,
			], $languageId);
		};
		if (!$driver->sendNotify($ownerId, [
			'NOTIFY_EVENT' => 'files',
			'NOTIFY_TYPE' => 'IM_NOTIFY_FROM',
			'FROM_USER_ID' => $ownerId,
			'NOTIFY_TAG' => self::getNotificationTag($copy, $ownerId),
			'NOTIFY_MESSAGE' => $message,
			'NOTIFY_MESSAGE_OUT' => $messageOut,
		]))
		{
			return (new Result())->addError(new Error('Could not send the conflict notification.', 'vibeoffice_notify_failed'));
		}

		return new Result();
	}
}
