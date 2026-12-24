<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Main\DI\ServiceLocator;

final class ConnectingScreen
{
	public static function downloadUrl(
		Disk\File $file,
		?Disk\Version $version,
		?Disk\AttachedObject $attachedObject,
		int $userId,
		bool $unifiedLinkMode,
		?Disk\ExternalLink $classicLink = null,
	): string
	{
		$locator = ServiceLocator::getInstance();
		if ($classicLink !== null && !$classicLink->allowEdit()
			&& !$locator->get(DownloadAccess::class)->checkExternalLink($file, $classicLink))
		{
			return '';
		}

		$urlManager = Disk\Driver::getInstance()->getUrlManager();
		if ($attachedObject !== null
			&& (int)$attachedObject->getFile()?->getRealObjectId() === (int)$file->getRealObjectId()
			&& (int)$attachedObject->getVersionId() === (int)$version?->getId()
			&& $attachedObject->canRead($userId)
			&& $attachedObject->canDownload($userId))
		{
			return $urlManager->getUrlUfController('download', ['attachedId' => $attachedObject->getId()]);
		}

		$securityContext = $file->getStorage()?->getSecurityContext($userId, $unifiedLinkMode);
		if (!$securityContext || !$file->canDownload($securityContext))
		{
			return '';
		}
		$downloadUrl = $version
			? $urlManager->getUrlForDownloadVersion($version)
			: $urlManager->getUrlForDownloadFile($file)
		;
		if ($unifiedLinkMode)
		{
			$access = $locator->get(UnifiedLinkAccessService::class);

			return $locator->get(UnifiedLinkUrl::class)->addUlsToUrl(
				url: $downloadUrl,
				uls: $version
					? $access->getUlsForVersion($file->getId(), $version->getId())
					: $access->getUlsForObjectId($file->getId()),
			);
		}

		return $downloadUrl;
	}
}
