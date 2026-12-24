<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\Helper\MailboxDirectoryHelper;
use Bitrix\Mail\Helper\Message\Loader\MessageFilter;
use Bitrix\Mail\Helper\Message\Loader\MessageLoader;
use Bitrix\Mail\Internal\Service\Draft\DraftService;
use Bitrix\Mail\Internal\Service\FolderRoleMap;
use Bitrix\Mail\Internal\Service\FolderRoleMapReader;
use Bitrix\Mail\Internal\Service\Message\Conversation\ConversationListCursor;
use Bitrix\Mail\MessageView\AvatarManager;
use Bitrix\Mail\Service\ScheduledMessage\ScheduledMessageService;
use Bitrix\Main\Error;
use Bitrix\Main\Grid\Options as GridOptions;
use Bitrix\Main\Result;
use Bitrix\Main\UI\PageNavigation;

/**
 * A page of the mail list as records rather than markup. The screen asks for its first page while it
 * renders, the controller asks for every page after it, and both get the same record.
 *
 * Selection stays in MessageLoader, so the source generation limit keeps living in its query builder
 * and this service adds no query of its own.
 */
class MessageListService
{
	public const ERROR_MAILBOX_NOT_FOUND = 'MAILBOX_NOT_FOUND';
	public const ERROR_PAGE_OUT_OF_RANGE = 'PAGE_OUT_OF_RANGE';

	/**
	 * The last page the list answers for. The page number becomes the offset of a selection over the
	 * busiest table of the module, so unbounded it lets a caller make the database read and throw away
	 * as many rows as it names. The list grows page by page, and the browser gives out on the rows it
	 * holds long before two hundred of them.
	 */
	public const MAX_PAGE = 200;

	/** The widest page the list answers with; above every size the product grids offer. */
	public const MAX_PAGE_SIZE = 100;

	private const MESSAGE_NAVIGATION_ID = 'mail-message-list';
	private const DRAFT_NAVIGATION_ID = 'mail-internal-draft-list';
	private const DEFAULT_PAGE_SIZE = 25;
	private const DRAFT_MAX_PAGE_SIZE = 50;

	public function __construct(
		private readonly FilterStateReader $filterStateReader = new FilterStateReader(),
		private readonly ConversationPageSource $conversationPageSource = new ConversationPageSource(),
		private readonly MessageListRowReader $rowReader = new MessageListRowReader(),
		private readonly UndoSendProjectionPolicy $undoSendPolicy = new UndoSendProjectionPolicy(),
		private readonly int $maxPage = self::MAX_PAGE,
		private readonly int $maxPageSize = self::MAX_PAGE_SIZE,
		private readonly FolderRoleMapReader $folderRolesReader = new FolderRoleMapReader(),
	)
	{
	}

	public function getMaxPage(): int
	{
		return $this->maxPage;
	}

