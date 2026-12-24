<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\Helper\MailboxDirectoryHelper;
use Bitrix\Mail\Helper\Message\Loader\MessageFilter;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;
use Bitrix\Mail\MessageView\AvatarManager;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationFilter;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationItemsService;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationPlacementStateService;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationItem;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationItemsRequest;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

// Use the list filter for composition versions, but let the service own item ordering and page size.
final class ConversationItemsSource
{
	public const ERROR_GROUPING_INACTIVE = 'GROUPING_INACTIVE';

	public function __construct(
		private readonly FilterStateReader $filterStateReader = new FilterStateReader(),
		private readonly MessageListRowReader $rowReader = new MessageListRowReader(),
	)
	{
	}

	/**
	 * @param string $conversationId Identifier of the row of the grid, `c:{id}`
	 * @param string|null $cursor Opaque cursor of the previous portion of this very expansion
	 * @return Result Data: conversationId, items, nextCursor, remainingCount, incomplete, retryAvailable,
	 *                version, hrefIds, searchActive
	 */
	public function getPage(
		ScreenContext $context,
		string $conversationId,
		?string $cursor = null,
		?int $depth = null,
	): Result
	{
		$screen = $this->readGroupedScreen($context);
		if (!$screen->isSuccess())
		{
			return $screen;
		}
		['filter' => $filter, 'filterState' => $filterState, 'dirsHelper' => $dirsHelper] = $screen->getData();

		$result = new Result();
		$page = $this->readPage($context, $filter, $conversationId, $cursor, $depth);
		if (!$page->isSuccess())
		{
			return $result->addErrors($page->getErrors());
		}

		return $result->setData($this->buildPage($context, $filterState, $filter, $dirsHelper, $page->getData()));
	}

	public function getStates(ScreenContext $context, string $conversationId, array $placements): Result
	{
		$result = $this->readGroupedScreen($context);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return ServiceLocator::getInstance()->get(ConversationPlacementStateService::class)->read(
			$context->userId, $context->mailboxId, $conversationId, $placements, $result->getData()['filter'],
		);
	}

	private function readGroupedScreen(ScreenContext $context): Result
	{
		$result = new Result();

		if (!$this->isScreenGrouped($context))
		{
			return $result->addError($this->groupingIsInactive());
		}

		$mailboxHelper = Mailbox::createInstance($context->mailboxId, false);
		if (!$mailboxHelper instanceof Mailbox)
		{
			return $result->addError(
				new Error('Mailbox not found.', MessageListService::ERROR_MAILBOX_NOT_FOUND),
			);
		}

		$dirsHelper = $mailboxHelper->getDirsHelper();
		$filterState = $this->filterStateReader->read($context, $dirsHelper);
		$directory = $dirsHelper->getDirByPath($filterState->currentDir);
		if (!$directory instanceof MailboxDirectory || $directory->isDraft())
		{
			return $result->addError($this->groupingIsInactive());
		}

		if ($filterState->isCrossFolderLabelApplied())
		{
			return $result->addError($this->groupingIsInactive());
		}

		$filter = ConversationFilter::fromScreen($filterState->filter);
		if ($filter === null)
		{
			return $result->addError($this->groupingIsInactive());
		}

		return $result->setData(['filter' => $filter, 'filterState' => $filterState, 'dirsHelper' => $dirsHelper]);
	}

	// Cross-folder views stay plain because group actions operate in one physical folder.
	private function isScreenGrouped(ScreenContext $context): bool
	{
		return $context->conversationsAvailable
			&& $context->conversationsEnabled
			&& !$context->isAllMailMode
			&& !$context->isFavoritesSection()
		;
	}

	private function groupingIsInactive(): Error
	{
		return new Error('The screen shows no conversation to expand.', self::ERROR_GROUPING_INACTIVE);
	}

	private function readPage(
		ScreenContext $context,
		array $filter,
		string $conversationId,
		?string $cursor,
		?int $depth,
	): Result
	{
		return ServiceLocator::getInstance()->get(ConversationItemsService::class)->getPage(
			$context->userId,
			new ConversationItemsRequest(
				mailboxId: $context->mailboxId,
				conversationId: $conversationId,
				filter: $filter,
				limit: ConversationItemsRequest::DEFAULT_LIMIT,
				cursor: $cursor,
				withDrafts: false,
				withMessageContent: false,
				depth: $depth,
			),
		);
	}

