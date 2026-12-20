<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\ExternalLink;

use Bitrix\Disk\Document\Flipchart\BoardSessionTerminationService;
use Bitrix\Disk\Document\OnlyOffice\Service\OnlyOfficeSessionTerminationService;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Main\Application;
use Throwable;

/**
 * Ends the document sessions opened by a public link once the link asks for a password they were not asked for.
 *
 * The page of the link checks the password before a session is created, and the session is not asked again:
 * {@see \Bitrix\Disk\Document\Models\DocumentSession::canEdit()} is also called by the save callback of the editor
 * server, where no session of the visitor's browser holds the confirmation. So a password turned on or changed
 * ends the sessions of the link, as the deletion of the link does, and the editor is opened again through the
 * page of the link.
 */
class ExternalLinkPasswordSessionTerminator
{
	/**
	 * The sessions are ended in a background job after the commit: dropping them calls the editor server.
	 */
	public function schedule(ExternalLink $externalLink, AuditTransaction $transaction): void
	{
		$file = $externalLink->getObject()?->getRealObject();
		if (!$file instanceof File)
		{
			return;
		}

		$externalLinkId = (int)$externalLink->getId();
		$transaction->addAfterCommit(function () use ($file, $externalLinkId): void {
			$this->dispatch(fn() => $this->terminate($file, $externalLinkId));
		});
	}

	public function terminate(File $file, int $externalLinkId): void
	{
		$this->createOnlyOfficeService($file)?->terminateSessionsByExternalLink($externalLinkId);
		$this->createBoardService($file)->terminateSessionsByExternalLink($externalLinkId);
	}

	protected function dispatch(\Closure $job): void
	{
		Application::getInstance()->addBackgroundJob($job);
	}

	/**
	 * Null while the editor server is not configured: then there is no session of it to end.
	 */
	protected function createOnlyOfficeService(File $file): ?OnlyOfficeSessionTerminationService
	{
		try
		{
			return new OnlyOfficeSessionTerminationService($file);
		}
		catch (Throwable)
		{
			return null;
		}
	}

	/**
	 * A guest of a board is asked again by nobody: comments and annotations are requested by the board server,
	 * which holds no browser session with the confirmed password. Only an active session lets the guest in.
	 */
	protected function createBoardService(File $file): BoardSessionTerminationService
	{
		return new BoardSessionTerminationService($file);
	}
}