	/**
	 * @return Result Data: rows, projections, enableNextPage, pageLimitReached, page, hrefIds, filterApplied,
	 *                labelFilterDropped, nextCursor; grouped and settings for grouped pages;
	 *                restartFromFirstPage when a cursor was discarded
	 */
	public function getPage(ScreenContext $context): Result
	{
		$result = new Result();

		$mailboxHelper = Mailbox::createInstance($context->mailboxId, false);
		if (!($mailboxHelper instanceof Mailbox))
		{
			return $result->addError(new Error('Mailbox not found.', self::ERROR_MAILBOX_NOT_FOUND));
		}

		$navigation = $this->createNavigation(
			self::MESSAGE_NAVIGATION_ID,
			$this->resolvePageSize($context->gridId),
			$context->page,
		);
		$dirsHelper = $mailboxHelper->getDirsHelper();
		$filterState = $this->filterStateReader->read($context, $dirsHelper);
		$dateLastOpening = $this->rowReader->readDateLastOpening($context->mailboxId);
		$cursor = $context->pageCursor ?? $context->conversationCursor;
		$flatCursor = $cursor === null ? null : FlatPageCursor::decode($cursor);
		$restartGrouped = $cursor !== null && ($flatCursor !== null || $filterState->labelFilterDropped);

		$groupedPage = $this->readGroupedPage(
			$context,
			$filterState,
			$dirsHelper,
			$navigation,
			$dateLastOpening,
			$cursor,
			$restartGrouped,
		);
		if ($groupedPage !== null)
		{
			return $result->setData($groupedPage);
		}

		// A grouped cursor has no flat offset. A mode change restarts its selection below.
		if (
			$navigation->getCurrentPage() > $this->maxPage
			&& ($cursor === null || !ConversationListCursor::isListCursor($cursor))
		)
		{
			return $result->addError(new Error('The page is out of the list.', self::ERROR_PAGE_OUT_OF_RANGE));
		}

		$filter = new MessageFilter(
			$context->getMailboxIdsForFilter(),
			$filterState->filter,
			true,
			$context->listImprovementsEnabled ? $context->userId : null,
			withAttachmentsStack: $context->listImprovementsEnabled,
		);
		$sectionFolderRoles = $this->readSectionFolderRoles($context);
		$this->applyFavoritesFolderScopes($filter, $context, $sectionFolderRoles);

		$after = $flatCursor?->matchesFilter($filter) ? $flatCursor : null;
		$restart = $cursor !== null && $after === null;
		if ($restart)
		{
			$navigation->setCurrentPage(1);
		}

		$page = $this->buildMessagePage(
			MessageLoader::getMessageListPage($filter, $navigation->getLimit(), $after, $navigation->getOffset()),
			$navigation,
			$context,
			$filterState,
			$dirsHelper,
			$dateLastOpening,
			$sectionFolderRoles,
		);

		return $result->setData($page + ($restart ? ['restartFromFirstPage' => true] : []));
	}

	private function readGroupedPage(
		ScreenContext $context,
		FilterState $filterState,
		MailboxDirectoryHelper $dirsHelper,
		PageNavigation $navigation,
		int $dateLastOpening,
		?string $cursor,
		bool $restart,
	): ?array
	{
		$groupedNavigation = $restart ? (clone $navigation)->setCurrentPage(1) : $navigation;
		$groupedCursor = $restart ? null : $cursor;
		$page = $this->conversationPageSource->getPage(
			$context->withConversationCursor($groupedCursor),
			$filterState,
			$dirsHelper,
			$groupedNavigation,
			$dateLastOpening,
		);

		// A rejected grouped cursor can still leave the current selection eligible for grouping.
		if ($page === null && $groupedCursor !== null)
		{
			$restart = true;
			$groupedNavigation = (clone $navigation)->setCurrentPage(1);
			$page = $this->conversationPageSource->getPage(
				$context->withConversationCursor(null),
				$filterState,
				$dirsHelper,
				$groupedNavigation,
				$dateLastOpening,
			);
		}

		if ($page === null)
		{
			return null;
		}

		return $page + [
			'projections' => $this->buildUndoSendProjections($context, $filterState, $dirsHelper, $groupedNavigation),
			'pageLimitReached' => false,
			'filterApplied' => $filterState->applied,
			'labelFilterDropped' => $filterState->labelFilterDropped,
		] + ($restart ? ['restartFromFirstPage' => true] : []);
	}

	/**
	 * @return Result Data: rows, enableNextPage, pageLimitReached, page, total
	 */
	public function getDraftPage(ScreenContext $context): Result
	{
		$pageSize = min(self::DRAFT_MAX_PAGE_SIZE, $this->resolvePageSize($context->gridId));
		$navigation = $this->createNavigation(self::DRAFT_NAVIGATION_ID, $pageSize, $context->page);
		$criteria = $this->filterStateReader->readDraftCriteria($context);

		$page = (new DraftService())->list(
			userId: $context->userId,
			page: $navigation->getCurrentPage(),
			pageSize: $navigation->getPageSize(),
			search: $criteria->search,
			recipient: $criteria->recipient,
			hasAttachments: $criteria->hasAttachments,
		)->getData()['page'] ?? [];

		$total = (int)($page['total'] ?? 0);
		$builder = new DraftRowBuilder();
		$rows = [];

		foreach ((array)($page['items'] ?? []) as $item)
		{
			$row = $builder->build((array)$item);
			if ($row !== null)
			{
				$rows[] = $row;
			}
		}

		$hasMore = $navigation->getCurrentPage() * $navigation->getPageSize() < $total;
		$withinCeiling = $this->isWithinPageCeiling($navigation);

		return (new Result())->setData([
			'rows' => $rows,
			'enableNextPage' => $hasMore && $withinCeiling,
			'pageLimitReached' => $hasMore && !$withinCeiling,
			'page' => $navigation->getCurrentPage(),
			'total' => $total,
		]);
	}

