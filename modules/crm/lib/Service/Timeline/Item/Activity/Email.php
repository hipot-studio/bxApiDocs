<?php

namespace Bitrix\Crm\Service\Timeline\Item\Activity;

use Bitrix\Crm\Activity\Mail\CopilotThreadCollector;
use Bitrix\Crm\Activity\Mail\Message;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Operation\Scenario;
use Bitrix\Crm\Integration\AI\Operation\SummarizeCallTranscription;
use Bitrix\Crm\Service;
use Bitrix\Crm\Service\Timeline\Item\AIActivity;
use Bitrix\Crm\Service\Timeline\Item\AIActivityService;
use Bitrix\Crm\Service\Timeline\Layout\Action;
use Bitrix\Crm\Service\Timeline\Layout\Action\JsEvent;
use Bitrix\Crm\Service\Timeline\Layout\Action\Redirect;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ActionBar\ActionBarItem;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockFactory;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockWithTitle;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\LineOfTextBlocks;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Mail\ContactList;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Crm\Service\Timeline\Layout\Body\Logo;
use Bitrix\Crm\Service\Timeline\Layout\Common\Logo as CommonLogo;
use Bitrix\Crm\Service\Timeline\Layout\Footer\Button;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use CCrmActivityDirection;

class Email extends AIActivity
{
	private const TIMELINE_SHORT_LIMIT_LENGTH = 57;
	private const TIMELINE_LONG_LIMIT_LENGTH = 155;

	private bool $rootActivityIdResolved = false;
	private ?int $rootActivityIdCache = null;
	private ?AIActivityService $rootAnchoredAIService = null;
	private ?bool $isClosedLetter = null;

	/** @var array<string, int|null> */
	private static array $sharedRootActivityIdCache = [];

	final protected function getActivityTypeId(): string
	{
		return 'Email';
	}

	public function getIconCode(): string
	{
		return 'email';
	}

	public function getTitle(): string
	{
		$direction = (int)$this->getAssociatedEntityModel()->get('DIRECTION');

		switch ($direction)
		{
			case CCrmActivityDirection::Incoming:
				if ($this->isScheduled())
				{
					return Loc::getMessage('CRM_TIMELINE_TITLE_EMAIL_INCOMING');
				}
				else
				{
					return Loc::getMessage('CRM_TIMELINE_TITLE_EMAIL_INCOMING_DONE');
				}
			case CCrmActivityDirection::Outgoing:
				if ($this->isScheduled())
				{
					return Loc::getMessage('CRM_TIMELINE_TITLE_EMAIL_OUTGOING');
				}
				else
				{
					return Loc::getMessage('CRM_TIMELINE_TITLE_EMAIL_OUTGOING_DONE');
				}
		}

		return Loc::getMessage('CRM_TIMELINE_TITLE_EMAIL_UNKNOWN');
	}

	public function getLogo(): ?Logo
	{
		$direction = (int)$this->getAssociatedEntityModel()->get('DIRECTION');
		$logo = (new Logo(CommonLogo::EMAIL))->setInCircle();
		switch ($direction)
		{
			case CCrmActivityDirection::Incoming:
				if ($this->isScheduled())
				{
					return $logo->setAdditionalIconCode('mail-incoming');
				}

				return $logo->setAdditionalIconCode('done');
			case CCrmActivityDirection::Outgoing:
				return $logo->setAdditionalIconCode('arrow-outgoing');
		}
		return $logo;
	}

	/**
	 * Whether the letter is closed to the reader: a client (a contact, a company) is closed to him in a record the
	 * letter is bound to. Such a letter keeps its kind, its date and its direction; nothing of what it says, of whom
	 * it is from and to, nor a way to open it ({@see FormActivityConcealment::closedLetterIdsOf()}).
	 */
	private function isClosedLetter(): bool
	{
		$this->isClosedLetter ??= $this->isClientHidden(\CCrmOwnerType::Contact)
			|| $this->isClientHidden(\CCrmOwnerType::Company)
		;

		return $this->isClosedLetter;
	}

