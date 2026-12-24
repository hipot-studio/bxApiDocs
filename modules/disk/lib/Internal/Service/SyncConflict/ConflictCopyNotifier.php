<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\CreatorNotify\CreatorNotifyMessages;
use Bitrix\Disk\Internal\Service\CreatorNotify\CreatorNotifyPolicy;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Tells the author of the current version of a file and its owner that a desktop saved its conflicting change
 * as a copy next to it, since the history could not keep the version the change would overwrite.
 */
final class ConflictCopyNotifier
{
	private readonly CreatorNotifyPolicy $policy;

	public function __construct(?CreatorNotifyPolicy $policy = null)
	{
		$this->policy = $policy ?? new CreatorNotifyPolicy();
	}

	public function notify(File $original, File $copy, int $copyAuthorId): void
	{
		if ($copyAuthorId <= 0 || !Loader::includeModule('im'))
		{
			return;
		}

		// The copy of a link stays next to the link, but the authors of the content are those of the real file
		$original = $original->getRealObject() ?? $original;
		$head = $original->getLastVersion();
		$recipientIds = array_unique(array_filter([
			(int)($head?->getObjectUpdatedBy() ?: $head?->getCreatedBy()),
			(int)$original->getCreatedBy(),
		]));

		$urlManager = Driver::getInstance()->getUrlManager();
		$name = (string)$original->getName();
		$url = (string)$urlManager->getPathFileDetail($original);
		$copyName = (string)$copy->getName();
		$copyUrl = (string)$urlManager->getPathFileDetail($copy);

		foreach ($recipientIds as $recipientId)
		{
			if (
				$recipientId === $copyAuthorId
				|| !$this->policy->canRead($original, $recipientId)
				|| !$this->policy->canRead($copy, $recipientId)
			)
			{
				continue;
			}

			$this->policy->send($recipientId, [
				'FROM_USER_ID' => $copyAuthorId,
				'NOTIFY_TYPE' => 'IM_NOTIFY_FROM',
				'NOTIFY_EVENT' => CreatorNotifyPolicy::EVENT_FILES,
				'NOTIFY_TAG' => SyncConflictNotifyTags::copy((int)$original->getId(), $recipientId),
				'NOTIFY_MESSAGE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
					'DISK_SYNC_CONFLICT_COPY_NOTIFY_MESSAGE',
					['#NAME#' => self::link($name, $url), '#COPY#' => self::link($copyName, $copyUrl)],
					$languageId,
				),
				'NOTIFY_MESSAGE_OUT' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
					'DISK_SYNC_CONFLICT_COPY_NOTIFY_MESSAGE_OUT',
					['#NAME#' => $name, '#URL#' => $url, '#COPY#' => $copyName, '#COPY_URL#' => $copyUrl],
					$languageId,
				),
			]);
		}
	}

	private static function link(string $name, string $url): string
	{
		return '<a href="' . htmlspecialcharsbx($url) . '">' . CreatorNotifyMessages::escapeName($name) . '</a>';
	}
}
