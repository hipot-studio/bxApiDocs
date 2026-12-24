<?php

declare(strict_types=1);

namespace Bitrix\Mail\Controller;

use Bitrix\Intranet;
use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\Label\LabelsFeature;
use Bitrix\Mail\Helper\LicenseManager;
use Bitrix\Mail\Helper\MailAccess;
use Bitrix\Mail\Helper\MailboxAccess;
use Bitrix\Mail\Helper\MessageFolder;
use Bitrix\Mail\Internal\Service\Message\Conversation\ConversationListCursor;
use Bitrix\Mail\Internal\Service\MessageList\ConversationItemsSource;
use Bitrix\Mail\Internal\Service\MessageList\FilterSnapshot;
use Bitrix\Mail\Internal\Service\MessageList\MessageListService;
use Bitrix\Mail\Internal\Service\MessageList\ScreenContext;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationItemsService;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationPlacementStateService;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationSettingsService;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationSettings;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Request;
use Bitrix\Main\Result;

/**
 * Pages of the mail list after the first one, which the screen renders itself.
 *
 * Nothing about access arrives with the request: the mailbox is looked up among the ones the user
 * actually has, the plan is asked again, and the row address templates are module defaults.
 */
final class MessageList extends Controller
{
	public const ERROR_ACCESS_DENIED = 'MAILBOX_ACCESS_DENIED';
	public const ERROR_SYNC_UNAVAILABLE = 'MAILBOX_SYNC_UNAVAILABLE';
	public const ERROR_DRAFTS_UNAVAILABLE = 'INTERNAL_DRAFTS_UNAVAILABLE';
	public const ERROR_GRID_UNAVAILABLE = 'MESSAGE_GRID_UNAVAILABLE';
	public const ERROR_INVALID_SCREEN = 'INVALID_SCREEN';
	public const ERROR_PAGE_OUT_OF_RANGE = MessageListService::ERROR_PAGE_OUT_OF_RANGE;

	private const CONVERSATION_ITEMS_ERRORS = [
		ConversationPlacementStateService::ERROR_INVALID_PLACEMENTS
			=> ConversationPlacementStateService::ERROR_INVALID_PLACEMENTS,
		ConversationItemsService::ERROR_ACCESS_DENIED => self::ERROR_ACCESS_DENIED,
		ConversationItemsService::ERROR_MAILBOX_UNAVAILABLE => self::ERROR_ACCESS_DENIED,
		ConversationItemsService::ERROR_CONVERSATION_NOT_FOUND
			=> ConversationItemsService::ERROR_CONVERSATION_NOT_FOUND,
		ConversationItemsService::ERROR_STALE_CONVERSATION
			=> ConversationItemsService::ERROR_STALE_CONVERSATION,
		ConversationItemsService::ERROR_INVALID_CURSOR => ConversationItemsService::ERROR_INVALID_CURSOR,
		ConversationItemsService::ERROR_INVALID_DEPTH => ConversationItemsService::ERROR_INVALID_DEPTH,
	];

	public function __construct(
		?Request $request = null,
		private readonly MessageListService $service = new MessageListService(),
		private readonly ConversationItemsSource $conversationItems = new ConversationItemsSource(),
	)
	{
		parent::__construct($request);
	}

	protected function getDefaultPreFilters(): array
	{
		$filters = [
			new ActionFilter\ContentType([
				ActionFilter\ContentType::JSON,
				'application/x-www-form-urlencoded',
			]),
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
		];

		if (Loader::includeModule('intranet'))
		{
			$filters[] = new Intranet\ActionFilter\IntranetUser();
		}

		return $filters;
	}

