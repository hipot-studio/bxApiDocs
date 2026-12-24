<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message\Conversation;

use Bitrix\Mail\Helper\Dto\MailMessage;
use Bitrix\Mail\Helper\Message\Loader\MessageLoader;
use Bitrix\Mail\Helper\MessageFolder;
use Bitrix\Mail\Internal\Repository\DraftRepository;
use Bitrix\Mail\Internal\Repository\MessageConversationListRepository;
use Bitrix\Mail\Internal\Service\Message\Conversation\ConversationDiagnostics;
use Bitrix\Mail\Internal\Service\Message\Conversation\ConversationListCursor;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationListPage;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationListRequest;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationSettings;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationSummary;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * One page of the mail grid grouped by conversations (API-01).
 *
 * The page is built in three steps: the conversations of the current context are selected and paged
 * in the database, their summaries are then read in a fixed number of batched statements, and only
 * the row model the client already knows is returned. The number of statements does not depend on
 * the number of groups on the page.
 *
 * Grouping is never forced: an unavailable feature, a user who turned it off, a projection that is
 * still being built and every context this page cannot serve answer with `grouped = false`, and the
 * caller keeps its plain list.
 */
class ConversationListService
{
	public const ERROR_ACCESS_DENIED = ConversationMailboxAccessService::ERROR_ACCESS_DENIED;
	public const ERROR_MAILBOX_UNAVAILABLE = ConversationMailboxAccessService::ERROR_MAILBOX_UNAVAILABLE;
	public const ERROR_PROJECTION_NOT_READY = 'PROJECTION_NOT_READY';
	public const ERROR_INVALID_FILTER = 'INVALID_FILTER';

	/** Spellings of the newest-first order of the list; the clients name that very order differently. */
	private const SORT_FIELDS = ['', 'date', 'receive_date', 'lastactivityat'];
	private const PREVIEW_LENGTH = 200;
	private const PARTICIPANTS_LIMIT = 5;

	public function __construct(
		private readonly MessageConversationListRepository $repository = new MessageConversationListRepository(),
		private readonly DraftRepository $draftRepository = new DraftRepository(),
		private readonly ConversationSettingsService $settingsService = new ConversationSettingsService(),
		private readonly ConversationDiagnostics $diagnostics = new ConversationDiagnostics(),
		private readonly ConversationMailboxAccessService $mailboxAccess = new ConversationMailboxAccessService(),
		private readonly ConversationFolderActionPolicy $actionPolicy = new ConversationFolderActionPolicy(),
	)
	{
	}

	/**
	 * @param int $userId current user of the server session, never taken from the request
	 * @return Result `getData()` holds the fields of the page itself, without an envelope
	 */
	public function getPage(int $userId, ConversationListRequest $request): Result
	{
		$result = new Result();
		$accessResult = $this->mailboxAccess->check($request->mailboxId, $userId);
		if (!$accessResult->isSuccess())
		{
			return $result->addErrors($accessResult->getErrors());
		}

		$unsupportedKeys = ConversationFilter::unsupportedKeys($request->filter);
		if ($unsupportedKeys !== [])
		{
			return $result->addError(new Error(
				'Unsupported filter fields: ' . implode(', ', $unsupportedKeys),
				self::ERROR_INVALID_FILTER,
			));
		}

		$cursor = ConversationListCursor::decode($request->cursor);
		if ($request->cursor !== null && $cursor === null)
		{
			return $result->addError(new Error('The cursor is malformed.', self::ERROR_INVALID_FILTER));
		}

		$settings = $this->settingsService->readSettings($userId, ConversationSettingsService::PLATFORM_MOBILE);
		$reportedSettings = $this->reportSettings($settings);
		if (!$settings->isGroupingActive() || !$this->isSupportedSort($request->sort))
		{
			return $result->setData(ConversationListPage::plain($reportedSettings)->toArray());
		}
		$folders = $this->repository->findSyncFoldersIfReady($request->mailboxId);
		if ($folders === null)
		{
			$result->setData(ConversationListPage::plain($reportedSettings)->toArray());

			return $result->addError(
				new Error('The conversation projection of the mailbox is not ready.', self::ERROR_PROJECTION_NOT_READY),
			);
		}

		$scope = $this->resolveScope($request, $folders);
		if ($scope === null)
		{
			return $result->setData(ConversationListPage::plain($reportedSettings)->toArray());
		}

		// Only the grouped answer is measured: it is the one the budgets of the feature are about.
		$startedAt = microtime(true);
		$page = $this->buildPage($userId, $request, $scope, $cursor, $reportedSettings);
		$this->diagnostics->listServed(
			$request->mailboxId,
			(int)round((microtime(true) - $startedAt) * 1000),
			count($page->items),
		);

		return $result->setData($page->toArray());
	}

