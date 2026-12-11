<?php

namespace Bitrix\Crm\Service\Timeline\Item\Mixin;

use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;
use Bitrix\Main\Localization\Loc;
use Bitrix\Crm\Activity\Mail\Message;
use Bitrix\Crm\Service\Timeline\Layout\Action;
use Bitrix\Crm\Service\Timeline\Layout\Action\JsEvent;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Link;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\LineOfTextBlocks;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockFactory;

trait MailMessage
{
	/**
	 * Whether the letter of the entry is closed to the reader: a client (a contact, a company) is closed to him in a
	 * record the entry is bound to. The entry stays; the subject of the letter and the way to open it do not.
	 */
	private function isLetterClosed(): bool
	{
		return $this->isClientHidden(\CCrmOwnerType::Contact) || $this->isClientHidden(\CCrmOwnerType::Company);
	}

	public function getOpenMessageAction(int $activityId): ?Action
	{
		if ($this->isLetterClosed())
		{
			return null;
		}

		return (new JsEvent('Email::OpenMessage'))
			->addActionParamInt('threadId', $activityId)
			->addActionParamString('componentTitle', Loc::getMessage('CRM_TIMELINE_MAIL_MESSAGE_COMPONENT_TITLE'))
		;
	}

	public function getSubjectContentBlock(int $activityId): ?ContentBlock
	{
		if ($this->isLetterClosed())
		{
			return null;
		}

		$messageSubject = Message::getSubjectById($activityId);
		$subjectLink = ContentBlockFactory::createTextOrLink($messageSubject, $this->getOpenMessageAction($activityId));

		$titleTheme = new Text();
		$titleTheme
			->setValue(Loc::getMessage('CRM_TIMELINE_MAIL_MESSAGE_COMPONENT_SUBJECT_BLOCK'))
			->setColor(Text::COLOR_BASE_70)
		;

		$subjectLink
			->setFontWeight(Text::FONT_WEIGHT_NORMAL)
			->setColor(ContentBlock\Text::COLOR_BASE_70)
			->setFontSize(Text::FONT_SIZE_SM)
		;

		return (new LineOfTextBlocks())
			->addContentBlock('titile-subject', $titleTheme)
			->addContentBlock('subject', $subjectLink)
		;
	}
}