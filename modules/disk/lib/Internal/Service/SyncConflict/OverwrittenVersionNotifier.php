<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\CreatorNotify\CreatorNotifyMessages;
use Bitrix\Disk\Internal\Service\CreatorNotify\CreatorNotifyPolicy;
use Bitrix\Disk\Version;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Tells the author of a version overwritten by a sync conflict that it is in the history,
 * and offers to restore it.
 */
final class OverwrittenVersionNotifier
{
	private readonly CreatorNotifyPolicy $policy;

	public function __construct(?CreatorNotifyPolicy $policy = null)
	{
		$this->policy = $policy ?? new CreatorNotifyPolicy();
	}

	public function notify(File $file, Version $conflictVersion, int $actorId): void
	{
		$mark = $conflictVersion->getSyncConflictMark();
		if ($mark === null || $actorId <= 0 || !Loader::includeModule('im'))
		{
			return;
		}

		// A link of the file in the storage of the actor writes its versions into the real file
		$file = $file->getRealObject() ?? $file;
		$overwritten = Version::loadById($mark->overwrittenVersionId);
		if (!$overwritten || (int)$overwritten->getObjectId() !== (int)$file->getId())
		{
			return;
		}

		$recipientId = (int)($overwritten->getObjectUpdatedBy() ?: $overwritten->getCreatedBy());
		if ($recipientId <= 0 || $recipientId === $actorId || !$this->policy->canRead($file, $recipientId))
		{
			return;
		}

		$url = (string)Driver::getInstance()->getUrlManager()->getPathFileHistory($file);
		$name = (string)$file->getName();
		$canRestore = $file->canManageVersions($file->getStorage()->getSecurityContext($recipientId));
		// a recipient who may not restore the version is only told where it is, the press would be refused
		$messageCode = $canRestore
			? 'DISK_SYNC_CONFLICT_NOTIFY_MESSAGE'
			: 'DISK_SYNC_CONFLICT_NOTIFY_MESSAGE_NO_RESTORE'
		;

		// CIMNotify::add replaces the earlier notification with the same tag, so only the latest conflict stays
		$fields = [
			'FROM_USER_ID' => $actorId,
			'NOTIFY_TYPE' => 'IM_NOTIFY_FROM',
			'NOTIFY_EVENT' => CreatorNotifyPolicy::EVENT_FILES,
			'NOTIFY_TAG' => SyncConflictNotifyTags::overwritten((int)$file->getId(), $recipientId),
			'NOTIFY_MESSAGE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
				$messageCode,
				['#NAME#' => CreatorNotifyMessages::escapeName($name), '#URL#' => htmlspecialcharsbx($url)],
				$languageId,
			),
			'NOTIFY_MESSAGE_OUT' => static fn(?string $languageId = null): string => str_replace(
				'#NAME#',
				$name,
				strip_tags((string)Loc::getMessage(
					$messageCode,
					['#NAME#' => '#NAME#', '#URL#' => $url],
					$languageId,
				)) . "\n" . $url,
			),
		];
		if ($canRestore)
		{
			$fields['NOTIFY_TYPE'] = 'IM_NOTIFY_CONFIRM';
			$fields['NOTIFY_SUB_TAG'] = SyncConflictNotifyTags::versions(
				(int)$overwritten->getId(),
				(int)$conflictVersion->getId(),
				(int)$conflictVersion->getFileId(),
			);
			$fields['NOTIFY_BUTTONS'] = [[
				'TITLE' => (string)Loc::getMessage('DISK_SYNC_CONFLICT_NOTIFY_RESTORE'),
				'VALUE' => 'Y',
				'TYPE' => 'accept',
			]];
		}

		$this->policy->send($recipientId, $fields);
	}
}
