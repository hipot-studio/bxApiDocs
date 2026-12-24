<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Controller\DocumentService;
use Bitrix\Disk\Document\DocumentEditorUser;
use Bitrix\Disk\Document\Models\DocumentService as EditorService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\OpenRoutePolicy;
use Bitrix\Disk\File;
use Bitrix\Main\Engine\CurrentUser;

final class StubActions
{
	/**
	 * Link entries supply the address already authorized by their own download policy.
	 * An empty address explicitly denies download. The session fallback only uses direct rights.
	 */
	public static function forSession(?DocumentSession $session, ?string $authorizedDownloadUrl, ?File $returnFile = null): array
	{
		$userId = (int)CurrentUser::get()->getId();
		$isGuest = $userId <= 0 || DocumentEditorUser::isCurrentUserDocumentEditor();
		$actions = [];
		$return = $returnFile !== null
			? ReturnTarget::forFile($returnFile, $userId, $isGuest)
			: ReturnTarget::forSession($session, $userId, $isGuest);
		if ($return !== null)
		{
			$actions['return'] = $return;
		}
		$download = $authorizedDownloadUrl ?? self::sessionDownloadUrl($session, $userId);
		if ($download !== null && preg_match('#^/(?!/)[^\\\\\x00-\x1F\x7F]*$#D', $download) === 1)
		{
			$actions['download'] = $download;
		}

		return $actions;
	}

	private static function sessionDownloadUrl(?DocumentSession $session, int $userId): ?string
	{
		if ($userId <= 0 || $session === null || !$session->isActive() || !$session->belongsToUser($userId)
			|| $session->getService() !== EditorService::Vibeoffice || $session->getExternalLinkId()
			|| $session->getContextRaw() === null || $session->getContext()?->getExternalLinkId())
		{
			return null;
		}
		$selection = OpenRoutePolicy::selectSession($session);
		$file = $selection['file'] ?? null;
		$security = $file?->getStorage()?->getSecurityContext($userId, false);
		if (!$security || $file->isDeleted() || !$session->canDownload($security)
			|| !($session->isEdit() ? $session->canEdit($security) : $session->canRead($security)))
		{
			return null;
		}

		return (string)(new DocumentService())->getActionUri('downloadDocument', [
			'documentSessionId' => $session->getId(),
			'documentSessionHash' => $session->getExternalHash(),
		]);
	}
}