	/**
	 * @param string|null $cursor Opaque cursor of the previous page, if the caller is continuing it.
	 */
	public function getPageAction(
		string $gridId,
		string $filterId,
		int $mailboxId,
		int $page = 1,
		?string $virtual = null,
		?string $listSection = null,
		?string $cursor = null,
		?string $filterSnapshot = null,
	): ?array
	{
		if (!$this->hasScreenIdentifiers($gridId, $filterId))
		{
			return null;
		}

		$conversations = $this->readConversationSettings();
		$cursor = $this->readCursor($cursor);
		$mayBeGroupedContinuation = $cursor !== null && (
			$conversations->isGroupingActive()
			|| ($page > $this->service->getMaxPage() && ConversationListCursor::isListCursor($cursor))
		);

		if ((!$mayBeGroupedContinuation && !$this->isPageWithinReach($page)) || !$this->isGridAvailable())
		{
			return null;
		}

		$mailboxes = MailboxTable::getUserMailboxes($this->getUserId());
		$mailbox = $this->resolveMailbox($mailboxes, $mailboxId);
		if ($mailbox === null)
		{
			return null;
		}

		$isAllMailMode = $virtual === MessageFolder::VIRTUAL_ALL_MESSAGES;
		if (!$this->isFetchingAvailable($mailbox, $isAllMailMode ? $mailboxes : []))
		{
			return null;
		}

		$savedFilter = $filterSnapshot === null ? null : FilterSnapshot::decode($filterSnapshot, $isAllMailMode);
		if ($filterSnapshot !== null && $savedFilter === null)
		{
			$this->deny(self::ERROR_INVALID_SCREEN, 'Invalid mail filter snapshot.');

			return null;
		}

		$listPage = $this->respond($this->service->getPage(new ScreenContext(
			userId: $this->getUserId(),
			mailboxId: (int)$mailbox['ID'],
			gridId: $gridId,
			filterId: $filterId,
			mailboxEmail: (string)($mailbox['EMAIL'] ?? ''),
			page: $page,
			mailboxIds: array_map('intval', array_keys($mailboxes)),
			isAllMailMode: $isAllMailMode,
			listSection: $listSection,
			listImprovementsEnabled: Feature::isMailListImprovementsAvailable(),
			savedFilter: $savedFilter,
			labelsEnabled: LabelsFeature::isEnabled(),
			crmActivityPermission: MailboxAccess::hasCurrentUserAccessToViewMailboxIntegrationCrm(),
			conversationsAvailable: $conversations->featureAvailable,
			conversationsEnabled: $conversations->enabled,
			mailboxEmails: self::readMailboxEmails($mailboxes),
			messageDeleteAllowed: MailAccess::hasUserAccessToMessageDeletion($this->getUserId()),
			pageCursor: $cursor,
		)));

		return $this->reportConversations($listPage, $conversations);
	}

	/**
	 * @return array<int, string>
	 */
	private static function readMailboxEmails(array $mailboxes): array
	{
		return array_map(static fn(array $mailbox): string => (string)($mailbox['EMAIL'] ?? ''), $mailboxes);
	}

	/**
	 * @param string $conversationId Identifier of the row of the grid, `c:{id}`
	 * @param string|null $cursor Opaque cursor of the previous portion of this very expansion
	 */
	public function getConversationItemsAction(
		string $gridId,
		string $filterId,
		int $mailboxId,
		string $conversationId,
		?string $virtual = null,
		?string $listSection = null,
		?string $cursor = null,
		?int $depth = null,
		?string $filterSnapshot = null,
	): ?array
	{
		$context = $this->readConversationScreen(
			$gridId, $filterId, $mailboxId, $virtual, $listSection, filterSnapshot: $filterSnapshot,
		);
		if ($context === null)
		{
			return null;
		}

		$result = $this->conversationItems->getPage(
			$context,
			$conversationId,
			$this->readCursor($cursor),
			$depth,
		);

		if (!$result->isSuccess())
		{
			$this->denyConversationItems($result);

			return null;
		}

		return $result->getData();
	}