	protected function getHeader()
	{
		if ($this->isClosedLetter())
		{
			return [];
		}

		$activityId = $this->getAssociatedEntityModel()->get('ID');
		$userId = $this->getContext()->getUserId();

		static $associatedActivityId;
		static $associatedUserId;
		static $header;

		if (is_null($header) || $activityId !== $associatedActivityId || $userId !== $associatedUserId)
		{
			$associatedActivityId = $activityId;
			$associatedUserId = $userId;
			$header = Message::getHeader([
				'OWNER_TYPE_ID' => (int)$this->getAssociatedEntityModel()->get('OWNER_TYPE_ID'),
				'OWNER_ID' => (int)$this->getAssociatedEntityModel()->get('OWNER_ID'),
				'ID' => $this->getAssociatedEntityModel()->get('ID'),
				'SETTINGS' => $this->getAssociatedEntityModel()->get('SETTINGS'),
			], userId: $userId)->getData();
		}

		return $this->withoutHiddenClients(is_array($header) ? $header : []);
	}

	/**
	 * The addressees of the letter without the clients closed to the viewer: a contact or a company of the CRM
	 * goes with its name, its card and its address - the address tells the client apart as well as the name.
	 */
	private function withoutHiddenClients(array $header): array
	{
		foreach (['from', 'replyTo', 'to', 'cc', 'bcc', 'employeeEmails'] as $key)
		{
			foreach (is_array($header[$key] ?? null) ? $header[$key] : [] as $index => $contact)
			{
				if (
					is_array($contact)
					&& empty($contact['isUser'])
					&& (int)($contact['id'] ?? 0) > 0
					&& $this->isClientHidden((int)($contact['typeNameId'] ?? 0), (int)$contact['id'])
				)
				{
					$header[$key][$index] = [
						'name' => $this->getHiddenClientTitle(),
						'email' => '',
						'isUser' => false,
						'id' => 0,
						'typeNameId' => 0,
						'senderName' => '',
						'isHidden' => true,
					];
				}
			}
		}

		return $header;
	}

	private function buildContactBlock($contact): ?LineOfTextBlocks
	{
		$name = $contact['name'];
		$email = $contact['email'];
		$isUser = $contact['isUser'];
		$id = (int)$contact['id'];
		$typeNameId = $contact['typeNameId'];

		$url = null;
		if ($isUser)
		{
			if ($id !== 0)
			{
				$url = new Uri("/company/personal/user/" . $id . "/");
			}
		}
		elseif (empty($contact['isHidden']))
		{
			$url = new Uri(Service\Container::getInstance()->getRouter()->getItemDetailUrl(
				$typeNameId,
				$id));
		}

		$lineOfTextBlock = new LineOfTextBlocks();

		if ($name)
		{
			$textOrLink = ContentBlockFactory::createTextOrLink($name, $url ? new Redirect($url) : null);
			$textOrLink->setFontWeight(Text::FONT_WEIGHT_NORMAL);
			if (!$url)
			{
				$textOrLink->setColor(ContentBlock\Text::COLOR_BASE_70);
			}
			$textOrLink->setFontSize(Text::FONT_SIZE_SM);

			$lineOfTextBlock->addContentBlock('name', $textOrLink);
		}
		if (!empty($contact['isHidden']))
		{
			return $lineOfTextBlock;
		}

		return $lineOfTextBlock->addContentBlock('email',
				(new Text())->setValue($email)
					->setColor(ContentBlock\Text::COLOR_BASE_70)
					->setFontWeight(Text::FONT_WEIGHT_NORMAL)
					->setFontSize(Text::FONT_SIZE_SM));
	}

	private function buildContactsBlock($title, $contactsListData, $withWrapper = true): ?ContentBlock
	{
		$contactList = new ContactList();

		// @todo To write a list of contacts for the web version, to lead to a single set of parameters
		$contactList->setContactList($contactsListData);
		$contactList->setTitle($title);

		foreach ($contactsListData as $contact)
		{
			$contactList->addListItem($this->buildContactBlock($contact));
		}

		if ($withWrapper)
		{
			return ((new ContentBlockWithTitle())->setInline()->setWordWrap()->setTitle($title)
				->setContentBlock($contactList));
		}
		else
		{
			return $contactList;
		}
	}

	private function buildRecipientBlock($withWrapper = true): ?ContentBlock
	{
		$header = $this->getHeader() ?? [];

		if (empty($header['to']))
		{
			return null;
		}

		return $this->buildContactsBlock(Loc::getMessage("CRM_TIMELINE_BLOCK_EMAIL_TITLE_RECIPIENT"), $header['to'], $withWrapper);
	}

