<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Disk\Config\Feature\CreatorNotificationsFlag;
use Bitrix\Disk\Driver;
use Bitrix\Disk\User;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;

final class SharedDeletionNotifier
{
	private readonly CreatorNotifyPolicy $policy;
	private readonly CreatorNotifyMessages $messages;

	public function __construct(?CreatorNotifyPolicy $policy = null, ?CreatorNotifyMessages $messages = null)
	{
		$this->policy = $policy ?? new CreatorNotifyPolicy();
		$this->messages = $messages ?? new CreatorNotifyMessages();
	}

	public function notify(SharedDeletionOperation $op): void
	{
		foreach ($op->collectRecipients() as $recipientId => $recipient)
		{
			if (
				!Feature::isEnabled(CreatorNotificationsFlag::class, new Context($recipientId))
				|| !$this->policy->isSiteAllowed($recipientId, CreatorNotifyPolicy::EVENT_DELETION)
			)
			{
				continue;
			}

			$showRoot = $op->isRootFolder() && $recipient['rootReadable'];
			$objectId = $showRoot ? $op->getRootId() : array_key_first($recipient['files']);
			$name = $showRoot ? $op->getRootName() : $recipient['files'][$objectId];
			$url = Driver::getInstance()->getUrlManager()::getUrlFocusController(
				'showObjectInTrashCanGrid',
				['objectId' => $objectId],
			);
			$actorFemale = User::loadById($op->getActorId())?->getPersonalGender() === 'F';
			$restCount = count($recipient['files']) - 1;
			if ($showRoot)
			{
				$fields = $this->messages->folderDeleted($name, $url, $actorFemale);
			}
			elseif ($restCount > 0)
			{
				$fields = $this->messages->filesDeleted($name, $url, $restCount, $actorFemale);
			}
			else
			{
				$fields = $this->messages->fileDeleted($name, $url, $actorFemale);
			}

			$this->policy->send($recipientId, $fields + [
				'FROM_USER_ID' => $op->getActorId(),
				'NOTIFY_TYPE' => 'IM_NOTIFY_FROM',
				'NOTIFY_EVENT' => CreatorNotifyPolicy::EVENT_DELETION,
				'NOTIFY_TAG' => 'disk|DEL|' . $op->getRootId(),
			]);
		}
	}
}
