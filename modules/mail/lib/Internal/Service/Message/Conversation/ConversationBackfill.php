<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Message\Conversation;

use Bitrix\Mail\Helper\MessageConversationStepper;
use Bitrix\Mail\Internal\Repository\MessageConversationListRepository;
use Bitrix\Mail\Internal\Repository\MessageConversationRepository;
use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Main\Application;
use Bitrix\Main\Result;

/**
 * Keeps the conversation projection in step with the closure.
 *
 * Three callers use it. The synchronization of a letter projects that one letter as soon as its
 * closure is saved. The background pass of {@see \Bitrix\Mail\Helper\MessageConversationStepper}
 * walks a whole mailbox in portions and decides whether it may group its list. The deletion paths of
 * a letter and of a mailbox drop what the projection must not keep.
 *
 * Nothing here ever throws: the callers are the central write path of the module, and a read model
 * must not be able to break the delivery of mail. A failure is recorded instead, and readiness is
 * taken back; the list then falls back to the plain one, which is the honest answer while the
 * projection is behind. Hiding an unprojected letter from a grouped list would not be.
 *
 * Every method is called outside a transaction on purpose: {@see ConversationIndexer} owns its own
 * one and its retry of a unique conflict is built on that.
 */
class ConversationBackfill
{
	/** Messages one portion of the pass accounts for. */
	public const PORTION_SIZE = 100;
	/** Messages whose conversations a placement mutation refreshes in one transaction. */
	private const PLACEMENT_REFRESH_PORTION = 500;

	private const UNEXPECTED_ERROR = 'MAIL_CONVERSATION_UNEXPECTED_FAILURE';
	private const MESSAGE_GONE = 0;

	public function __construct(
		private readonly ConversationIndexer $indexer = new ConversationIndexer(),
		private readonly MessageConversationRepository $repository = new MessageConversationRepository(),
		private readonly MessageConversationListRepository $listRepository = new MessageConversationListRepository(),
		private readonly ConversationDiagnostics $diagnostics = new ConversationDiagnostics(),
	)
	{
	}

	/**
	 * Closes grouped reads before a placement mutation can make activity rows stale.
	 *
	 * The returned value must be passed to {@see finishPlacementMutation()}. A crash between the two
	 * calls leaves readiness disabled, so the plain list is used until the stepper rebuilds the projection: the
	 * pass takes the mailbox up once the claim has outlived any request.
	 */
	public function beginPlacementMutation(int $mailboxId): ?string
	{
		return $this->listRepository->beginProjectionMutation($mailboxId);
	}

	/**
	 * Restores readiness only after all affected activity rows were replaced successfully.
	 *
	 * @param int[] $messageIds
	 */
	public function finishPlacementMutation(
		int $mailboxId,
		array $messageIds,
		?string $claim,
		bool $refreshComplete = true,
	): void
	{
		if (!$refreshComplete)
		{
			$this->cancelPlacementMutation($mailboxId, $claim);

			return;
		}

		try
		{
			// Every portion is a transaction of its own, so a large operation does not hold the dates of the whole
			// mailbox at once; the claim keeps the readiness taken until the last one.
			$result = new Result();
			foreach (array_chunk($messageIds, self::PLACEMENT_REFRESH_PORTION) as $portion)
			{
				$result = $this->indexer->refreshActivitiesForMessages($portion, $mailboxId);
				if (!$result->isSuccess())
				{
					break;
				}
			}
			if (
				$result->isSuccess()
				&& $claim !== null
				&& $this->listRepository->finishProjectionMutation($mailboxId, $claim)
			)
			{
				return;
			}
		}
		catch (\Throwable)
		{
		}

		$this->cancelPlacementMutation($mailboxId, $claim);
	}

	private function cancelPlacementMutation(int $mailboxId, ?string $claim): void
	{
		if ($this->listRepository->cancelProjectionMutation($mailboxId, $claim))
		{
			MessageConversationStepper::bind();
		}
	}

