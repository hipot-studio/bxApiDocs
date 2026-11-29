<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;

final class ConnectingScreen
{
	public static function render(
		?Disk\File $file,
		?Disk\Version $version,
		?Disk\AttachedObject $attachedObject,
		bool $unifiedLinkMode = false,
		?Disk\ExternalLink $classicLink = null,
	): string
	{
		CloudAutoConnectJournal::requestImmediateAttempt();

		return (string)$GLOBALS['APPLICATION']->includeComponent(
			'bitrix:ui.sidepanel.wrapper',
			'',
			[
				'RETURN_CONTENT' => true,
				'POPUP_COMPONENT_NAME' => 'bitrix:disk.file.editor-vibeoffice',
				'POPUP_COMPONENT_TEMPLATE_NAME' => '',
				'POPUP_COMPONENT_PARAMS' => [
					'TEMPLATE' => 'connecting',
					'CONNECTING_DOWNLOAD_URL' => $file === null ? '' : self::downloadUrl(
						$file, $version, $attachedObject, (int)CurrentUser::get()->getId(), $unifiedLinkMode, $classicLink,
					),
					'CONNECTING_FILE_NAME' => (string)($version ?? $file)?->getName(),
				],
				'PLAIN_VIEW' => true,
				'IFRAME_MODE' => true,
				'PREVENT_LOADING_WITHOUT_IFRAME' => false,
				'USE_PADDING' => false,
			],
		);
	}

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
