<?php

namespace Bitrix\Crm\Service\Timeline\Item\Activity;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Context;
use Bitrix\Crm\Service\Timeline\Item\Activity;
use Bitrix\Crm\Service\Timeline\Item\Model;
use Bitrix\Crm\Service\Timeline\Layout\Action\JsEvent;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ActionBar\ActionBar;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ActionBar\ActionBarItem;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockFactory;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Date;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\GroupBlocks;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\LineOfTextBlocks;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\SyncGuestLink;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Crm\Service\Timeline\Layout\Body\Logo;
use Bitrix\Crm\Service\Timeline\Layout\Common;
use Bitrix\Crm\Service\Timeline\Layout\Footer\Button;
use Bitrix\Crm\Service\Timeline\Layout\Menu\MenuItem;
use Bitrix\Crm\V2\Internal\Integration\Call\SyncChatGateway;
use Bitrix\Crm\V2\Internal\Integration\Im\SyncChatAccess;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Type\DateTime;
use Bitrix\Ui\Public\Enum\IconSet\Outline;

Container::getInstance()->getLocalization()->loadMessages();

final class Sync extends Activity
{
	private SyncChatAccess $chatAccess;
	private SyncChatGateway $callGateway;
	private ?bool $isGuestLinkAvailable = null;

	public function __construct(
		Context $context,
		Model $model,
		?SyncChatAccess $chatAccess = null,
		?SyncChatGateway $callGateway = null,
	)
	{
		$this->chatAccess = $chatAccess ?? new SyncChatAccess();
		$this->callGateway = $callGateway ?? new SyncChatGateway();
		parent::__construct($context, $model);
	}

	protected function getActivityTypeId(): string
	{
		return 'Sync';
	}

	public function getIconCode(): ?string
	{
		return $this->isScheduled()
			? Common\Icon::CALL
			: Common\Icon::CALL_COMPLETED
		;
	}

	public function getLogo(): ?Logo
	{
		return Common\Logo::getInstance(Common\Logo::CALL_DEFAULT)->createLogo();
	}

	public function getTitle(): string
	{
		return (string)Loc::getMessage(
			$this->isScheduled()
				? 'CRM_TIMELINE_ITEM_SYNC_TITLE_SCHEDULED'
				: 'CRM_TIMELINE_ITEM_SYNC_TITLE_COMPLETED'
		);
	}

	public function getContentBlocks(): array
	{
		$result = [];
		$group = new GroupBlocks();

		$subject = (string)($this->getAssociatedEntityModel()?->get('SUBJECT') ?? '');
		if ($subject !== '')
		{
			$group->addBlock('subject', $this->buildSubjectBlock($subject));
			$result['subject'] = ContentBlockFactory::createTitle($subject)->setScopeMobile();
		}

		$callsState = $this->buildCallsStateBlock();
		if ($callsState !== null)
		{
			$group->addBlock('callsState', $callsState);
		}

		if ($this->isGuestLinkAvailable())
		{
			$group->addBlock('guestLink', $this->buildGuestLinkBlock());
		}

		if ($group->isFilled())
		{
			$result['syncGroupOfBlocks'] = $group->setScopeWeb();
		}

		$callsActionBar = $this->buildCallsActionBar();
		if ($callsActionBar !== null)
		{
			$result['callsActionBar'] = $callsActionBar;
		}

		return $result;
	}

