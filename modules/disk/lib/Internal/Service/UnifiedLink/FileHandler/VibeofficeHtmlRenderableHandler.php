<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\UnifiedLink\FileHandler;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Document\DocumentSource;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Disk\Document\Vibeoffice\VibeofficeHandler;
use Bitrix\Disk\File;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\Internal\Service\Document\DocumentViewPolicy;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Disk\Internal\Service\UnifiedLink\ExternalLinkContext;

class VibeofficeHtmlRenderableHandler implements
	HtmlRenderableHandler,
	AutomaticEditModeCapable,
	OpeningNoticeCodeAware
{
	private ?string $openingNoticeCode = null;
	private ?ShortLinkOpening $shortLinkOpening = null;
	private ?ExternalLink $classicLinkSource = null;
	private ?AttachedObject $addressedAttachment = null;

	public function __construct(
		private readonly File $file,
		private readonly DocumentSource $documentSource,
		private readonly array $analytics = [],
	)
	{
	}

	public function view(): HandlerOperationResult
	{
		return $this->renderOpening('view');
	}

	public function edit(): HandlerOperationResult
	{
		return $this->renderOpening('edit');
	}

	public function setOpeningNoticeCode(?string $code): void
	{
		$this->openingNoticeCode = in_array($code, OpeningNoticeCodeAware::ALLOWED_CODES, true) ? $code : null;
	}

	/**
	 * The short opening the editor is shown for: it reaches the shell apart from the access context of the
	 * session, together with the mode the opening was allowed.
	 */
	public function setShortLinkOpening(ShortLinkOpening $shortLinkOpening): void
	{
		$this->shortLinkOpening = $shortLinkOpening;
	}

	public function getShortLinkOpening(): ?ShortLinkOpening
	{
		return $this->shortLinkOpening;
	}

	public function setClassicLinkSource(?ExternalLink $externalLink): void
	{
		$this->classicLinkSource = $externalLink;
	}

	public function setAddressedAttachment(?AttachedObject $attachment): void
	{
		$this->addressedAttachment = $attachment;
	}

	/**
	 * The pair the address of editing itself asks for: the type the file is stored as and the extension
	 * the engine can edit. The factory tells apart the type "document" and the type "pdf" only to pick
	 * this handler for both, while the address of editing accepts the first of them alone - and the
	 * stored type is not recomputed when the file is renamed. The extension is asked of the source that
	 * is opened, the way the factory asks it: a revision keeps the name it was saved under. An office
	 * format stored under a type of its own (a template) is admitted by the address of editing on the same
	 * terms (@see DocumentViewPolicy::isEditableAdditionalVibeofficeSource()).
	 */
	public function supportsAutomaticEditMode(): bool
	{
		$revision = $this->documentSource->getVersion()
			?? $this->documentSource->getAttachedObject()?->getVersion()
		;

		if ((int)$this->file->getTypeFile() !== TypeFile::DOCUMENT)
		{
			return DocumentViewPolicy::isEditableAdditionalVibeofficeSource($this->file, $revision);
		}

		return VibeofficeHandler::isEditable($revision?->getExtension() ?? $this->file->getExtension());
	}

	private function renderOpening(string $mode): HandlerOperationResult
	{
		$entry = [];
		if ($this->shortLinkOpening !== null)
		{
			$entry = ['code' => $this->shortLinkOpening->getCode()];
		}
		elseif ($this->documentSource->hasValidFile())
		{
			$entry = ['uniqueCode' => (string)$this->file->getUniqueCode()];
			$attachment = $this->addressedAttachment ?? $this->documentSource->getAttachedObject();
			$version = $this->documentSource->getVersion() ?? $attachment?->getVersion();
			if ($attachment !== null)
			{
				$entry['attachedId'] = (int)$attachment->getId();
			}
			if ($version !== null)
			{
				$entry['versionId'] = (int)$version->getId();
			}
			if ($this->classicLinkSource !== null)
			{
				$entry[ExternalLinkContext::getParameterName()] = ExternalLinkContext::create(
					$this->classicLinkSource, $this->file, (int)$attachment?->getId(), (int)$version?->getId(),
				);
			}
		}
		if ($this->openingNoticeCode === OpeningNoticeCodeAware::OBJECT_LOCK_EDIT_VIEW)
		{
			$mode = 'edit';
		}
		$this->openingNoticeCode = null;

		return $this->renderShell([
			'OPEN_SHELL' => new Vibeoffice\Open\EntryShell('unified', $entry, $mode, analytics: $this->analytics),
		]);
	}

	protected function renderShell(array $params): HandlerOperationResult
	{
		$content = $GLOBALS['APPLICATION']->includeComponent(
			'bitrix:ui.sidepanel.wrapper',
			'',
			[
				'RETURN_CONTENT' => true,
				'POPUP_COMPONENT_NAME' => 'bitrix:disk.file.editor-vibeoffice',
				'POPUP_COMPONENT_TEMPLATE_NAME' => '',
				'POPUP_COMPONENT_PARAMS' => $params,
				'PLAIN_VIEW' => true,
				'IFRAME_MODE' => true,
				'PREVENT_LOADING_WITHOUT_IFRAME' => false,
				'USE_PADDING' => false,
			],
		);

		return HandlerOperationResult::createSuccess($content, headers: ['Cache-Control' => 'no-store']);
	}


}