	private function buildSenderBlock($withWrapper = true): ?ContentBlock
	{
		$header = $this->getHeader() ?? [];
		if (empty($header['from']))
		{
			return null;
		}

		$direction = (int)$this->getAssociatedEntityModel()->get('DIRECTION');
		if (
			$direction === CCrmActivityDirection::Outgoing
			&& count($header['from']) === 1
			&& $header['from'][0]['senderName'])
		{
			$header['from'][0]['name'] = $header['from'][0]['senderName'];
		}

		return $this->buildContactsBlock(Loc::getMessage("CRM_TIMELINE_BLOCK_EMAIL_TITLE_SENDER"), $header['from'], $withWrapper);
	}

	private function buildSubjectBlock(): ?ContentBlock
	{
		$subject = $this->isClosedLetter() ? '' : (string)$this->getAssociatedEntityModel()->get('SUBJECT');
		if (empty($subject))
		{
			return null;
		}

		$subject = ContentBlockFactory::createTextOrLink($subject, $this->getTitleAction());
		return (new ContentBlockWithTitle())
			->setTitle(Loc::getMessage("CRM_TIMELINE_BLOCK_EMAIL_TITLE_THEME"))
			->setContentBlock($subject)
			->setInline();
	}

	public function getContentBlocks(): array
	{
		if ($this->isClosedLetter())
		{
			return [
				'closedLetter' => (new Text())
					->setValue(Loc::getMessage('CRM_TIMELINE_BLOCK_EMAIL_CLOSED'))
					->setColor(Text::COLOR_BASE_70)
					->setFontSize(Text::FONT_SIZE_SM),
			];
		}

		$result = [];

		$subjectBlock = $this->buildSubjectBlock();
		if (isset($subjectBlock))
		{
			$result['subject'] = $subjectBlock;
		}

		// @todo To write a list of contacts for the web version, to lead to a single set of parameters
		$recipientBlock = $this->buildRecipientBlock();
		if (isset($recipientBlock))
		{
			$result['recipient'] = $recipientBlock->setScopeWeb();
		}

		$recipientBlock = $this->buildRecipientBlock(false);
		if (isset($recipientBlock))
		{
			$result['recipientMob'] = $recipientBlock->setScopeMobile();
		}

		$senderBlock = $this->buildSenderBlock();
		if (isset($senderBlock))
		{
			$result['sender'] = $senderBlock->setScopeWeb();
		}

		$senderBlock = $this->buildSenderBlock(false);
		if (isset($senderBlock))
		{
			$result['senderMob'] = $senderBlock->setScopeMobile();
		}

		$shortBodyBlock = $this->buildShortBodyBlock();
		if (isset($shortBodyBlock))
		{
			$result['shortBody'] = $shortBodyBlock;
		}

		$actionBarBlock = $this->isClosedLetter() ? null : $this->buildAiActionBar();
		if ($actionBarBlock?->isFilled())
		{
			$result['aiActionBar'] = $actionBarBlock->setScopeWeb();
		}

		return $result;
	}

	public function getTitleAction(): ?Action
	{
		if ($this->isClosedLetter())
		{
			return null;
		}

		return ((new JsEvent('Email::OpenMessage'))->addActionParamInt('threadId',
			$this->getActivityId())->addActionParamString('componentTitle',
			Loc::getMessage('CRM_TIMELINE_EMAIL_MESSAGE_COMPONENT_TITLE')));
	}

	protected function getScenarios(): array
	{
		if ($this->isAIScope() && $this->getAIService()->isFieldsFillingWrong())
		{
			return [
				Scenario::CONFIRM_FIELDS_SCENARIO,
				Scenario::SUMMARIZE_SCENARIO,
				Scenario::ANALYZE_COMMUNICATION_SCENARIO,
				Scenario::FULL_SCENARIO,
			];
		}

		return [
			Scenario::SUMMARIZE_SCENARIO,
			Scenario::FILL_FIELDS_SCENARIO,
			Scenario::ANALYZE_COMMUNICATION_SCENARIO,
			Scenario::FULL_SCENARIO,
		];
	}

	protected function canShowAIActions(): bool
	{
		return !$this->isClosedLetter();
	}