	public function getConversationItemStatesAction(
		string $gridId,
		string $filterId,
		int $mailboxId,
		string $conversationId,
		array $placements = [],
		?string $virtual = null,
		?string $listSection = null,
		?string $filterSnapshot = null,
	): ?array
	{
		$context = $this->readConversationScreen(
			$gridId,
			$filterId,
			$mailboxId,
			$virtual,
			$listSection,
			withRowRights: false,
			filterSnapshot: $filterSnapshot,
		);
		if ($context === null)
		{
			return null;
		}

		$result = $this->conversationItems->getStates(
			$context,
			$conversationId,
			$placements,
		);

		if (!$result->isSuccess())
		{
			$this->denyConversationItems($result);

			return null;
		}

		return $result->getData();
	}

	private function readConversationScreen(
		string $gridId,
		string $filterId,
		int $mailboxId,
		?string $virtual,
		?string $listSection,
		bool $withRowRights = true,
		?string $filterSnapshot = null,
	): ?ScreenContext
	{
		if (!$this->hasScreenIdentifiers($gridId, $filterId) || !$this->isGridAvailable())
		{
			return null;
		}

		$mailboxes = MailboxTable::getUserMailboxes($this->getUserId());
		$mailbox = $this->resolveMailbox($mailboxes, $mailboxId);
		if ($mailbox === null)
		{
			return null;
		}

		$isAllMailMode = $virtual === MessageFolder::VIRTUAL_ALL_MESSAGES;
		if (!$this->isFetchingAvailable($mailbox, $isAllMailMode ? $mailboxes : []))
		{
			return null;
		}

		$savedFilter = $filterSnapshot === null ? null : FilterSnapshot::decode($filterSnapshot, $isAllMailMode);
		if ($filterSnapshot !== null && $savedFilter === null)
		{
			$this->deny(self::ERROR_INVALID_SCREEN, 'Invalid mail filter snapshot.');

			return null;
		}

		$conversations = $this->readConversationSettings();

		return new ScreenContext(
			userId: $this->getUserId(),
			mailboxId: (int)$mailbox['ID'],
			gridId: $gridId,
			filterId: $filterId,
			mailboxEmail: (string)($mailbox['EMAIL'] ?? ''),
			mailboxIds: array_map('intval', array_keys($mailboxes)),
			isAllMailMode: $isAllMailMode,
			listSection: $listSection,
			listImprovementsEnabled: Feature::isMailListImprovementsAvailable(),
			savedFilter: $savedFilter,
			labelsEnabled: LabelsFeature::isEnabled(),
			crmActivityPermission: $withRowRights && MailboxAccess::hasCurrentUserAccessToViewMailboxIntegrationCrm(),
			conversationsAvailable: $conversations->featureAvailable,
			conversationsEnabled: $conversations->enabled,
			mailboxEmails: $withRowRights ? self::readMailboxEmails($mailboxes) : [],
			messageDeleteAllowed: $withRowRights && MailAccess::hasUserAccessToMessageDeletion($this->getUserId()),
		);
	}

