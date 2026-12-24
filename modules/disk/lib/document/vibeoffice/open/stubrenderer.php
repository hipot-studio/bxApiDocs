<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\ConnectingScreen;
use Bitrix\Disk\Document\Vibeoffice\OpenFailureScreen;
use Bitrix\Disk\File;
use Bitrix\Main\Application;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;

final class StubRenderer
{
	private const TEMPLATE_DIR = '/bitrix/components/bitrix/disk.file.editor-vibeoffice/templates/.default';

	public static function loadTemplateMessages(): void
	{
		Loc::loadLanguageFile(Application::getDocumentRoot() . self::TEMPLATE_DIR . '/template.php');
	}

	/** A final refusal may precede the first successful document session. */
	public static function forEntry(
		StubKind $kind, OpenReason $reason, ?EntryAdmission $entry, string $traceId, ?string $pageDownloadProof,
	): string
	{
		$download = '';
		$returnFile = null;
		if ($kind !== StubKind::NoAccess && $entry !== null)
		{
			try
			{
				$source = $entry->refresh(readOnly: true);
				if ($source !== null && $source->viewFingerprint() === $entry->viewFingerprint())
				{
					$userId = (int)\Bitrix\Main\Engine\CurrentUser::get()->getId();
					$download = $source->channel === 'external'
						? EditorPresentation::externalDownloadUrl($source, $pageDownloadProof, $userId)
						: ConnectingScreen::downloadUrl($source->file, $source->version, $source->attachment,
							$userId, $source->channel === 'unified', $source->link);
					$returnFile = $source->channel !== 'external' && $source->link === null ? $source->file : null;
				}
			}
			catch (\Throwable)
			{
				// Optional actions require a fresh source and its download policy.
			}
		}

		return self::card($kind, $reason, null, $traceId, $download, $returnFile);
	}

	public static function historicalConfirmationFailure(?Result $confirmation): HttpResponse
	{
		$authorized = isset($confirmation?->getData()['verifiedContext']);
		$content = self::card(
			$authorized ? StubKind::EditorUnavailable : StubKind::NoAccess,
			$authorized ? OpenReason::StateUnavailable : OpenReason::AccessDenied,
			null, null,
		);

		return (new HttpResponse())->setStatus($authorized ? 409 : 404)->setContent($content);
	}

	public static function card(
		StubKind $kind,
		OpenReason $reason,
		?DocumentSession $session,
		?string $traceId,
		?string $authorizedDownloadUrl = null,
		?File $returnFile = null,
	): string
	{
		$templateDir = Application::getDocumentRoot() . self::TEMPLATE_DIR;
		self::loadTemplateMessages();
		$screen = OpenFailureScreen::forKind($kind);
		$description = $screen['description'];
		if ($kind === StubKind::CannotOpen)
		{
			$description = match ($reason)
			{
				OpenReason::FileTooLarge => 'DISK_FILE_EDITOR_VIBEOFFICE_LARGE_FILE_DESCR',
				OpenReason::FiletypeMismatch => 'DISK_FILE_EDITOR_VIBEOFFICE_FILETYPE_MISMATCH_DESCR',
				OpenReason::UnsupportedFiletype => 'DISK_FILE_EDITOR_VIBEOFFICE_UNSUPPORTED_FILETYPE_DESCR',
				default => $description,
			};
		}
		$clientFailure = $kind === StubKind::Outage && $traceId === null;
		if ($clientFailure)
		{
			$description = match ($reason)
			{
				OpenReason::BrowserOffline => 'DISK_FILE_EDITOR_VIBEOFFICE_STUB_BROWSER_OFFLINE_DESCR',
				OpenReason::DiskOpenResponseMissing => 'DISK_FILE_EDITOR_VIBEOFFICE_STUB_DISK_OPEN_RESPONSE_MISSING_DESCR',
				OpenReason::DiskOpenResponseInvalid => 'DISK_FILE_EDITOR_VIBEOFFICE_OPEN_413_OTHER_DESCR',
				OpenReason::EditorNotReady => 'DISK_FILE_EDITOR_VIBEOFFICE_STUB_EDITOR_NOT_READY_DESCR',
				default => $description,
			};
		}
		$needsOpenTrace = $clientFailure && $reason === OpenReason::EditorNotReady;
		$actions = StubActions::forSession($session, $authorizedDownloadUrl, $returnFile);
		$titleId = 'disk-vibeoffice-stub-' . Random::getString(12);

		ob_start();
		try
		{
			require $templateDir . '/open-error-card.php';

			return (string)ob_get_contents();
		}
		finally
		{
			ob_end_clean();
		}
	}
}