	public function getButtons(): array
	{
		$buttons = parent::getButtons() ?? [];

		$chatId = $this->getChatId();
		if ($chatId > 0 && $this->chatAccess->canOpen($chatId, $this->getContext()->getUserId()))
		{
			$invitePeriod = $this->isScheduled() ? $this->callGateway->getSyncCallInvitePeriod() : null;
			if ($invitePeriod !== null)
			{
				$buttons['startCall'] = (new Button(
					(string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_BUTTON_START_CALL'),
					Button::TYPE_PRIMARY,
				))
					->setAction(
						(new JsEvent('Activity:Sync:StartCall'))
							->addActionParamString('dialogId', $this->getDialogId($chatId))
							->addActionParamInt('invitePeriod', $invitePeriod)
					)
					->setScopeWeb()
				;
			}

			$buttons['openChat'] = (new Button(
				(string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_BUTTON_OPEN'),
				$this->isScheduled() && $invitePeriod === null ? Button::TYPE_PRIMARY : Button::TYPE_SECONDARY,
			))
				->setAction(
					(new JsEvent('Activity:Sync:OpenChat'))
						->addActionParamString('dialogId', $this->getDialogId($chatId))
				)
				->setScopeWeb()
			;
		}

		return $buttons;
	}

	public function getMenuItems(): array
	{
		$menuItems = parent::getMenuItems();
		unset($menuItems['view'], $menuItems['edit']);

		if ($this->isGuestLinkAvailable())
		{
			$menuItems['copyGuestLink'] = (new MenuItem(
				(string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_MENU_COPY_GUEST_LINK'),
			))
				->setIcon(Outline::COPY)
				->setAction(
					(new JsEvent('Activity:Sync:CopyGuestLink'))
						->addActionParamInt('activityId', $this->getActivityId())
				)
				->setSort(100)
				->setScopeWeb()
			;
		}

		return $menuItems;
	}

	protected function getDeleteConfirmationText(): string
	{
		return (string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_DELETE_CONFIRM');
	}

	private function buildCallsStateBlock(): ?ContentBlock
	{
		$state = $this->getCallsState();
		if ($state === null)
		{
			return null;
		}

		if ($state['finishedCount'] <= 0)
		{
			return (new Text())
				->setValue((string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_CALLS_NONE'))
				->setColor(Text::COLOR_BASE_70)
			;
		}

		if ($state['lastFinishedAt'] === null)
		{
			return null;
		}

		// The date stays a block of its own: the client renders it in the time zone of the viewer.
		return ContentBlockFactory::createLineOfTextFromTemplate(
			(string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_CALLS_STATE', ['#COUNT#' => $state['finishedCount']]),
			[
				'#DATE#' => (new Date())->setDate(DateTime::createFromTimestamp($state['lastFinishedAt'])),
			],
		)
			->setTextColor(Text::COLOR_BASE_70)
		;
	}

	private function buildSubjectBlock(string $subject): LineOfTextBlocks
	{
		// Plain text of the size of the description of a Zoom card, not a title: the subject keeps
		// the primary color and stands out of the grey rest of the phrase.
		$subjectBlock = (new Text())->setValue($subject);
		$line = ContentBlockFactory::createLineOfTextFromTemplate(
			(string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_CREATED'),
			['#SUBJECT#' => $subjectBlock],
		);
		foreach ($line->getContentBlocks() as $block)
		{
			if ($block instanceof Text)
			{
				$block->setFontSize(Text::FONT_SIZE_MD);
				$block->setColor($block === $subjectBlock ? null : Text::COLOR_BASE_70);
			}
		}

		return $line;
	}

	private function getCallsState(): ?array
	{
		$settings = $this->getAssociatedEntityModel()?->get('SETTINGS');
		$state = is_array($settings) ? ($settings['SYNC_CALLS'] ?? null) : null;
		if (!is_array($state))
		{
			// An activity created before the state was kept: nothing is known about its calls.
			return null;
		}

		$lastFinishedAt = (int)($state['LAST_FINISHED_AT'] ?? 0);

		return [
			'finishedCount' => (int)($state['FINISHED_COUNT'] ?? 0),
			'lastFinishedAt' => $lastFinishedAt > 0 ? $lastFinishedAt : null,
		];
	}

	private function buildCallsActionBar(): ?ContentBlock
	{
		$chatId = $this->getChatId();
		if ($chatId <= 0 || !ModuleManager::isModuleInstalled('call'))
		{
			return null;
		}

		$callsState = $this->getCallsState();
		if ($callsState !== null && $callsState['finishedCount'] <= 0)
		{
			return null;
		}

		$showCallsItem = (new ActionBarItem())
			->setSize(ActionBarItem::SIZE_SM)
			->setDesign(ActionBarItem::DESIGN_OUTLINE_ACCENT)
			->setIsRounded(true)
			->setIsDropdown(true)
			->setText((string)Loc::getMessage('CRM_TIMELINE_ITEM_SYNC_ACTION_BAR_CALLS'))
			->setAction(
				(new JsEvent('Activity:Sync:ShowCalls'))
					->addActionParamInt('activityId', $this->getActivityId())
					->addActionParamString('dialogId', $this->getDialogId($chatId))
			)
		;

		return (new ActionBar())
			->addItem('showCalls', $showCallsItem)
			->setScopeWeb()
		;
	}

	/**
	 * Only the author of a scheduled activity is offered the guest link. The card never issues the link:
	 * crm.activity.sync.getGuestLink rechecks the author, the activity and the chat when it is asked for.
	 */
	private function isGuestLinkAvailable(): bool
	{
		if ($this->isGuestLinkAvailable === null)
		{
			$userId = $this->getContext()->getUserId();

			$this->isGuestLinkAvailable =
				$this->isScheduled()
				&& $this->getContext()->getType() !== Context::MOBILE
				&& $userId > 0
				&& $this->getChatId() > 0
				&& Loader::includeModule('im')
				&& Features::isChatWithGuestsAvailable($userId)
				&& $this->getActivityAuthorId() === $userId
			;
		}

		return $this->isGuestLinkAvailable;
	}

	private function buildGuestLinkBlock(): SyncGuestLink
	{
		$texts = [
			'title' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_TITLE',
			'getLinkText' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_GET',
			'expiresAtTemplate' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_EXPIRES',
			'expiresTodayTemplate' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_EXPIRES_TODAY',
			'expiresTomorrowTemplate' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_EXPIRES_TOMORROW',
			'expiredText' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_EXPIRED',
			'copyAriaLabel' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_COPY_ARIA',
			'copyErrorText' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_COPY_ERROR',
			'copiedTemplate' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_COPIED',
			'copiedTodayTemplate' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_COPIED_TODAY',
			'copiedTomorrowTemplate' => 'CRM_TIMELINE_ITEM_SYNC_GUEST_LINK_COPIED_TOMORROW',
		];

		return new SyncGuestLink(
			$this->getActivityId(),
			array_map(static fn(string $code): string => (string)Loc::getMessage($code), $texts),
		);
	}

	private function getActivityAuthorId(): int
	{
		return (int)($this->getAssociatedEntityModel()?->get('AUTHOR_ID') ?? 0);
	}

	private function getChatId(): int
	{
		return (int)($this->getAssociatedEntityModel()?->get('ASSOCIATED_ENTITY_ID') ?? 0);
	}

	private function getDialogId(int $chatId): string
	{
		return "chat{$chatId}";
	}
}