	protected function createViewCopilotSummaryItem(array $list): ?ActionBarItem
	{
		$activityId = $this->getRootActivityIdForActions();
		$isAiReportDrawerEnabled = $this->isAiReportDrawerEnabled();
		if ($isAiReportDrawerEnabled)
		{
			$barItemAction = (new JsEvent('Email::ShowCopilotSummaryDrawer'))
				->addActionParamInt('activityId', $activityId)
				->addActionParamInt('ownerTypeId', $this->getContext()->getEntityTypeId())
				->addActionParamInt('ownerId', $this->getContext()->getEntityId())
				->addActionParamInt('jobId', null)
			;
		}
		else
		{
			$languageTitle = $this
				->getAIService()
				->withSummarizeActivityId($this->getSummarizeActivityId())
				->getAILanguage(SummarizeCallTranscription::TYPE_ID)
			;
			$barItemAction = (new JsEvent('Email::ShowCopilotSummary'))
				->addActionParamInt('activityId', $activityId)
				->addActionParamInt('ownerTypeId', $this->getContext()->getEntityTypeId())
				->addActionParamInt('ownerId', $this->getContext()->getEntityId())
				->addActionParamString('languageTitle', $languageTitle)
				->addActionParamArray('summarizeTranscriptionList', $list)
			;
		}
		$barItem = (new ActionBarItem())
			->setSize(ActionBarItem::SIZE_SM)
			->setDesign(ActionBarItem::DESIGN_AI)
			->setAction($barItemAction)
			->setText(
				Loc::getMessage(
					'CRM_TIMELINE_BLOCK_EMAIL_ACTION_BAR_COPILOT_SUMMARY',
					['#COPILOT_NAME#' => AIManager::getCopilotName()]
				)
			)
		;
		if (!$isAiReportDrawerEnabled && count($list) > 1)
		{
			$barItem->setIsDropdown(true);
		}

		return $barItem;
	}

	protected function isAiReportDrawerEnabled(): bool
	{
		return AIManager::isCallScoringV2Enabled();
	}

	protected function getAIService(): AIActivityService
	{
		if ($this->rootAnchoredAIService === null)
		{
			$service = parent::getAIService()->withEmailScope();
			if ($service->isAIScope())
			{
				$rootId = $this->resolveRootActivityId();
				$service = $service
					->withSummarizeActivityId($rootId)
					->withResultActivityId($rootId)
				;
			}

			$this->rootAnchoredAIService = $service;
		}

		return $this->rootAnchoredAIService;
	}

	protected function getSummarizeActivityId(): int
	{
		return $this->resolveRootActivityId();
	}

	protected function getRootActivityIdForActions(): int
	{
		return $this->resolveRootActivityId();
	}

	public function getButtons(): array
	{
		if ($this->isScheduled())
		{
			$type = Button::TYPE_PRIMARY;
		}
		else
		{
			$type = Button::TYPE_SECONDARY;
		}

		if ($this->isClosedLetter())
		{
			return ['scheduleButton' => $this->getScheduleButton('Email::Schedule')];
		}

		return array_merge(
			[
				'openButton' => (new Button(Loc::getMessage('CRM_TIMELINE_BUTTON_EMAIL_OPEN'), $type))->setAction(($this->getTitleAction())),
				'scheduleButton' => $this->getScheduleButton('Email::Schedule'),
			],
			$this->getAIButtons(),
		);
	}

	public function getMenuItems(): array
	{
		$items = parent::getMenuItems();
		if ($this->isClosedLetter())
		{
			unset($items['edit'], $items['view']);
		}

		if (isset($items['edit']))
		{
			$items['edit']->setScopeWeb();
		}
		if (isset($items['view']))
		{
			$items['view']->setScopeWeb();
		}

		return array_merge($items, $this->getAIMenuItems());
	}

	public function getTags(): ?array
	{
		$tags = [];

		return $this->isClosedLetter() ? $tags : array_merge($tags, $this->getAITags());
	}

	protected function getDeleteConfirmationText(): string
	{
		$title = $this->isClosedLetter() ? '' : ($this->getAssociatedEntityModel()->get('SUBJECT') ?? '');

		return Loc::getMessage('CRM_TIMELINE_INCOMING_EMAIL_DELETION_CONFIRM', ['#TITLE#' => $title]);
	}

	protected function canMoveTo(): bool
	{
		return true;
	}

	private function getBody()
	{
		if ($this->isClosedLetter())
		{
			return ['HTML' => ''];
		}

		return Message::getMessageBody(
			$this->getAssociatedEntityModel()->get('ID'),
			$this->getContext()->getUserId(),
		)->getData();
	}

