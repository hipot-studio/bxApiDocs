<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Analytics\Enum\DocumentTypeEnum;
use Bitrix\Disk\Analytics\Enum\OpenTypeEnum;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\OnlyOffice\Editor\ConfigBuilder;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Document\Vibeoffice\ConnectingScreen;
use Bitrix\Disk\Document\Vibeoffice\OpenFailureScreen;
use Bitrix\Disk\Document\Vibeoffice\OpeningOperation;
use Bitrix\Disk\Document\Vibeoffice\PortalReadiness;
use Bitrix\Disk\Document\Vibeoffice\VibeofficeHandler;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UuidGenerator;

final readonly class EntryShell
{
	/** Public addresses are supplied by the source component after it checks the link. */
	public function __construct(
		private string $channel,
		private array $entry,
		private string $requestedMode,
		private ?DocumentSession $session = null,
		private ?string $guestEditUrl = null,
		private ?string $externalDownloadUrl = null,
		private int $editorMode = ConfigBuilder::VISUAL_MODE_USUAL,
		private ?string $externalViewUrl = null,
		private ?array $analytics = null,
	)
	{
	}

	/** Creation did not produce a file, so there is no source or download to resolve. */
	public static function forUnavailableCreation(): self
	{
		return new self('create', [], 'view');
	}

	public function prepare(bool $recordActivity = false): array
	{
		$user = CurrentUser::get();
		$userId = (int)$user->getId();
		$traceId = UuidGenerator::generateV4();
		if ($this->channel === 'create')
		{
			$reason = VibeofficeHandler::isEnabled() ? OpenReason::PortalConnecting : OpenReason::FeatureDisabled;

			return $this->stub(StubKind::EditorUnavailable, $reason, $traceId, null, '');
		}
		$source = EntryAdmission::resolve($this->channel, $this->entry, $user, readOnly: true);
		if ($source === null)
		{
			return $this->stub(StubKind::NoAccess, OpenReason::AccessDenied, $traceId, null, '');
		}

		$session = $this->session === null ? null : $source->currentSession(
			(int)$this->session->getId(), $this->session->getExternalHash(),
		)->getData()['session'] ?? null;
		$download = $this->downloadUrl($source, $userId);
		$returnFile = $this->channel !== 'external' && $source->link === null ? $source->file : null;
		if (!VibeofficeHandler::isEnabled())
		{
			return $this->stub(StubKind::EditorUnavailable, OpenReason::FeatureDisabled, $traceId, $session, $download, $returnFile);
		}
		if (PortalReadiness::isConnecting())
		{
			CloudAutoConnectJournal::requestImmediateAttempt();

			return $this->stub(StubKind::EditorUnavailable, OpenReason::PortalConnecting, $traceId, $session, $download, $returnFile);
		}

		$external = $this->channel === 'external';
		$anonymous = $userId <= 0;
		$guestEditUrl = $external && $anonymous && $source->version === null && $source->link?->allowEdit()
			&& $this->guestEditUrl !== null && preg_match('#^/(?!/)[^\\\\\x00-\x20\x7f]*$#D', $this->guestEditUrl) === 1
			? $this->guestEditUrl : null;
		StubRenderer::loadTemplateMessages();
		if ($recordActivity && !$external)
		{
			$this->recordEntryActivity($source, $userId);
		}

		return [
			'OPEN_TITLE' => (string)($source->version ?? $source->file)->getName(),
			'OPEN_SHELL' => [
				'channel' => $this->channel,
				'editorOptions' => EditorPresentation::forShell($source, $this->entry, $download, $guestEditUrl, $this->externalViewUrl),
				'externalLinkMode' => $external,
				...($external && $download !== '' ? ['pageDownloadProof' => PageDownloadProof::issue($source, $download)] : []),
				'isAnonymous' => $anonymous,
				'linkToEdit' => $guestEditUrl,
				'documentSession' => $session === null ? null : [
					'id' => (int)$session->getId(),
					'hash' => $session->getExternalHash(),
				],
				'entry' => $this->entry,
				'editorMode' => $this->editorMode === ConfigBuilder::VISUAL_MODE_COMPACT
					? ConfigBuilder::VISUAL_MODE_COMPACT : ConfigBuilder::VISUAL_MODE_USUAL,
				'requestedMode' => $this->requestedMode === 'edit' && $source->version === null ? 'edit' : 'view',
				'messages' => [
					'loading' => (string)Loc::getMessage('DISK_FILE_EDITOR_VIBEOFFICE_PAGE_LOADING'),
					'viewTemporary' => (string)Loc::getMessage('DISK_FILE_EDITOR_VIBEOFFICE_VIEW_TEMPORARY'),
					'viewPermanent' => (string)Loc::getMessage('DISK_FILE_EDITOR_VIBEOFFICE_VIEW_PERMANENT'),
					'viewAvailable' => (string)Loc::getMessage('DISK_FILE_EDITOR_VIBEOFFICE_VIEW_EDIT_AVAILABLE'),
					'edit' => (string)Loc::getMessage('DISK_FILE_EDITOR_VIBEOFFICE_VIEW_EDIT_ACTION'),
					'offline' => (string)Loc::getMessage('DISK_FILE_EDITOR_VIBEOFFICE_PAGE_OFFLINE'),
					'editorDisconnected' => (string)Loc::getMessage('DISK_FILE_EDITOR_VIBEOFFICE_PAGE_EDITOR_DISCONNECTED'),
				],
				'fuseMs' => OpeningOperation::TOTAL_MS,
				'traceId' => $traceId,
				'outageCard' => StubRenderer::card(
					StubKind::Outage, OpenReason::PlatformUnreachable, $session, $traceId, $download, $returnFile,
				),
				'openResponseMissingCard' => StubRenderer::card(
					StubKind::Outage, OpenReason::DiskOpenResponseMissing, $session, null, $download, $returnFile,
				),
				'openResponseInvalidCard' => StubRenderer::card(
					StubKind::Outage, OpenReason::DiskOpenResponseInvalid, $session, null, $download, $returnFile,
				),
				'offlineCard' => StubRenderer::card(
					StubKind::Outage, OpenReason::BrowserOffline, $session, null, $download, $returnFile,
				),
				'editorUnavailableCard' => StubRenderer::card(
					StubKind::Outage, OpenReason::EditorNotReady, $session, null, $download, $returnFile,
				),
			],
		];
	}

	private function recordEntryActivity(EntryAdmission $source, int $userId): void
	{
		if ($userId > 0)
		{
			$tracked = Driver::getInstance()->getTrackedObjectManager();
			if ($source->attachment !== null)
			{
				$tracked->pushAttachedObject($userId, $source->attachment, true);
			}
			else
			{
				$tracked->pushFile($userId, $source->file, true);
			}
		}
		if ($this->analytics === null)
		{
			return;
		}

		$file = $source->file;
		$element = $this->analytics['c_element'] ?? 'docs_attach';
		$type = $this->requestedMode === 'edit' && $source->viewReason === null ? OpenTypeEnum::Edit : OpenTypeEnum::View;
		Application::getInstance()->addBackgroundJob(static function () use ($file, $element, $type): void {
			$event = (new AnalyticsEvent(event: 'open', tool: 'docs', category: 'docs'))
				->setSubSection($file->isNewByCreateTime() ? 'new_element' : 'old_element')
				->setP4("fileId_{$file->getId()}")
				->setType($type->value)
				->setElement($element);
			$documentType = DocumentTypeEnum::getByExtension($file->getExtension());
			if ($documentType !== null)
			{
				$event->setP3($documentType->value);
			}
			$event->send();
		});
	}

	private function downloadUrl(EntryAdmission $source, int $userId): string
	{
		if ($this->channel === 'external')
		{
			// The external component issued this exact action after checking the file's download rights.
			return $source->link === null ? '' : ($this->externalDownloadUrl ?? '');
		}

		return ConnectingScreen::downloadUrl(
			$source->file, $source->version, $source->attachment, $userId, $this->channel === 'unified', $source->link,
		);
	}

	private function stub(
		StubKind $kind,
		OpenReason $reason,
		string $traceId,
		?DocumentSession $session,
		string $download,
		?File $returnFile = null,
	): array
	{
		$card = StubRenderer::card($kind, $reason, $session, $traceId, $download, $returnFile);

		return [
			'OPEN_TITLE' => (string)Loc::getMessage(OpenFailureScreen::forKind($kind)['title']),
			'OPEN_STUB' => $card,
		];
	}
}