	/**
	 * Projects the message whose closure has just been saved, before the list of the client is told
	 * to refresh itself.
	 *
	 * @return bool whether the projection now holds the message
	 */
	public function indexMessage(int $mailboxId, int $messageId): bool
	{
		$projection = $this->index($mailboxId, $messageId);
		if ($projection !== null && $projection['complete'])
		{
			return true;
		}

		$this->suspendReadiness($mailboxId);

		return false;
	}

	/**
	 * One portion of the pass over the mailbox: every message after the cursor is projected until the
	 * portion is spent, and the cursor of the answer is where the next portion starts.
	 *
	 * Every call projects at most one bounded piece. An unfinished merge leaves the cursor before the
	 * current message, so the next Stepper execution resumes it without storing a growing frontier.
	 *
	 * @return array{lastMessageId: int, processed: int, failed: int, exhausted: bool, merged: bool}
	 */
	public function indexPortion(int $mailboxId, int $afterMessageId, int $limit = self::PORTION_SIZE): array
	{
		$limit = max(1, min($limit, self::PORTION_SIZE));
		$messageIds = $this->repository->findMessageIdsAfter($mailboxId, $afterMessageId, $limit);
		try
		{
			$batchResult = $this->indexer->indexMany($messageIds, $mailboxId, $limit);
		}
		catch (\Throwable)
		{
			$batchResult = null;
		}
		if ($batchResult !== null && $batchResult->isSuccess())
		{
			$items = $batchResult->getData()['items'] ?? null;
			if (is_array($items))
			{
				return $this->batchPortionResult($messageIds, $items, $afterMessageId, $limit);
			}
		}

		return $this->indexPortionIndividually($mailboxId, $messageIds, $afterMessageId, $limit);
	}

	/**
	 * Projects the whole closure component of the message, writing only what differs from the stored
	 * projection; see {@see ConversationIndexer::projectComponent()}. A failure is recorded and reported in
	 * `failed`, never thrown; an unexpected one accounts for the message alone, its component being unknown.
	 * A component that does not fit what is left of the limits of the step comes back `deferred` and is not
	 * written.
	 *
	 * @param int[] $largeConversationIds conversations the pass has met above `$componentMax`: their letters are
	 *     merged in portions without reading the component again
	 * @return array{rows: int, messageIds: int[], oversized: bool, failed: bool, complete: bool, deferred: bool}
	 */
	public function projectComponent(
		int $mailboxId,
		int $messageId,
		int $rowLimit,
		int $componentMax,
		?int $rowBudget = null,
		?int $messageBudget = null,
		array $largeConversationIds = [],
	): array
	{
		try
		{
			$result = $this->indexer->projectComponent(
				$mailboxId,
				$messageId,
				$rowLimit,
				$componentMax,
				$rowBudget,
				$messageBudget,
				$largeConversationIds,
			);
		}
		catch (\Throwable)
		{
			$result = [
				'rows' => 0,
				'messageIds' => [$messageId],
				'oversized' => false,
				'failed' => true,
				'complete' => true,
			];
		}
		$result += ['deferred' => false];
		if ($result['failed'])
		{
			$this->diagnostics->indexerFailed($mailboxId, $messageId, ConversationIndexer::ERROR_PROJECTION_FAILED);
		}

		return $result;
	}