	private function buildShortBodyBlock(): ?ContentBlock
	{
		$body = $this->getBody();
		$height = ContentBlock\EditableDescription::HEIGHT_SHORT;
		$sanitizer = new \CBXSanitizer();
		$sanitizer->AddTags(['b' => [],]);

		$sanitizer->setDelTagsWithContent(['blockquote', 'style']);
		$sanitizedBody = $sanitizer->SanitizeHtml($body['HTML']);
		$sanitizedBody = strip_tags($sanitizedBody);

		$sanitizedBody = htmlspecialchars_decode($sanitizedBody, ENT_QUOTES);
		$sanitizedBody = trim(preg_replace('/(?:\r\n\s*)+/', '\r\n', $sanitizedBody));

		$sanitizedBody = $this->extractImageAboutReading($sanitizedBody);

		if (mb_strlen($sanitizedBody) === 0)
		{
			return null;
		}

		$messageExploded = explode('\r\n', $sanitizedBody);
		$hasManyLines = count($messageExploded) > 1;

		if (!$hasManyLines)
		{
			$messageExploded = explode("\n", $sanitizedBody);
			$hasManyLines = count($messageExploded) > 1;
		}

		if ($hasManyLines)
		{
			$height = ContentBlock\EditableDescription::HEIGHT_LONG;
			$sanitizedBody = '';
			foreach ($messageExploded as $item)
			{
				$item = trim($item);
				if (empty($item))
				{
					continue;
				}

				if (mb_strlen($sanitizedBody) > self::TIMELINE_LONG_LIMIT_LENGTH)
				{
					$sanitizedBody = mb_substr($sanitizedBody, 0, self::TIMELINE_LONG_LIMIT_LENGTH);
					$sanitizedBody = $this->handlePunctuation($sanitizedBody);
					$sanitizedBody .= '...';
					break;
				}

				$sanitizedBody .= $this->handlePunctuation($item) . PHP_EOL;
			}
		}
		elseif (mb_strlen($sanitizedBody) > self::TIMELINE_SHORT_LIMIT_LENGTH)
		{
			$height = ContentBlock\EditableDescription::HEIGHT_LONG;
			if (mb_strlen($sanitizedBody) > self::TIMELINE_LONG_LIMIT_LENGTH)
			{
				$sanitizedBody = $this->handlePunctuation($sanitizedBody);
				$sanitizedBody = mb_substr($sanitizedBody, 0, self::TIMELINE_LONG_LIMIT_LENGTH);
				if (mb_strlen($sanitizedBody) >= self::TIMELINE_LONG_LIMIT_LENGTH)
				{
					$sanitizedBody .= '...';
				}
			}
		}

		return (new ContentBlock\EditableDescription())
			->setText($sanitizedBody)
			->setEditable(false)
			->setHeight($height)
		;
	}

	private function extractImageAboutReading(string $sanitizedBody): string
	{
		return (string)preg_replace('/\[.*\/pub\/mail\/read\.php.*\]/i','', $sanitizedBody);
	}

	public function handlePunctuation(string $item): string
	{
		$result = trim(str_replace(['.', '!', '?', '&nbsp;', "\t"], ['. ', '! ', '? ', '', ' '], $item));

		return (string)preg_replace("/\h{2,}/u", " ", $result) ?? '';
	}

	private function resolveRootActivityId(): int
	{
		if ($this->rootActivityIdResolved)
		{
			return $this->rootActivityIdCache ?? $this->getActivityId();
		}

		$this->rootActivityIdResolved = true;

		$activityId = $this->getActivityId();
		$threadId = (int)($this->getAssociatedEntityModel()?->get('THREAD_ID') ?? 0);
		if ($threadId <= 0)
		{
			return $activityId;
		}

		$ownerTypeId = $this->getContext()->getEntityTypeId();
		$ownerId = $this->getContext()->getEntityId();
		$cacheKey = $threadId . '-' . $ownerTypeId . '-' . $ownerId;
		if (array_key_exists($cacheKey, self::$sharedRootActivityIdCache))
		{
			$this->rootActivityIdCache = self::$sharedRootActivityIdCache[$cacheKey];

			return $this->rootActivityIdCache ?? $activityId;
		}

		$rootRow = CopilotThreadCollector::findEntityLocalRoot($threadId, $ownerTypeId, $ownerId);

		$this->rootActivityIdCache = $rootRow !== null ? (int)$rootRow['ID'] : null;
		self::$sharedRootActivityIdCache[$cacheKey] = $this->rootActivityIdCache;

		return $this->rootActivityIdCache ?? $activityId;
	}
}