	/**
	 * @param array{dirMd5List: string[], itemDirMd5List: string[], isDrafts: bool, actions: string[]} $scope
	 * @param array{date: DateTime, id: int, row: string}|null $cursor
	 * @param array{enabled: bool, onboardingSeen: bool, featureAvailable: bool} $settings
	 */
	private function buildPage(
		int $userId,
		ConversationListRequest $request,
		array $scope,
		?array $cursor,
		array $settings,
	): ConversationListPage
	{
		$limit = max(1, min($request->limit, ConversationListRequest::MAX_LIMIT));
		if ($scope['isDrafts'] && !$request->withDrafts)
		{
			// A client excluding drafts cannot group the drafts view.
			return ConversationListPage::plain($settings);
		}

		$matchedFilter = ConversationFilter::forSearch(
			$request->mailboxId,
			$userId,
			ConversationFilter::supportedOnly($request->filter),
			$scope['dirMd5List'],
		);
		if ($scope['isDrafts'] && $matchedFilter !== null)
		{
			// A search over drafts is answered by the plain drafts list: the filter of the grid
			// selects messages, and a standalone draft is not one.
			return ConversationListPage::plain($settings);
		}

		$conversationCursor = $this->streamCursor($cursor, ConversationListCursor::ROW_CONVERSATION);
		if ($scope['isDrafts'])
		{
			$conversations = $this->repository->findDraftConversationPage(
				$request->mailboxId,
				$userId,
				$scope['dirMd5List'],
				$conversationCursor,
				$limit + 1,
			);
		}
		elseif ($matchedFilter !== null)
		{
			$conversations = $this->repository->findMatchedConversationPage(
				$request->mailboxId,
				$scope['dirMd5List'],
				$matchedFilter,
				$conversationCursor,
				$limit + 1,
			);
		}
		else
		{
			$conversations = $this->repository->findConversationPage(
				$request->mailboxId,
				$scope['dirMd5List'],
				$conversationCursor,
				$limit + 1,
			);
		}

		$rows = $this->buildConversationRows($userId, $request, $scope, $matchedFilter, $conversations);
		if ($scope['isDrafts'])
		{
			$rows = array_merge($rows, $this->buildStandaloneDraftRows($userId, $request, $scope, $cursor, $limit + 1));
			usort($rows, $this->rowOrder(...));
		}

		$hasMore = count($rows) > $limit;
		$rows = array_slice($rows, 0, $limit);
		$lastRow = $rows === [] ? null : $rows[count($rows) - 1];

		return new ConversationListPage(
			array_column($rows, 'item'),
			$hasMore && $lastRow !== null
				? ConversationListCursor::encode($lastRow['sortDate'], $lastRow['cursorRow'], $lastRow['sortId'])
				: null,
			true,
			$settings,
		);
	}