	/** @param array{items: array, lastKey: ?FlatPageCursor, hasMore: bool, lookaheadId: ?int} $page */
	private function buildMessagePage(
		array $page,
		PageNavigation $navigation,
		ScreenContext $context,
		FilterState $filterState,
		MailboxDirectoryHelper $dirsHelper,
		int $dateLastOpening,
		?FolderRoleMap $sectionFolderRoles,
	): array
	{
		$pageItems = $page['items'];
		$builder = new MessageRowBuilder(
			context: $context,
			currentDir: $filterState->currentDir,
			avatarConfigs: $this->loadAvatarConfigs($pageItems, $context->userId),
			dateLastOpening: $dateLastOpening,
			labelsByMailbox: (new LabelsPresenter())->load($pageItems, $context),
		);

		$rows = [];
		$hrefIds = [];
		// one record for the whole page: it depends on the folder of the list, not on the letter
		$sliderOptions = $builder->buildSliderOptions();
		$folderRoles = $this->readFolderRoles($context, $pageItems, $sectionFolderRoles);

		foreach ($pageItems as $item)
		{
			$hrefIds[] = (int)$item['MESSAGE_ID'];
			$rows[] = $builder->build(
				$item,
				$this->resolveDirectoryFlags($item, $folderRoles, $dirsHelper),
				$sliderOptions,
			);
		}

		if ($page['lookaheadId'] !== null)
		{
			$hrefIds[] = $page['lookaheadId'];
		}

		$withinCeiling = $this->isWithinPageCeiling($navigation);
		$hasMore = $page['hasMore'];
		$enableNextPage = $hasMore && $withinCeiling;

		return [
			'rows' => $rows,
			'projections' => $this->buildUndoSendProjections($context, $filterState, $dirsHelper, $navigation),
			'enableNextPage' => $enableNextPage,
			'pageLimitReached' => $hasMore && !$withinCeiling,
			'page' => $navigation->getCurrentPage(),
			'hrefIds' => $hrefIds,
			// an empty list says one word about a folder out of letters and another about a search that
			// found none; the screen cannot say which on behalf of the pages that follow it
			'filterApplied' => $filterState->applied,
			'labelFilterDropped' => $filterState->labelFilterDropped,
			'nextCursor' => $enableNextPage ? $page['lastKey']?->encode() : null,
		];
	}

	/**
	 * The map the favorites section is scoped by: the all mail screen needs the all mail set of each
	 * mailbox, the screen of one mailbox only its spam and trash. Passed along within the request rather
	 * than kept by the service, which may answer for several pages.
	 */
	private function readSectionFolderRoles(ScreenContext $context): ?FolderRoleMap
	{
		if (!$context->isFavoritesSection())
		{
			return null;
		}

		$mailboxIds = $context->getMailboxIdsForFilter();

		return $context->isAllMailMode
			? $this->folderRolesReader->read($mailboxIds)
			: $this->folderRolesReader->readSpamAndTrash($mailboxIds)
		;
	}

	/**
	 * The folders of the section are named per mailbox, since a path that holds a role in one mailbox may
	 * be an ordinary folder of another: the all mail screen keeps the all mail set of each mailbox, the
	 * screen of one mailbox leaves out its spam and trash.
	 */
	private function applyFavoritesFolderScopes(
		MessageFilter $filter,
		ScreenContext $context,
		?FolderRoleMap $sectionFolderRoles,
	): void
	{
		if ($sectionFolderRoles === null)
		{
			return;
		}

		$filter->addDirectoryScopes(...$sectionFolderRoles->favoritesScopes($context->isAllMailMode));
	}