	/**
	 * Letters of the batch whose projection is already what {@see projectComponent()} would write, found by a
	 * fixed number of reads for the whole batch; see {@see MessageConversationRepository::findSettledSingletonIds()}.
	 * A failure of the read answers nothing: every letter is then projected one by one.
	 *
	 * @param int[] $messageIds
	 * @return int[]
	 */
	public function findSettledMessageIds(int $mailboxId, array $messageIds): array
	{
		try
		{
			return $this->repository->findSettledSingletonIds($messageIds, $mailboxId);
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	/**
	 * Brings the activity of the conversation to what its members say; see
	 * {@see ConversationIndexer::reconcileActivities()}. A failure is recorded and reported, never thrown.
	 *
	 * @return array{rows: int, failed: bool}
	 */
	public function reconcileConversationActivity(int $mailboxId, int $conversationId): array
	{
		try
		{
			$result = $this->indexer->reconcileActivities([$conversationId], $mailboxId);
		}
		catch (\Throwable)
		{
			$result = ['rows' => 0, 'failed' => true];
		}
		if ($result['failed'])
		{
			$this->diagnostics->indexerFailed($mailboxId, 0, ConversationIndexer::ERROR_PROJECTION_FAILED);
		}

		return $result;
	}

	/**
	 * @param int[] $messageIds
	 * @return array{lastMessageId: int, processed: int, failed: int, exhausted: bool, merged: bool}
	 */
	private function indexPortionIndividually(
		int $mailboxId,
		array $messageIds,
		int $afterMessageId,
		int $limit,
	): array
	{
		$lastMessageId = $afterMessageId;
		$processed = 0;
		$failed = 0;
		$merged = false;
		foreach ($messageIds as $messageId)
		{
			$remainingBudget = $limit - $processed;
			if ($remainingBudget <= 0)
			{
				break;
			}

			$projection = $this->index($mailboxId, $messageId, $remainingBudget);
			if ($projection === null)
			{
				$failed++;
				$lastMessageId = $messageId;

				continue;
			}
			$processed += $projection['processed'];
			$merged = $merged || $projection['merged'];
			if (!$projection['complete'])
			{
				break;
			}

			$lastMessageId = $messageId;
			if ($processed >= $limit)
			{
				break;
			}
		}

		return [
			'lastMessageId' => $lastMessageId,
			'processed' => $processed,
			'failed' => $failed,
			'exhausted' => $lastMessageId === ($messageIds[count($messageIds) - 1] ?? $afterMessageId)
				&& count($messageIds) < $limit,
			'merged' => $merged,
		];
	}

	/**
	 * @param int[] $messageIds
	 * @param array<int, array{messageId: int, complete: bool, merged: bool, processed: int}> $items
	 * @return array{lastMessageId: int, processed: int, failed: int, exhausted: bool, merged: bool}
	 */
	private function batchPortionResult(array $messageIds, array $items, int $afterMessageId, int $limit): array
	{
		$lastMessageId = $afterMessageId;
		$processed = 0;
		$merged = false;
		foreach ($items as $projection)
		{
			$messageId = (int)($projection['messageId'] ?? 0);
			$processed += (int)($projection['processed'] ?? 0);
			$merged = $merged || (bool)($projection['merged'] ?? false);
			if (!(bool)($projection['complete'] ?? false))
			{
				break;
			}

			$lastMessageId = $messageId;
			if ($processed >= $limit)
			{
				break;
			}
		}

		return [
			'lastMessageId' => $lastMessageId,
			'processed' => $processed,
			'failed' => 0,
			'exhausted' => $lastMessageId === ($messageIds[count($messageIds) - 1] ?? $afterMessageId)
				&& count($messageIds) < $limit,
			'merged' => $merged,
		];
	}

	/**
	 * One portion of what the projection must not keep: a member whose message row is gone is dropped
	 * and what is left of its conversation is split into the components it really consists of, and a
	 * conversation without members at all is deleted. Once those are done, the activity rows of
	 * conversations and folders that vanished are deleted within what is left of the limit; no other
	 * activity row is touched.
	 *
	 * A conversation too large to split in one portion is dropped member by member within the limit of the
	 * portions, before anything else; its letters are projected anew by the walk that follows. The
	 * conversations still to drop, the position of the search for stale members and for empty conversations and
	 * the position of the walk over the activity travel in the cursor, which the caller passes to the next
	 * portion: the mailbox is searched once per cleanup, not once per portion. A member that goes stale behind
	 * the cursor is not lost: the check of the whole mailbox counts it and keeps readiness back.
	 *
	 * `removed` counts every row of the projection the portion wrote: the members dropped, the conversations
	 * split, created or deleted and their activity rows, so the pace of the pass holds for the cleanup too.
	 *
	 * @param array{dismantle?: int[], activity?: array, members?: int, membersDone?: bool, conversations?: int,
	 *     conversationsDone?: bool} $cursor the cursor of the previous portion of the cleanup
	 * @return array{removed: int, failed: int, exhausted: bool, cursor: array{dismantle: int[], activity: array,
	 *     members: int, membersDone: bool, conversations: int, conversationsDone: bool}}
	 */
	public function prunePortion(int $mailboxId, int $limit = self::PORTION_SIZE, array $cursor = []): array
	{
		$limit = max(1, $limit);
		$next = [
			'dismantle' => array_values(array_map('intval', (array)($cursor['dismantle'] ?? []))),
			'activity' => (array)($cursor['activity'] ?? []),
			'members' => (int)($cursor['members'] ?? 0),
			'membersDone' => (bool)($cursor['membersDone'] ?? false),
			'conversations' => (int)($cursor['conversations'] ?? 0),
			'conversationsDone' => (bool)($cursor['conversationsDone'] ?? false),
		];
		$removed = 0;
		$failed = 0;

		if ($next['dismantle'] !== [])
		{
			$removed = $this->dismantle($mailboxId, $next['dismantle'], $limit, $failed);
			if ($next['dismantle'] !== [] || $removed >= $limit)
			{
				return ['removed' => $removed, 'failed' => $failed, 'exhausted' => false, 'cursor' => $next];
			}
		}

		if (!$next['membersDone'])
		{
			$budget = $limit - $removed;
			$messageIds = $this->repository->findStaleMemberMessageIds($mailboxId, $budget, $next['members']);
			$removal = $this->removeMembers($mailboxId, $messageIds, true);
			$removed += $removal['rows'];
			$failed += $removal['failed'];
			$next['dismantle'] = $removal['dismantle'];
			$next['members'] = $messageIds === [] ? $next['members'] : max($messageIds);
			// A batch that could not be removed is passed over too: the same rows would come back forever.
			$next['membersDone'] = count($messageIds) < $budget;
			if ($next['dismantle'] !== [] || !$next['membersDone'] || $removed >= $limit)
			{
				return ['removed' => $removed, 'failed' => $failed, 'exhausted' => false, 'cursor' => $next];
			}
		}

		if (!$next['conversationsDone'])
		{
			$budget = $limit - $removed;
			$emptied = $this->deleteEmptyConversations($mailboxId, $budget, $next['conversations'], $failed);
			$removed += $emptied['rows'];
			$next['conversations'] = $emptied['after'];
			$next['conversationsDone'] = $emptied['done'];
			if (!$next['conversationsDone'] || $removed >= $limit)
			{
				return ['removed' => $removed, 'failed' => $failed, 'exhausted' => false, 'cursor' => $next];
			}
		}

		// The vanished rows share the limit of the portion with what was removed before them.
		$vanished = $this->deleteVanishedActivities($mailboxId, $limit - $removed, $next['activity']);
		$removed += $vanished['deleted'];
		$failed += $vanished['failed'];
		$next['activity'] = $vanished['cursor'];

		return ['removed' => $removed, 'failed' => $failed, 'exhausted' => $vanished['exhausted'], 'cursor' => $next];
	}

	/**
	 * Drops the members of the conversations to dismantle within the limit, then each conversation once it has
	 * none; what is done leaves the list.
	 *
	 * @param int[] $conversationIds
	 * @return int rows deleted
	 */
	private function dismantle(int $mailboxId, array &$conversationIds, int $limit, int &$failed): int
	{
		$removed = 0;
		while ($conversationIds !== [] && $removed < $limit)
		{
			$conversationId = $conversationIds[0];
			try
			{
				$deleted = $this->repository->deleteConversationMembersPortion(
					$conversationId,
					$mailboxId,
					$limit - $removed,
				);
				$removed += $deleted;
				if ($deleted > 0 && $removed >= $limit)
				{
					break;
				}
				$removed += $this->repository->deleteConversationRowsIfEmpty($conversationId, $mailboxId);
			}
			catch (\Throwable)
			{
				$this->diagnostics->indexerFailed($mailboxId, 0, self::UNEXPECTED_ERROR);
				$failed++;
			}
			array_shift($conversationIds);
		}

		return $removed;
	}

	/**
	 * What the projection of the mailbox is missing and holds too much of.
	 *
	 * With the upper bound of the pass, the unprojected messages above it are not counted as missing: the pass
	 * leaves them to the inline projection (MAIL-DEBT-1069).
	 *
	 * @return array{pending: int, stale: int}
	 */
	public function reconcile(int $mailboxId, ?int $maxMessageId = null): array
	{
		return [
			'pending' => $this->repository->countUnprojectedMessages($mailboxId, $maxMessageId),
			'stale' => $this->repository->countStaleMembers($mailboxId),
		];
	}

	/**
	 * Marks the mailbox as walked by the pass. A failed inline projection, a failed removal or a placement
	 * mutation replaces the mark meanwhile, and {@see completePass()} then does not set readiness over it.
	 *
	 * @return string the mark to pass to {@see completePass()}
	 */
	public function beginPass(int $mailboxId): string
	{
		return $this->listRepository->beginProjectionPass($mailboxId);
	}

	/**
	 * Ends the pass over the mailbox: the check decides, not the pass itself. Grouping is allowed only
	 * when nothing failed, nothing is missing and nothing is left over.
	 *
	 * @param int $failedCount messages the pass could not project
	 * @param int|null $maxMessageId upper bound of the pass; messages above it are left to the inline path
	 * @param string|null $passMark the mark of {@see beginPass()}; readiness replaces only that mark, so the
	 *     inline projection that failed above the upper bound or a mutation still running keeps the mailbox
	 *     not ready
	 * @return bool whether the mailbox may group its list from now on
	 */
	public function completePass(
		int $mailboxId,
		int $failedCount,
		?int $maxMessageId = null,
		?string $passMark = null,
	): bool
	{
		$counters = $this->reconcile($mailboxId, $maxMessageId);
		$ready = $failedCount === 0 && $counters['pending'] === 0 && $counters['stale'] === 0;

		if ($ready && $passMark !== null)
		{
			$ready = $this->listRepository->completeProjectionPass($mailboxId, $passMark);
		}
		elseif ($ready)
		{
			$this->listRepository->setProjectionReady($mailboxId, true);
		}
		else
		{
			$this->listRepository->setProjectionReady($mailboxId, false);
		}
		$this->diagnostics->passFinished(
			$mailboxId,
			$counters['pending'],
			$counters['stale'],
			$failedCount,
			$ready,
		);

		return $ready;
	}

	/** Whether the mailbox is already allowed to group its list. */
	public function isReady(int $mailboxId): bool
	{
		return $this->listRepository->isProjectionReady($mailboxId);
	}

	/**
	 * Active IMAP mailboxes after the cursor, in ascending order: the order the pass walks the portal
	 * in.
	 *
	 * @return int[]
	 */
	public function findMailboxIdsAfter(int $afterMailboxId, int $limit): array
	{
		$rows = MailboxTable::query()
			->setSelect(['ID'])
			->where('ID', '>', $afterMailboxId)
			->where('ACTIVE', 'Y')
			->where('SERVER_TYPE', 'imap')
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * The first active IMAP mailbox after the cursor that the pass still has to walk: one without readiness
	 * (none, `N`, a mark that no longer matches). A mailbox held by a placement mutation is left to it, unless
	 * the claim of the mutation has outlived any request: then the request broke off and nothing else would
	 * give the mailbox back. Only reads.
	 *
	 * @param int[] $excludedIds mailboxes this round has already given up on
	 */
	public function findMailboxNeedingPass(int $afterMailboxId, array $excludedIds = []): ?int
	{
		return $this->findFirstMailbox(
			$afterMailboxId,
			$excludedIds,
			'NOT EXISTS (' . $this->readinessSql(
				"r.VALUE LIKE 'Y:%' OR " . $this->listRepository->liveClaimSql('r.VALUE', time()),
			) . ')',
		);
	}

	/**
	 * Whether the pass may go on walking the mailbox: it still exists, is active and is an IMAP one. A mailbox
	 * switched off or deleted in the middle of its walk is left without readiness.
	 */
	public function isMailboxWalkable(int $mailboxId): bool
	{
		return MailboxTable::query()
			->setSelect(['ID'])
			->where('ID', $mailboxId)
			->where('ACTIVE', 'Y')
			->where('SERVER_TYPE', 'imap')
			->setLimit(1)
			->fetch() !== false
		;
	}

	/** The largest identifier of a message of the mailbox, 0 when it has none. */
	public function findMaxMessageId(int $mailboxId): int
	{
		$row = MailMessageTable::query()
			->setSelect(['ID'])
			->where('MAILBOX_ID', $mailboxId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row === false ? 0 : (int)$row['ID'];
	}

	/**
	 * Messages of the mailbox after the given identifier, in ascending order.
	 *
	 * @return int[]
	 */
	public function findMessageIdsAfter(int $mailboxId, int $afterMessageId, int $limit): array
	{
		return $this->repository->findMessageIdsAfter($mailboxId, $afterMessageId, $limit);
	}

	/**
	 * @param int[] $excludedIds
	 */
	private function findFirstMailbox(int $afterMailboxId, array $excludedIds, string $condition): ?int
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$excludedIds = array_values(array_filter(array_map('intval', $excludedIds), static fn(int $id) => $id > 0));

		$row = $connection->query(
			'SELECT m.ID FROM ' . $helper->quote(MailboxTable::getTableName()) . ' m'
			. ' WHERE m.ID > ' . max(0, $afterMailboxId)
			. " AND m.ACTIVE = 'Y' AND m.SERVER_TYPE = 'imap'"
			. ($excludedIds === [] ? '' : ' AND m.ID NOT IN (' . implode(', ', $excludedIds) . ')')
			. ' AND ' . $condition
			. ' ORDER BY m.ID ASC LIMIT 1',
		)->fetch();

		return $row === false ? null : (int)$row['ID'];
	}

	/** Subquery for the readiness mark of the mailbox `m` whose value matches the condition over `r.VALUE`. */
	private function readinessSql(string $valueCondition): string
	{
		$helper = Application::getConnection()->getSqlHelper();

		return 'SELECT 1 FROM ' . $helper->quote(MailEntityOptionsTable::getTableName()) . ' r'
			. ' WHERE r.MAILBOX_ID = m.ID'
			. " AND r.ENTITY_TYPE = '" . MailEntityOptionsTable::MAILBOX_TYPE_NAME . "'"
			. " AND r.PROPERTY_NAME = '" . MessageConversationListRepository::PROJECTION_READY_PROPERTY . "'"
			. ' AND (' . $valueCondition . ')';
	}

	/**
	 * Drops messages that have just been deleted for good. Each of them takes the check of its own
	 * conversation with it: what is left of the conversation is split into the components it really
	 * consists of.
	 *
	 * Every path that deletes the row of a message for good has to call this, and to call it after the
	 * deletion: while the row is stored it still connects the closure, and the rest of the conversation
	 * would be read back as one component. The only callers that must not are the ones dropping the
	 * whole mailbox: the deleted-mailbox collector answers for those in bounded pages.
	 *
	 * @param int[] $messageIds
	 */
	public function removeMessages(int $mailboxId, array $messageIds): void
	{
		$this->removeMembers($mailboxId, $this->membersAmong($messageIds));
	}

	/**
	 * The same for a caller that no longer knows which mailbox the messages belonged to: their rows are
	 * already gone, and the projection is what still names it.
	 *
	 * @param int[] $messageIds
	 */
	public function removeDeletedMessages(array $messageIds): void
	{
		foreach ($this->membersByMailbox($messageIds) as $mailboxId => $memberIds)
		{
			$this->removeMembers($mailboxId, $memberIds);
		}
	}

	/**
	 * @return array{conversationId: int, complete: bool, merged: bool, processed: int}|null
	 */
	private function index(int $mailboxId, int $messageId, int $participantLimit = self::PORTION_SIZE): ?array
	{
		try
		{
			$result = $this->indexer->index($messageId, $mailboxId, $participantLimit);
		}
		catch (\Throwable)
		{
			$this->diagnostics->indexerFailed($mailboxId, $messageId, self::UNEXPECTED_ERROR);

			return null;
		}

		if (!$result->isSuccess())
		{
			$this->diagnostics->indexerFailed($mailboxId, $messageId, $this->firstErrorCode($result));

			return null;
		}

		$data = $result->getData();

		return [
			'conversationId' => (int)($data['conversationId'] ?? self::MESSAGE_GONE),
			'complete' => (bool)($data['complete'] ?? true),
			'merged' => (bool)($data['merged'] ?? false),
			'processed' => (int)($data['processed'] ?? 0),
		];
	}

	/**
	 * No transaction is opened around the check and the deletion on purpose: a conversation that is
	 * already committed without members can never gain one, so the two statements cannot race.
	 *
	 * A failure counts as a failure of the pass, so the mailbox does not get readiness over what is left; the
	 * search then ends, as the same failure would come back.
	 *
	 * @return array{rows: int, after: int, done: bool} rows deleted, the position of the search and whether it has
	 *     reached the end of the mailbox
	 */
	private function deleteEmptyConversations(int $mailboxId, int $limit, int $after, int &$failed): array
	{
		$deleted = 0;
		try
		{
			$conversationIds = $this->repository->findEmptyConversationIds($mailboxId, $limit, $after);
			foreach ($conversationIds as $conversationId)
			{
				$deleted += $this->repository->deleteConversationRowsIfEmpty($conversationId, $mailboxId);
				$after = $conversationId;
			}
		}
		catch (\Throwable)
		{
			$this->diagnostics->indexerFailed($mailboxId, 0, self::UNEXPECTED_ERROR);
			$failed++;

			return ['rows' => $deleted, 'after' => $after, 'done' => true];
		}

		return ['rows' => $deleted, 'after' => $after, 'done' => count($conversationIds) < $limit];
	}

	/**
	 * A failure counts as a failure of the pass, so the mailbox does not get readiness over the rows left.
	 *
	 * @return array{deleted: int, failed: int, exhausted: bool, cursor: array}
	 */
	private function deleteVanishedActivities(int $mailboxId, int $limit, array $cursor): array
	{
		if ($limit <= 0)
		{
			return ['deleted' => 0, 'failed' => 0, 'exhausted' => false, 'cursor' => $cursor];
		}

		try
		{
			return ['failed' => 0] + $this->repository->deleteVanishedActivities($mailboxId, $limit, $cursor);
		}
		catch (\Throwable)
		{
			$this->diagnostics->indexerFailed($mailboxId, 0, self::UNEXPECTED_ERROR);

			// The same rows would fail again: the cleanup ends here, as a portion that removed nothing does.
			return ['deleted' => 0, 'failed' => 1, 'exhausted' => true, 'cursor' => $cursor];
		}
	}

	/**
	 * @param int[] $messageIds messages the projection holds a member of
	 * @param bool $deferLargeRebuild a conversation too large to split is named in `dismantle` instead of being
	 *     dropped at once
	 * @return array{removed: int, rows: int, failed: int, dismantle: int[]} `rows` - every row of the projection
	 *     the removal wrote, the rebuild of the affected conversations included
	 */
	private function removeMembers(int $mailboxId, array $messageIds, bool $deferLargeRebuild = false): array
	{
		if ($messageIds === [])
		{
			return ['removed' => 0, 'rows' => 0, 'failed' => 0, 'dismantle' => []];
		}

		try
		{
			$result = $deferLargeRebuild
				? $this->indexer->removeManyDeferringLargeRebuild($messageIds, $mailboxId)
				: $this->indexer->removeMany($messageIds, $mailboxId)
			;
		}
		catch (\Throwable)
		{
			$result = null;
		}

		if ($result !== null && $result->isSuccess())
		{
			if ((bool)($result->getData()['rebuildRequired'] ?? false))
			{
				$this->suspendReadiness($mailboxId);
				MessageConversationStepper::bind();
			}

			$removed = (int)($result->getData()['removed'] ?? count($messageIds));

			return [
				'removed' => $removed,
				'rows' => (int)($result->getData()['rows'] ?? $removed),
				'failed' => 0,
				'dismantle' => array_map('intval', (array)($result->getData()['dismantle'] ?? [])),
			];
		}

		$errorCode = $result === null ? self::UNEXPECTED_ERROR : $this->firstErrorCode($result);
		$this->diagnostics->indexerFailed($mailboxId, $messageIds[0], $errorCode);
		$this->suspendReadiness($mailboxId);
		MessageConversationStepper::bind();

		return ['removed' => 0, 'rows' => 0, 'failed' => count($messageIds), 'dismantle' => []];
	}

	/**
	 * The messages of the batch the projection really holds. A batch it holds none of - the letters of
	 * a mailbox the pass has never walked, above all - then costs one query instead of a transaction
	 * per letter. A projection that cannot be read at all is answered with the whole batch, so the
	 * removal itself reports what it could not do.
	 *
	 * @param int[] $messageIds
	 * @return int[]
	 */
	private function membersAmong(array $messageIds): array
	{
		$messageIds = $this->identifiersOf($messageIds);
		if ($messageIds === [])
		{
			return [];
		}

		try
		{
			return array_keys($this->repository->findMemberships($messageIds));
		}
		catch (\Throwable)
		{
			return $messageIds;
		}
	}

	/**
	 * @param int[] $messageIds
	 * @return array<int, int[]> messages the projection holds a member of, by the mailbox it names
	 */
	private function membersByMailbox(array $messageIds): array
	{
		$messageIds = $this->identifiersOf($messageIds);
		if ($messageIds === [])
		{
			return [];
		}

		try
		{
			$memberships = $this->repository->findMemberships($messageIds);
		}
		catch (\Throwable)
		{
			// Neither the mailbox nor the message can be named here: the projection is what would name them.
			$this->diagnostics->indexerFailed(0, 0, self::UNEXPECTED_ERROR);

			return [];
		}

		$grouped = [];
		foreach ($memberships as $messageId => $membership)
		{
			$grouped[$membership['mailboxId']][] = $messageId;
		}

		return $grouped;
	}

	/**
	 * @param int[] $messageIds
	 * @return int[]
	 */
	private function identifiersOf(array $messageIds): array
	{
		$messageIds = array_map('intval', $messageIds);

		return array_values(array_unique(array_filter(
			$messageIds,
			static fn(int $messageId): bool => $messageId > 0,
		)));
	}

	private function suspendReadiness(int $mailboxId): void
	{
		try
		{
			$this->listRepository->setProjectionReady($mailboxId, false);
		}
		catch (\Throwable)
		{
			// The projection is already behind; a failed write of the mark adds nothing to that.
		}
	}

	private function firstErrorCode(Result $result): string
	{
		$errors = $result->getErrors();

		return $errors === [] ? self::UNEXPECTED_ERROR : (string)$errors[0]->getCode();
	}
}