	/**
	 * Summaries of the whole page in a fixed number of statements.
	 *
	 * @param array{dirMd5List: string[], itemDirMd5List: string[], isDrafts: bool, actions: string[]} $scope
	 * @param list<array{conversationId: int, lastActivity: DateTime, matchedCount?: int}> $conversations
	 * @return list<array{item: ConversationSummary, sortDate: int, sortRank: int, sortId: int}>
	 */
	private function buildConversationRows(
		int $userId,
		ConversationListRequest $request,
		array $scope,
		?array $matchedFilter,
		array $conversations,
	): array
	{
		if ($conversations === [])
		{
			return [];
		}

		$mailboxId = $request->mailboxId;
		$dirMd5List = $scope['dirMd5List'];
		$conversationIds = array_column($conversations, 'conversationId');
		$counts = $this->repository->countConversationMessages($mailboxId, $conversationIds, $dirMd5List);
		$itemDirMd5List = $scope['itemDirMd5List'];
		$itemCounts = $itemDirMd5List === []
			? []
			: ($itemDirMd5List === $dirMd5List
				? $counts
				: $this->repository->countConversationMessages($mailboxId, $conversationIds, $itemDirMd5List));
		$revisions = $this->repository->findConversationRevisions($mailboxId, $conversationIds);
		// Exclude drafts from versions too, so saving a reply does not invalidate a messages-only group.
		$draftCounts = $request->withDrafts
			? $this->repository->countReplyDrafts($mailboxId, $userId, $conversationIds, $dirMd5List)
			: [];
		$itemDraftCounts = $request->withDrafts
			? ($itemDirMd5List === $dirMd5List
				? $draftCounts
				: $this->repository->countReplyDrafts($mailboxId, $userId, $conversationIds, $itemDirMd5List))
			: [];
		$draftMembershipFingerprints = $request->withDrafts
			? $this->repository->findConversationDraftMembershipFingerprints(
				$mailboxId,
				$userId,
				$conversationIds,
				$dirMd5List,
			)
			: [];
		$representativeConversations = $conversations;
		if ($scope['isDrafts'])
		{
			$latestMessageActivities = $this->repository->findLatestMessageActivities(
				$mailboxId,
				$conversationIds,
				$dirMd5List,
			);
			$representativeConversations = array_map(
				static fn(array $conversation): array => [
					'conversationId' => $conversation['conversationId'],
					'lastActivity' => $latestMessageActivities[$conversation['conversationId']]
						?? $conversation['lastActivity'],
				],
				$conversations,
			);
		}
		$representatives = $this->repository->findRepresentativeMessageIds(
			$mailboxId,
			$representativeConversations,
			$dirMd5List,
		);
		$matchedCounts = $matchedFilter === null
			? []
			: array_column($conversations, 'matchedCount', 'conversationId');
		$singleMessageIds = [];
		if (!$request->withMessageContent)
		{
			foreach ($representatives as $conversationId => $messageId)
			{
				$itemCount = ($itemCounts[$conversationId]['messageCount'] ?? 0)
					+ ($itemDraftCounts[$conversationId] ?? 0);
				if ($itemCount === 1 && $messageId > 0)
				{
					$singleMessageIds[] = $messageId;
				}
			}
		}

		// Decorate content rows before conversion; identity-only single rows are read by the caller.
		$messageRows = MessageLoader::decorateListRows(
			$this->repository->findMessageRows(
				$mailboxId,
				array_values(array_diff(array_filter($representatives), $singleMessageIds)),
				$dirMd5List,
			),
			$userId,
			false,
		);
		$placements = $singleMessageIds === []
			? []
			: $this->repository->findMessagePlacements($mailboxId, $singleMessageIds, $dirMd5List);

		$rows = [];
		foreach ($conversations as $conversation)
		{
			$conversationId = $conversation['conversationId'];
			$messageId = $representatives[$conversationId] ?? 0;
			$messageRow = $messageRows[$messageId] ?? null;
			$placement = $placements[$messageId] ?? null;
			$messageCount = $counts[$conversationId]['messageCount'] ?? 0;
			$unreadCount = $counts[$conversationId]['unreadCount'] ?? 0;
			$draftCount = $draftCounts[$conversationId] ?? 0;
			$itemCount = ($itemCounts[$conversationId]['messageCount'] ?? 0)
				+ ($itemDraftCounts[$conversationId] ?? 0);
			$matchedCount = $matchedFilter === null
				? $messageCount
				: ($matchedCounts[$conversationId] ?? 0);
			$lastActivity = $conversation['lastActivity'];
			$version = $this->buildVersion(
				$conversationId,
				$messageCount,
				$messageId,
				$draftCount,
				$revisions[$conversationId] ?? 0,
				$draftMembershipFingerprints[$conversationId] ?? '',
			);

			$item = $itemCount === 1 && ($messageRow !== null || $placement !== null)
				? ConversationSummary::forMessage(
					$messageId,
					$messageRow !== null
						? MailMessage::fromListRow($messageRow)->toArray()
						: MessageIdentity::build($mailboxId, $messageId, $placement),
					$this->readSubject($messageRow),
					$this->buildPreview($messageRow),
					$this->buildParticipants($messageRow),
					$lastActivity->format(DATE_ATOM),
					$unreadCount,
					$matchedCount,
					$scope['actions'],
					$version,
				)
				: ConversationSummary::forConversation(
					$conversationId,
					$messageId,
					$this->readSubject($messageRow),
					$this->buildPreview($messageRow),
					$this->buildParticipants($messageRow),
					$lastActivity->format(DATE_ATOM),
					$itemCount,
					$unreadCount,
					($itemDraftCounts[$conversationId] ?? 0) > 0,
					$matchedCount,
					$scope['actions'],
					$messageRow === null,
					$version,
				);

			$rows[] = [
				'item' => $item,
				'sortDate' => $lastActivity->getTimestamp(),
				'sortRank' => 0,
				'sortId' => $conversationId,
				'cursorRow' => ConversationListCursor::ROW_CONVERSATION,
			];
		}

		return $rows;
	}

