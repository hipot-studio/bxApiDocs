<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\UrlManager;

final class ReturnTarget
{
	public static function forSession(?DocumentSession $session, ?int $userId, bool $isGuest): ?string
	{
		$file = null;
		if (!$isGuest && $userId > 0 && $session !== null && !$session->getExternalLinkId()
			&& $session->getContextRaw() !== null && !$session->getContext()?->getExternalLinkId())
		{
			$file = $session->getFile();
		}

		return self::forFile($file, $userId, $isGuest);
	}

	public static function forFile(?File $file, ?int $userId, bool $isGuest): ?string
	{
		if ($isGuest || $userId === null || $userId <= 0)
		{
			return null;
		}
		$security = $file?->getStorage()?->getSecurityContext($userId, false);
		if ($security && !$file->isDeleted() && $file->canRead($security) && $file->getParent()?->canRead($security))
		{
			return UrlManager::getUrlFocusController('showObjectInGrid', ['objectId' => $file->getId()]);
		}

		return (string)Driver::getInstance()->getUrlManager()->getUrlForUserDisk($userId);
	}
}