	private function buildPage(
		ScreenContext $context,
		FilterState $filterState,
		array $filter,
		MailboxDirectoryHelper $dirsHelper,
		array $page,
	): array
	{
		$items = array_values((array)($page['items'] ?? []));
		$messageRows = $this->rowReader->readRows(
			$this->buildRowFilter($context),
			$this->collectMessageIds($items),
			$this->collectRowIds($items),
		);

		$builder = new ConversationItemRowBuilder(new MessageRowBuilder(
			context: $context,
			currentDir: $filterState->currentDir,
			avatarConfigs: (new AvatarConfigLoader(
				new AvatarManager($context->userId, resolveRecipientAvatars: true),
			))->load($messageRows),
			dateLastOpening: $this->rowReader->readDateLastOpening($context->mailboxId),
			labelsByMailbox: (new LabelsPresenter())->load(array_values($messageRows), $context),
		));

		$rows = [];
		$hrefIds = [];

		foreach ($items as $item)
		{
			$item = (array)$item;
			$messageId = (int)($item['messageId'] ?? 0);
			$row = $builder->build(
				$item,
				$messageRows[$messageId] ?? null,
				$this->resolveDirectory($dirsHelper, $item),
			);
			if ($row === null)
			{
				continue;
			}

			$rows[] = $row;
			$hrefIds[] = $row['messageId'];
		}

		return [
			'conversationId' => (string)($page['conversationId'] ?? ''),
			'items' => $rows,
			'nextCursor' => $page['nextCursor'] ?? null,
			'remainingCount' => (int)($page['remainingCount'] ?? 0),
			'incomplete' => (bool)($page['incomplete'] ?? false),
			'retryAvailable' => (bool)($page['retryAvailable'] ?? false),
			'version' => (string)($page['version'] ?? ''),
			'hrefIds' => $hrefIds,
			// Without an active search every item is matched; match markers carry no information then.
			'searchActive' => ConversationFilter::narrowsSearch($filter),
		];
	}

	// Do not apply the list folder or search to item rows: expansions include other folders and unmatched messages.
	private function buildRowFilter(ScreenContext $context): MessageFilter
	{
		return new MessageFilter(
			[$context->mailboxId],
			[],
			true,
			$context->listImprovementsEnabled ? $context->userId : null,
			withAttachmentsStack: $context->listImprovementsEnabled,
		);
	}

	/**
	 * @return int[]
	 */
	private function collectMessageIds(array $items): array
	{
		$messageIds = [];

		foreach ($items as $item)
		{
			$item = (array)$item;
			if ((string)($item['kind'] ?? '') === ConversationItem::KIND_MESSAGE)
			{
				$messageIds[] = (int)($item['messageId'] ?? 0);
			}
		}

		return $messageIds;
	}

	/**
	 * Use the selected placement; mailbox-wide reads also encounter copies in Bin and Spam.
	 *
	 * @return array<int, string> row of the grid, `{uidId}-{mailboxId}`, by the identifier of the message
	 */
	private function collectRowIds(array $items): array
	{
		$rowIds = [];

		foreach ($items as $item)
		{
			$item = (array)$item;
			$rowId = (string)(((array)($item['message'] ?? []))['uidId'] ?? '');
			if ((string)($item['kind'] ?? '') === ConversationItem::KIND_MESSAGE && $rowId !== '')
			{
				$rowIds[(int)($item['messageId'] ?? 0)] = $rowId;
			}
		}

		return $rowIds;
	}

	private function resolveDirectory(MailboxDirectoryHelper $dirsHelper, array $item): ?DirectoryFlags
	{
		$path = (string)(((array)($item['folder'] ?? []))['path'] ?? '');
		if ($path === '')
		{
			return null;
		}

		$directory = $dirsHelper->getDirByPath($path);

		return $directory instanceof MailboxDirectory ? DirectoryFlags::fromDirectory($directory) : null;
	}
}