	// Expose only matching expansion error codes; preserve the controller access-denied response.
	private function denyConversationItems(Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			$code = self::CONVERSATION_ITEMS_ERRORS[(string)$error->getCode()] ?? self::ERROR_INVALID_SCREEN;
			if ($code === self::ERROR_ACCESS_DENIED)
			{
				$this->deny($code, 'Access to the mailbox is denied.');

				continue;
			}

			$this->addError(new Error($error->getMessage(), $code));
		}
	}

	public function getDraftPageAction(
		string $gridId,
		string $filterId,
		int $mailboxId,
		int $page = 1,
	): ?array
	{
		if (
			!$this->hasScreenIdentifiers($gridId, $filterId)
			|| !$this->isPageWithinReach($page)
			|| !$this->isGridAvailable()
		)
		{
			return null;
		}

		if (!Feature::isInternalDraftsWebAvailable())
		{
			$this->deny(self::ERROR_DRAFTS_UNAVAILABLE, 'Internal drafts are not available.');

			return null;
		}

		$mailbox = $this->resolveMailbox(MailboxTable::getUserMailboxes($this->getUserId()), $mailboxId);
		if ($mailbox === null)
		{
			return null;
		}

		return $this->respond($this->service->getDraftPage(new ScreenContext(
			userId: $this->getUserId(),
			mailboxId: (int)$mailbox['ID'],
			gridId: $gridId,
			filterId: $filterId,
			page: $page,
		)));
	}

	/** Both ids name user settings - the page size and the saved filter - and an empty one names none. */
	private function hasScreenIdentifiers(string $gridId, string $filterId): bool
	{
		if ($gridId === '' || $filterId === '')
		{
			$this->addError(new Error('Screen identifiers are required.', self::ERROR_INVALID_SCREEN));

			return false;
		}

		return true;
	}

	/**
	 * Refused past the ceiling, never on it: the last page is answered as any other and promises
	 * nothing after itself (MessageListService::isWithinPageCeiling() decides that), so a reader who
	 * walked there by the button never sees an error. Only a page nobody could have walked to is refused.
	 */
	private function isPageWithinReach(int $page): bool
	{
		if ($page > $this->service->getMaxPage())
		{
			$this->addError(new Error('The page is out of the list.', self::ERROR_PAGE_OUT_OF_RANGE));

			return false;
		}

		return true;
	}

	private function readCursor(?string $cursor): ?string
	{
		$cursor = trim((string)$cursor);

		return $cursor === '' ? null : $cursor;
	}

	private function readConversationSettings(): ConversationSettings
	{
		return ServiceLocator::getInstance()
			->get(ConversationSettingsService::class)
			->readSettings($this->getUserId(), ConversationSettingsService::PLATFORM_WEB)
		;
	}

	// Use the requesting platform snapshot; grouped page settings describe mobile onboarding.
	private function reportConversations(?array $page, ConversationSettings $conversations): ?array
	{
		if ($page === null)
		{
			return null;
		}

		$page['grouped'] ??= false;
		$page['nextCursor'] ??= null;
		$page['settings'] = [
			'featureAvailable' => $conversations->featureAvailable,
			'enabled' => $conversations->enabled,
			'onboardingSeen' => $conversations->onboardingSeen,
		];

		return $page;
	}

	/**
	 * The option that switches the screen to the new grid has to close the answers of the list as well
	 * as its screen.
	 *
	 * Checked after the two refusals in front of it, so a request naming a page out of the list keeps
	 * hearing about the page it named.
	 */
	private function isGridAvailable(): bool
	{
		if (!Feature::isMessageGridVueAvailable())
		{
			$this->deny(self::ERROR_GRID_UNAVAILABLE, 'The message grid is not available.');

			return false;
		}

		return true;
	}

	/** The user list holds owned and shared mailboxes alike, so anything absent from it is denied. */
	private function resolveMailbox(array $mailboxes, int $mailboxId): ?array
	{
		$mailbox = $mailboxes[$mailboxId] ?? null;
		if (!is_array($mailbox))
		{
			$this->deny(self::ERROR_ACCESS_DENIED, 'Access to the mailbox is denied.');

			return null;
		}

		return $mailbox;
	}

	/**
	 * The screen asks the plan the same question before it selects its own page; asking again here
	 * also enforces the restriction for pagination and expansion requests.
	 *
	 * @param array $fallbackMailboxes Mailboxes the all mail mode falls back on; empty in every other
	 *                                 mode.
	 */
	private function isFetchingAvailable(array $mailbox, array $fallbackMailboxes): bool
	{
		if (LicenseManager::checkTheMailboxForSyncAvailability((int)$mailbox['ID'], (int)$mailbox['USER_ID']))
		{
			return true;
		}

		foreach ($fallbackMailboxes as $item)
		{
			if (LicenseManager::checkTheMailboxForSyncAvailability((int)$item['ID'], (int)$item['USER_ID']))
			{
				return true;
			}
		}

		$this->deny(self::ERROR_SYNC_UNAVAILABLE, 'Fetching messages is not available.');

		return false;
	}

	private function respond(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	private function deny(string $code, string $message): void
	{
		Context::getCurrent()->getResponse()->setStatus(403);
		$this->addError(new Error($message, $code));
	}

	private function getUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}
}

