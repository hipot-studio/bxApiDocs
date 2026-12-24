<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Helper\MailboxDirectoryHelper;
use Bitrix\Mail\Helper\Message\Loader\MessageFilter;
use Bitrix\Mail\Internal\Repository\MessageConversationListRepository;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;
use Bitrix\Mail\MessageView\AvatarManager;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationFilter;
use Bitrix\Mail\Public\Service\Message\Conversation\ConversationListService;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationListRequest;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationSummary;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\UI\PageNavigation;

// Fall back to the plain page for unavailable grouping, unsupported contexts or service failures.
class ConversationPageSource
{
	public function __construct(
		private readonly MessageListRowReader $rowReader = new MessageListRowReader(),
		private readonly MessageConversationListRepository $listRepository = new MessageConversationListRepository(),
	)
	{
	}

	/**
	 * @param int $dateLastOpening Stamp of the previous opening of the list, as the plain page reads it
	 * @return array|null Data of the page, or null while the page belongs to the plain list
	 */
	public function getPage(
		ScreenContext $context,
		FilterState $filterState,
		MailboxDirectoryHelper $dirsHelper,
		PageNavigation $navigation,
		int $dateLastOpening,
	): ?array
	{
		if (!$context->conversationsAvailable || !$context->conversationsEnabled)
		{
			return null;
		}

		// Cross-folder views stay plain: a group action must not silently modify other folders.
		if ($context->isAllMailMode || $context->isFavoritesSection() || $filterState->isCrossFolderLabelApplied())
		{
			return null;
		}

		$directory = $dirsHelper->getDirByPath($filterState->currentDir);
		if (!$directory instanceof MailboxDirectory || $directory->isDraft())
		{
			return null;
		}

		$page = $this->readPage($context, $filterState, $navigation->getLimit());
		if ($page === null)
		{
			return null;
		}

		return $this->buildPage($context, $filterState, $navigation, $dateLastOpening, $directory, $page);
	}

	private function readPage(ScreenContext $context, FilterState $filterState, int $limit): ?array
	{
		$filter = ConversationFilter::fromScreen($filterState->filter);
		if ($filter === null)
		{
			return null;
		}

		try
		{
			$service = ServiceLocator::getInstance()->get(ConversationListService::class);
			$result = $service->getPage($context->userId, new ConversationListRequest(
				mailboxId: $context->mailboxId,
				folder: $filterState->currentDir,
				virtualFolder: null,
				filter: $filter,
				sort: [],
				limit: $limit,
				cursor: $context->conversationCursor,
				withDrafts: false,
				withMessageContent: false,
			));
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!$result->isSuccess())
		{
			return null;
		}

		$page = $result->getData();

		return ($page['grouped'] ?? false) === true ? $page : null;
	}

	private function buildPage(
		ScreenContext $context,
		FilterState $filterState,
		PageNavigation $navigation,
		int $dateLastOpening,
		MailboxDirectory $directory,
		array $page,
	): array
	{
		$items = array_values((array)($page['items'] ?? []));
		$messageRows = $this->loadMessageRows($context, $filterState, $items);
		$representativeIds = $this->collectRepresentativeIds($items);
		$representatives = $this->rowReader->readAddressFields($context->mailboxId, $representativeIds);
		$unseenRepresentatives = $this->readUnseenRepresentatives($context, $directory, $representativeIds);

		$avatarConfigs = (new AvatarConfigLoader(
			new AvatarManager($context->userId, resolveRecipientAvatars: true),
		))->load(
			[...array_values($messageRows), ...array_values($representatives)],
		);
		$messageRowBuilder = new MessageRowBuilder(
			context: $context,
			currentDir: $filterState->currentDir,
			avatarConfigs: $avatarConfigs,
			dateLastOpening: $dateLastOpening,
			labelsByMailbox: (new LabelsPresenter())->load(array_values($messageRows), $context),
		);
		$conversationRowBuilder = new ConversationRowBuilder(
			context: $context,
			dirMd5: (string)$directory->getDirMd5(),
			avatarConfigs: $avatarConfigs,
		);
		$directoryFlags = DirectoryFlags::fromDirectory($directory);

		$rows = [];
		$hrefIds = [];
		$sliderOptions = $messageRowBuilder->buildSliderOptions();

		foreach ($items as $item)
		{
			$item = (array)$item;
			$type = (string)($item['type'] ?? '');
			$messageId = (int)($item['representativeMessageId'] ?? 0);

			if ($type === ConversationSummary::TYPE_CONVERSATION)
			{
				$rows[] = $conversationRowBuilder->build(
					$item,
					$sliderOptions,
					$representatives[$messageId] ?? null,
					isset($unseenRepresentatives[$messageId]),
				);
				$hrefIds[] = $messageId;

				continue;
			}

			// A message may leave the folder between the page and row queries.
			$messageRow = $messageRows[$messageId] ?? null;
			if ($messageRow === null)
			{
				continue;
			}

			$rows[] = $messageRowBuilder->build($messageRow, $directoryFlags, $sliderOptions);
			$hrefIds[] = $messageId;
		}

		$nextCursor = $page['nextCursor'] ?? null;

		return [
			'rows' => $rows,
			'enableNextPage' => $nextCursor !== null,
			'page' => $navigation->getCurrentPage(),
			'hrefIds' => $hrefIds,
			'grouped' => true,
			'nextCursor' => $nextCursor,
			'settings' => (array)($page['settings'] ?? []),
		];
	}

	/**
	 * @return array<int, array> rows by the identifier of the message
	 */
	private function loadMessageRows(ScreenContext $context, FilterState $filterState, array $items): array
	{
		$messageIds = [];
		foreach ($items as $item)
		{
			$item = (array)$item;
			if ((string)($item['type'] ?? '') === ConversationSummary::TYPE_MESSAGE)
			{
				$messageIds[] = (int)($item['representativeMessageId'] ?? 0);
			}
		}

		$filter = $filterState->filter;
		// The conversation page has already applied the full-text search to these messages;
		// repeating it here would scan the search index again for rows read by their identifiers.
		unset($filter['FIND']);

		return $this->rowReader->readRows(
			new MessageFilter(
				$context->getMailboxIdsForFilter(),
				$filter,
				true,
				$context->listImprovementsEnabled ? $context->userId : null,
				withAttachmentsStack: $context->listImprovementsEnabled,
			),
			$messageIds,
		);
	}

	/**
	 * Determine representative read state from the summary folder, matching the group unread count.
	 *
	 * @param int[] $messageIds
	 * @return array<int, true> by the identifier of the message
	 */
	private function readUnseenRepresentatives(
		ScreenContext $context,
		MailboxDirectory $directory,
		array $messageIds,
	): array
	{
		$placements = $this->listRepository->findMessagePlacements(
			$context->mailboxId,
			$messageIds,
			[(string)$directory->getDirMd5()],
		);

		$unseen = [];
		foreach ($placements as $messageId => $placement)
		{
			if (!$placement['isSeen'])
			{
				$unseen[(int)$messageId] = true;
			}
		}

		return $unseen;
	}

	/**
	 * Read the representative sender from its message; summary participants describe the whole group.
	 *
	 * @return int[]
	 */
	private function collectRepresentativeIds(array $items): array
	{
		$messageIds = [];
		foreach ($items as $item)
		{
			$item = (array)$item;
			if ((string)($item['type'] ?? '') === ConversationSummary::TYPE_CONVERSATION)
			{
				$messageIds[] = (int)($item['representativeMessageId'] ?? 0);
			}
		}

		return $messageIds;
	}
}