	/**
	 * Rows of the drafts view that stay drafts: a new or forwarded draft, and a reply whose parent
	 * message the current scope does not show.
	 *
	 * @param array{dirMd5List: string[], itemDirMd5List: string[], isDrafts: bool, actions: string[]} $scope
	 * @param array{date: DateTime, id: int, row: string}|null $cursor
	 * @return list<array{item: ConversationSummary, sortDate: int, sortRank: int, sortId: int}>
	 */
	private function buildStandaloneDraftRows(
		int $userId,
		ConversationListRequest $request,
		array $scope,
		?array $cursor,
		int $limit,
	): array
	{
		$draftCursor = $this->streamCursor($cursor, ConversationListCursor::ROW_DRAFT);
		$draftIds = $this->repository->findStandaloneDraftPage(
			$request->mailboxId,
			$userId,
			$scope['dirMd5List'],
			$draftCursor,
			$limit,
		);
		$drafts = $this->draftRepository->findActiveMailDraftsByIds($userId, $draftIds);
		$rows = [];
		foreach ($draftIds as $draftId)
		{
			$draft = $drafts[$draftId] ?? null;
			if ($draft === null)
			{
				continue;
			}

			$view = $draft['view'];
			$rows[] = [
				'item' => ConversationSummary::forDraft(
					$draftId,
					$view,
					(string)$view['subject'],
					(string)$view['bodyPreview'],
					$this->buildDraftParticipants($view),
					$draft['updatedAt']->format(DATE_ATOM),
					$scope['actions'],
					$this->buildVersion($draftId, 1, 0, (int)$view['revision']),
				),
				'sortDate' => $draft['updatedAt']->getTimestamp(),
				'sortRank' => 1,
				'sortId' => $draftId,
				'cursorRow' => ConversationListCursor::ROW_DRAFT,
			];
		}

		return $rows;
	}

	/**
	 * Folders the summary is computed over, and the group mutations the context allows.
	 *
	 * @param array<string, array{md5: string, name: string, isSpam: bool, isTrash: bool, isDraft: bool,
	 *     isOutcome: bool}> $folders
	 * @return array{dirMd5List: string[], itemDirMd5List: string[], isDrafts: bool,
	 *     actions: string[]}|null null for a context
	 *         this page does not serve, so the caller keeps its plain list
	 */
	private function resolveScope(ConversationListRequest $request, array $folders): ?array
	{
		if ($folders === [])
		{
			return null;
		}

		$listedFolders = array_filter(
			$folders,
			static fn(array $folder): bool => !$folder['isSpam'] && !$folder['isTrash'],
		);
		if ($listedFolders === [])
		{
			return null;
		}
		$itemFolders = $request->withDrafts
			? $listedFolders
			: array_filter($listedFolders, static fn(array $folder): bool => !$folder['isDraft']);
		$itemDirMd5List = array_values(array_column($itemFolders, 'md5'));

		if ($request->virtualFolder !== null)
		{
			return $request->virtualFolder === MessageFolder::VIRTUAL_ALL_MESSAGES
				? [
					'dirMd5List' => array_values(array_column($listedFolders, 'md5')),
					'itemDirMd5List' => $itemDirMd5List,
					'isDrafts' => false,
					// Several physical folders at once: a group mutation of one of them would
					// silently touch the rest.
					'actions' => [],
				]
				: null;
		}

		$folder = $listedFolders[(string)$request->folder] ?? null;
		if ($folder === null)
		{
			return null;
		}

		return $folder['isDraft']
			? [
				'dirMd5List' => array_values(array_column($listedFolders, 'md5')),
				'itemDirMd5List' => $itemDirMd5List,
				'isDrafts' => true,
				'actions' => $this->actionPolicy->availableActions($folder),
			]
			: [
				'dirMd5List' => [$folder['md5']],
				'itemDirMd5List' => $itemDirMd5List,
				'isDrafts' => false,
				'actions' => $this->actionPolicy->availableActions($folder),
			];
	}

	/** Grouping keeps one order of its own, so any other sorting is served by the plain list. */
	private function isSupportedSort(array $sort): bool
	{
		if ($sort === [])
		{
			return true;
		}

		return in_array(mb_strtolower((string)($sort['field'] ?? '')), self::SORT_FIELDS, true)
			&& mb_strtolower((string)($sort['direction'] ?? 'desc')) === 'desc';
	}