	/**
	 * The all mail list mixes mailboxes, and one path may be the spam of one mailbox and an ordinary
	 * folder of another, so its rows ask the folders of their own mailboxes - read once for the page, or
	 * taken from the map of the section, which carries the spam and the trash as well.
	 * A list of one mailbox asks the folders of that mailbox, which its helper already holds.
	 */
	private function readFolderRoles(
		ScreenContext $context,
		array $pageItems,
		?FolderRoleMap $sectionFolderRoles,
	): ?FolderRoleMap
	{
		if (!$context->isAllMailMode || $pageItems === [])
		{
			return null;
		}

		return $sectionFolderRoles ?? $this->folderRolesReader->readSpamAndTrash($context->getMailboxIdsForFilter());
	}

	private function resolveDirectoryFlags(
		array $item,
		?FolderRoleMap $folderRoles,
		MailboxDirectoryHelper $dirsHelper,
	): DirectoryFlags
	{
		$dirMd5 = (string)($item['DIR_MD5'] ?? '');
		if ($folderRoles !== null)
		{
			return DirectoryFlags::fromFolderRoles($folderRoles, (int)($item['MAILBOX_ID'] ?? 0), $dirMd5);
		}

		return DirectoryFlags::fromDirectory($dirsHelper->getDirByHash($dirMd5));
	}

	/**
	 * Letters on their way out that can still be called back. They stand in front of the whole list,
	 * not inside a page of it, so they come with every reload of the first page - that is what keeps
	 * the screen asking for the list until the letter has left.
	 *
	 * Read through the service rather than the repository: a mailbox may be shared, and only the
	 * service asks whether this reader may see what is queued in it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function buildUndoSendProjections(
		ScreenContext $context,
		FilterState $filterState,
		MailboxDirectoryHelper $dirsHelper,
		PageNavigation $navigation,
	): array
	{
		if (!$this->undoSendPolicy->isOffered($context, $filterState, $dirsHelper, $navigation->getCurrentPage()))
		{
			return [];
		}

		$result = (new ScheduledMessageService())->getUndoProjections($context->userId, $context->mailboxId);
		if (!$result->isSuccess())
		{
			return [];
		}

		return (new UndoSendProjectionBuilder())->build((array)($result->getData()['items'] ?? []));
	}

	private function createNavigation(string $navigationId, int $pageSize, int $page): PageNavigation
	{
		$navigation = new PageNavigation($navigationId);
		$navigation->setPageSize($pageSize)->setCurrentPage(max(1, $page));

		return $navigation;
	}

	/**
	 * Only the ceiling, not the end of the list: the two ends are not alike, a folder out of letters
	 * ends in silence and a list out of pages still has letters behind it. Hence the caller builds
	 * both enableNextPage and pageLimitReached out of this answer and what the page brought.
	 */
	private function isWithinPageCeiling(PageNavigation $navigation): bool
	{
		return $navigation->getCurrentPage() < $this->maxPage;
	}

	/**
	 * The page size is a user setting written by a platform endpoint that accepts any grid and any
	 * number (main/lib/grid/options.php:87). Unclamped it undoes the page ceiling: the cost of a
	 * request is the offset, and the offset is the size times the page number.
	 */
	private function resolvePageSize(string $gridId): int
	{
		$navParams = (new GridOptions($gridId))->getNavParams(['nPageSize' => self::DEFAULT_PAGE_SIZE]);

		return min($this->maxPageSize, max(1, (int)$navParams['nPageSize']));
	}

	private function loadAvatarConfigs(array $pageItems, int $userId): array
	{
		return (new AvatarConfigLoader($this->createAvatarManager($userId)))->load($pageItems);
	}

	/**
	 * Every page builds its own manager in the recipient mode: an outgoing row shows the shared photo of its
	 * first recipient through a grounding message of a mailbox of the user.
	 */
	protected function createAvatarManager(int $userId): AvatarManager
	{
		return new AvatarManager($userId, resolveRecipientAvatars: true);
	}
}
