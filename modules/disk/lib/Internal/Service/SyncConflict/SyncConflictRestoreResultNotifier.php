<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\CreatorNotify\CreatorNotifyPolicy;
use Bitrix\Main\Loader;

/**
 * Tells the user who pressed "Restore" in a sync conflict notification how the press ended:
 * IM drops the confirm notification on the press and does not show the answer of the handler.
 */
class SyncConflictRestoreResultNotifier
{
	/**
	 * @param string $text The answer of the press, HTML as IM shows it in a notification.
	 * @param string|null $url The address the answer links to, told in plain text outside the portal.
	 */
	public function notify(int $fileId, int $userId, string $text, ?string $url = null): void
	{
		if ($userId <= 0 || $text === '' || !Loader::includeModule('im'))
		{
			return;
		}

		$messageOut = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
		if ($url !== null && $url !== '')
		{
			$messageOut .= "\n" . $url;
		}

		// CIMNotify::add replaces the earlier notification with the same tag, so a repeated press leaves one
		\CIMNotify::Add([
			'FROM_USER_ID' => 0,
			'TO_USER_ID' => $userId,
			'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => Driver::INTERNAL_MODULE_ID,
			'NOTIFY_EVENT' => CreatorNotifyPolicy::EVENT_FILES,
			'NOTIFY_TAG' => SyncConflictNotifyTags::restoreResult($fileId, $userId),
			'NOTIFY_MESSAGE' => $text,
			'NOTIFY_MESSAGE_OUT' => $messageOut,
		]);
	}
}
