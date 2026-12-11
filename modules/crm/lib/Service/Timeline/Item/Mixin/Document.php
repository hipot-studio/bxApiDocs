<?php

namespace Bitrix\Crm\Service\Timeline\Item\Mixin;

use Bitrix\Crm\Integration\DocumentGenerator\DataProvider\CrmEntityDataProvider;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\Service\Timeline\Item\CardReader;
use Bitrix\Crm\Service\Timeline\Layout;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Uri;

/**
 * @mixin \Bitrix\Crm\Service\Timeline\Item\Configurable
 */
trait Document
{
	private \Bitrix\DocumentGenerator\Document | null | false $document = false;
	private ?bool $isClosedDocument = null;

	public static function isActive(): bool
	{
		return DocumentGeneratorManager::getInstance()->isEnabled();
	}

	private function getDocument(): ?\Bitrix\DocumentGenerator\Document
	{
		if ($this->document === false)
		{
			Loader::requireModule('documentgenerator');

			$this->document = \Bitrix\DocumentGenerator\Document::loadById($this->getDocumentId());
		}

		return $this->document;
	}

	/**
	 * Whether the document is closed to the reader of the card ({@see CrmEntityDataProvider::isDocumentClosedTo()}):
	 * its entry keeps its kind, its date and its title, and nothing to open, print or download it with.
	 */
	private function isClosedDocument(): bool
	{
		if ($this->isClosedDocument === null)
		{
			// The user of the context of a pushed card is the author of the change, not its reader: such a card
			// is built for a reader not known, and the cards that may see the document read the entry anew.
			$context = $this->getContext();
			$provider = $this->getDocument()?->getProvider();
			$isUnknownReader = CardReader::isUnknown($context);
			$this->isClosedDocument = $provider instanceof CrmEntityDataProvider
				&& (
					$isUnknownReader
						? $provider->isDocumentClosedToUnknownReader()
						: $provider->isDocumentClosedTo(CardReader::idOf($context))
				)
			;
			if ($this->isClosedDocument)
			{
				CardReader::noteValueLeftOut($context);
			}
		}

		return $this->isClosedDocument;
	}

	private function getDocumentId(): int
	{
		return (int)$this->getModel()->getAssociatedEntityId();
	}

	private function getOpenDocumentAction(): Layout\Action
	{
		$document = $this->getDocument();
		$action =
			(new Layout\Action\JsEvent('Document:Open'))
				->addActionParamInt('documentId', $this->getDocumentId())
				->addActionParamString('title', $document?->getTitle())
				->addActionParamString('createdAt', $document?->getCreateTime()->format(\DateTimeInterface::ATOM))
		;

		$pdfUrl = $this->getPdfUrl();
		if ($pdfUrl)
		{
			$action->addActionParamString('pdfUrl', (string)$pdfUrl);
		}

		return $action;
	}

	private function getDownloadUrl(): ?Uri
	{
		return $this->getDocument()?->getDownloadUrl();
	}

	private function getPdfUrl(): ?Uri
	{
		$documentData = $this->getDocument()?->getFile(false)->getData();

		return $documentData['pdfUrl'] ?? null;
	}

	private function getPrintUrl(): ?Uri
	{
		$documentData = $this->getDocument()?->getFile(false)->getData();

		return $documentData['printUrl'] ?? null;
	}

	private function getPublicUrl(): ?Uri
	{
		return $this->getDocument()?->getPublicUrl();
	}
}
