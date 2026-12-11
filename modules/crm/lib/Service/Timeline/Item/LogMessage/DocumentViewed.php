<?php

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Item\LogMessage;
use Bitrix\Crm\Service\Timeline\Item\Mixin;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Link;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Crm\Service\Timeline\Layout\Common\Icon;
use Bitrix\Main\Localization\Loc;

Container::getInstance()->getLocalization()->loadMessages();

final class DocumentViewed extends LogMessage
{
	use Mixin\Document;

	public function getType(): string
	{
		return 'DocumentViewed';
	}

	public function getTitle(): ?string
	{
		return Loc::getMessage('CRM_TIMELINE_DOCUMENT_VIEWED_TITLE');
	}

	public function getIconCode(): ?string
	{
		return Icon::VIEW;
	}

	public function getContentBlocks(): ?array
	{
		$blocks = [];

		$title = $this->getDocument()?->getTitle() ?: Loc::getMessage('CRM_COMMON_EMPTY_VALUE');
		$blocks['title'] = $this->isClosedDocument()
			? (new Text())->setValue($title)
			: (new Link())->setValue($title)->setAction($this->getOpenDocumentAction())
		;

		return $blocks;
	}
}
