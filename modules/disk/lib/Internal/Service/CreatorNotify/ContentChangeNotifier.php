<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Disk\Config\Feature\CreatorNotificationsFlag;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\User;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;

final class ContentChangeNotifier
{
	private readonly CreatorNotifyPolicy $policy;
	private readonly CreatorNotifyMessages $messages;

	public function __construct(?CreatorNotifyPolicy $policy = null, ?CreatorNotifyMessages $messages = null)
	{
		$this->policy = $policy ?? new CreatorNotifyPolicy();
		$this->messages = $messages ?? new CreatorNotifyMessages();
	}

	public function notify(File $file, int $actorId): void
	{
		$recipientId = (int)$file->getCreatedBy();
		if (
			$recipientId <= 0
			|| $file->isLink()
			|| !$this->policy->isEligibleActor($actorId, $recipientId)
			|| !Feature::isEnabled(CreatorNotificationsFlag::class, new Context($recipientId))
			|| !$this->policy->isStorageInScope($file->getStorage())
		)
		{
			return;
		}

		// the overwritten author gets the conflict notification instead
		if ($file->getLastVersion()?->getSyncConflictMark()?->overwrittenById === $recipientId)
		{
			return;
		}

		if (
			$this->policy->filterOutsideAttachmentFolders([(int)$file->getId()]) === []
			|| !$this->policy->canRead($file, $recipientId)
			|| !$this->policy->isSiteAllowed($recipientId, CreatorNotifyPolicy::EVENT_FILES)
		)
		{
			return;
		}

		$actor = User::loadById($actorId);
		$url = Driver::getInstance()->getUrlManager()::getUrlFocusController(
			'openFileDetail',
			['fileId' => $file->getId()],
		);
		$fields = $this->messages->fileChanged(
			(string)$file->getName(),
			$url,
			$actor?->getPersonalGender() === 'F',
		);
		$this->policy->send($recipientId, $fields + [
			'FROM_USER_ID' => $actorId,
			'NOTIFY_TYPE' => 'IM_NOTIFY_FROM',
			'NOTIFY_EVENT' => CreatorNotifyPolicy::EVENT_FILES,
			'NOTIFY_TAG' => 'disk|FILE_CHANGE|' . $file->getId() . '|' . $actorId,
		]);
	}
}