	/**
	 * Settings the page reports (API-01).
	 *
	 * A request for the grid names no platform, and the onboarding tour is a mark of one client, so
	 * the reported mark is the mobile one: today the mobile client is the only one that shows the
	 * tour. A client with a tour of its own reads `mail.api.messageconversation.getSettings` for its
	 * own platform instead of this field.
	 *
	 * @return array{enabled: bool, onboardingSeen: bool, featureAvailable: bool}
	 */
	private function reportSettings(ConversationSettings $settings): array
	{
		return [
			'enabled' => $settings->enabled,
			'onboardingSeen' => $settings->onboardingSeen,
			'featureAvailable' => $settings->featureAvailable,
		];
	}

	/**
	 * Bound of one of the two ordered streams of the page. The streams are ordered by the same date
	 * and are told apart by the kind of row, so the bound of the stream the cursor did not come from
	 * has no identifier of its own: it either covers the whole moment of the cursor or none of it.
	 *
	 * @param array{date: DateTime, id: int, row: string}|null $cursor
	 * @return array{date: DateTime, id: int}|null
	 */
	private function streamCursor(?array $cursor, string $row): ?array
	{
		if ($cursor === null)
		{
			return null;
		}
		if ($cursor['row'] === $row)
		{
			return ['date' => $cursor['date'], 'id' => $cursor['id']];
		}

		// Conversations come before drafts within one moment: an identifier below every real one
		// leaves the moment behind, an identifier above every real one keeps the whole of it.
		return [
			'date' => $cursor['date'],
			'id' => $row === ConversationListCursor::ROW_CONVERSATION ? 0 : PHP_INT_MAX,
		];
	}

	/**
	 * Newest first; within one moment a conversation stands before a draft, and the larger
	 * identifier before the smaller one. The cursor of the page repeats this order exactly.
	 *
	 * @param array{sortDate: int, sortRank: int, sortId: int} $first
	 * @param array{sortDate: int, sortRank: int, sortId: int} $second
	 */
	private function rowOrder(array $first, array $second): int
	{
		return [$second['sortDate'], $first['sortRank'], $second['sortId']]
			<=> [$first['sortDate'], $second['sortRank'], $first['sortId']];
	}

	private function readSubject(?array $messageRow): string
	{
		return (string)($messageRow['SUBJECT'] ?? '');
	}

	private function buildPreview(?array $messageRow): string
	{
		$plainBody = trim((string)preg_replace(
			'/\s+/u',
			' ',
			strip_tags(html_entity_decode((string)($messageRow['BODY_PREVIEW'] ?? ''), ENT_QUOTES | ENT_HTML5)),
		));

		return mb_substr($plainBody, 0, self::PREVIEW_LENGTH);
	}

	/**
	 * Participants of the summary: the addresses of its newest available element, deduplicated by
	 * mailbox address.
	 *
	 * @return array<int, array{name: string, email: string}>
	 */
	private function buildParticipants(?array $messageRow): array
	{
		if ($messageRow === null)
		{
			return [];
		}

		$participants = [];
		foreach ([$messageRow['FIELD_FROM'] ?? '', $messageRow['FIELD_TO'] ?? ''] as $field)
		{
			foreach (MessageLoader::buildContactList($field) as $contact)
			{
				$email = mb_strtolower($contact->email);
				if ($email === '' || isset($participants[$email]) || count($participants) >= self::PARTICIPANTS_LIMIT)
				{
					continue;
				}

				$participants[$email] = ['name' => (string)$contact->name, 'email' => (string)$contact->email];
			}
		}

		return array_values($participants);
	}

	/**
	 * @return array<int, array{name: string, email: string}>
	 */
	private function buildDraftParticipants(array $draftView): array
	{
		$contacts = array_merge([$draftView['sender'] ?? null], $draftView['recipients'] ?? []);
		$participants = [];
		foreach (array_filter($contacts, 'is_array') as $contact)
		{
			$email = mb_strtolower((string)($contact['email'] ?? ''));
			if ($email === '' || isset($participants[$email]) || count($participants) >= self::PARTICIPANTS_LIMIT)
			{
				continue;
			}

			$participants[$email] = ['name' => (string)($contact['name'] ?? ''), 'email' => (string)$contact['email']];
		}

		return array_values($participants);
	}

	/**
	 * Composition of the row. The expansion of that row answers with the very same value, so the
	 * two are built in one place.
	 */
	private function buildVersion(
		int $rowId,
		int $messageCount,
		int $representativeMessageId,
		int $draftCount,
		int $revision = 0,
		string $draftMembershipFingerprint = '',
	): string
	{
		return ConversationVersion::of(
			$rowId,
			$messageCount,
			$representativeMessageId,
			$draftCount,
			$revision,
			$draftMembershipFingerprint,
		);
	}
}
