<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Message\Conversation;

use Bitrix\Mail\Internal\Repository\ConversationConcurrentChangeException;
use Bitrix\Mail\Internal\Repository\ConversationProjectionException;
use Bitrix\Mail\Internal\Repository\MessageConversationRepository;
use Bitrix\Main\Application;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Projects the closure of a mailbox onto conversations: one conversation per connected component of
 * messages, one conversation per message.
 *
 * Transaction contract: every public method owns its transaction and must not be called from inside
 * another one. A nested transaction of Bitrix is a savepoint whose rollback is reported as an error
 * ("Nested rollbacks are unsupported"), which would break the bounded retry of {@see self::index()};
 * and the transaction level of the connection is not readable, so an outer transaction cannot be
 * detected here.
 */
class ConversationIndexer
{
	public const ERROR_PROJECTION_FAILED = 'MAIL_CONVERSATION_PROJECTION_FAILED';
	public const ERROR_UNIQUE_CONFLICT = 'MAIL_CONVERSATION_UNIQUE_CONFLICT';
	public const ERROR_MESSAGE_NOT_REMOVED = 'MAIL_CONVERSATION_MESSAGE_NOT_REMOVED';

	private const MAX_WRITE_ATTEMPTS = 3;
	public const MAX_PARTICIPANTS_PER_CALL = 100;

	public function __construct(
		private readonly MessageConversationRepository $repository = new MessageConversationRepository(),
		private readonly ConversationDiagnostics $diagnostics = new ConversationDiagnostics(),
	)
	{
	}

	/**
	 * Incrementally joins the message to its projected neighbours. One call moves at most
	 * {@see self::MAX_PARTICIPANTS_PER_CALL} existing members; repeating calls converge on the same
	 * canonical conversation without materializing the connected component in PHP.
	 *
	 * `getData()` holds `conversationId`, `complete`, `merged` and `processed`. `complete=false` asks
	 * the background pass to repeat the message; `merged=true` asks it to make another stable pass.
	 *
	 * Must not be called from inside a transaction, see the class contract.
	 * `getData()` holds `rebuildRequired`: the caller must suspend grouping and bind the background
	 * pass when the affected conversation was too large to split inline.
	 */
	public function index(
		int $messageId,
		int $mailboxId,
		int $participantLimit = self::MAX_PARTICIPANTS_PER_CALL,
	): Result
	{
		$participantLimit = max(1, min($participantLimit, self::MAX_PARTICIPANTS_PER_CALL));
		$result = new Result();
		$lastConflict = null;
		for ($attempt = 1; $attempt <= self::MAX_WRITE_ATTEMPTS; $attempt++)
		{
			if (!$this->repository->isMessageStored($messageId, $mailboxId))
			{
				return $result->setData([
					'conversationId' => null,
					'complete' => true,
					'merged' => false,
					'processed' => 0,
					'rows' => 0,
				]);
			}

			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$projection = $this->mergeAdjacentConversations($messageId, $mailboxId, $participantLimit);
				$connection->commitTransaction();

				return $result->setData($this->publicProjection($projection));
			}
			catch (DuplicateEntryException $exception)
			{
				// A parallel synchronization claimed one of the messages; the component is read again.
				$connection->rollbackTransaction();
				$lastConflict = $exception;
			}
			catch (ConversationProjectionException|SqlQueryException $exception)
			{
				$connection->rollbackTransaction();

				return $result->addError(
					new Error($exception->getMessage(), self::ERROR_PROJECTION_FAILED),
				);
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				throw $exception;
			}
		}

		return $result->addError(new Error($lastConflict->getMessage(), self::ERROR_UNIQUE_CONFLICT));
	}

	/**
	 * Projects one bounded backfill portion in one transaction.
	 *
	 * @param int[] $messageIds
	 */
	public function indexMany(
		array $messageIds,
		int $mailboxId,
		int $participantLimit = self::MAX_PARTICIPANTS_PER_CALL,
	): Result
	{
		$messageIds = array_values(array_unique(array_filter(
			array_map('intval', $messageIds),
			static fn(int $messageId): bool => $messageId > 0,
		)));
		$participantLimit = max(1, min($participantLimit, self::MAX_PARTICIPANTS_PER_CALL));
		$messageIds = array_slice($messageIds, 0, $participantLimit);
		$result = new Result();
		if ($messageIds === [])
		{
			return $result->setData(['items' => [], 'processed' => 0]);
		}

		$lastConflict = null;
		for ($attempt = 1; $attempt <= self::MAX_WRITE_ATTEMPTS; $attempt++)
		{
			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$storedMessageIds = $this->repository->findStoredMessageIds($messageIds, $mailboxId);
				$storedMessageLookup = array_fill_keys($storedMessageIds, true);
				$knownMemberships = $this->repository->findMemberships($storedMessageIds);
				$adjacentCandidates = $this->repository->findAdjacentMembershipCandidates(
					$storedMessageIds,
					$mailboxId,
				);
				$batchRelations = $this->repository->findRelationsAmongMessages($storedMessageIds);
				$items = [];
				$processed = 0;
				$activityMessageIds = [];
				foreach ($messageIds as $messageId)
				{
					$remainingBudget = $participantLimit - $processed;
					if ($remainingBudget <= 0)
					{
						break;
					}

					$membership = $knownMemberships[$messageId] ?? null;
					$batchAdjacent = $this->batchAdjacentMembership(
						$messageId,
						$membership,
						$adjacentCandidates,
						$batchRelations,
						$knownMemberships,
						$mailboxId,
					);
					$projection = isset($storedMessageLookup[$messageId])
						? $this->mergeAdjacentConversations(
							$messageId,
							$mailboxId,
							$remainingBudget,
							knownMembership: $membership,
							membershipIsKnown: true,
							refreshActivities: false,
							knownAdjacent: $batchAdjacent['membership'],
							adjacencyIsKnown: true,
							knownAdditionalAdjacency: $batchAdjacent['hasAnother'],
						)
						: [
							'conversationId' => null,
							'complete' => true,
							'merged' => false,
							'processed' => 0,
							'rows' => 0,
							'affectedConversationIds' => [],
							'activityMessageIds' => [],
							'conversationRedirect' => null,
						];
					foreach ($projection['activityMessageIds'] as $activityMessageId)
					{
						$activityMessageIds[$activityMessageId] = true;
					}
					if ($membership === null && $projection['conversationId'] !== null)
					{
						$knownMemberships[$messageId] = [
							'conversationId' => $projection['conversationId'],
							'mailboxId' => $mailboxId,
						];
					}
					if ($projection['conversationRedirect'] !== null)
					{
						[$sourceId, $targetId] = $projection['conversationRedirect'];
						$this->redirectBatchConversation(
							$sourceId,
							$targetId,
							$knownMemberships,
							$adjacentCandidates,
						);
					}
					$items[] = ['messageId' => $messageId, ...$this->publicProjection($projection)];
					$processed += $projection['processed'];
					if (!$projection['complete'])
					{
						break;
					}
				}
				$this->repository->updateConversationActivitiesForMessages(
					array_keys($activityMessageIds),
					$mailboxId,
				);

				$connection->commitTransaction();

				return $result->setData(['items' => $items, 'processed' => $processed]);
			}
			catch (DuplicateEntryException $exception)
			{
				$connection->rollbackTransaction();
				$lastConflict = $exception;
			}
			catch (ConversationProjectionException|SqlQueryException $exception)
			{
				$connection->rollbackTransaction();

				return $result->addError(
					new Error($exception->getMessage(), self::ERROR_PROJECTION_FAILED),
				);
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				throw $exception;
			}
		}

		return $result->addError(new Error($lastConflict->getMessage(), self::ERROR_UNIQUE_CONFLICT));
	}

	/**
	 * Projects the whole closure component of the message at once: the resulting conversation, its members
	 * and its activity are worked out first, and only what differs from the stored projection is written.
	 * No temporary conversation is created, an unchanged component writes nothing, and an activity row is
	 * written only when its value or the set of rows changes.
	 *
	 * The component is processed whole even when it alone exceeds the row limit of a step; `oversized` tells
	 * the caller to compensate with a pause. A component larger than `$componentMax` messages is not
	 * materialized: the message is merged incrementally in a portion of at most `$rowLimit` members, as the
	 * inline path does, and `complete=false` asks the caller to repeat it. The activity rows of the moved members
	 * depend on their folders, so such a portion may also go above `$rowLimit`; `oversized` then says so too.
	 *
	 * One component of one mailbox is one transaction. Must not be called from inside a transaction, see the
	 * class contract.
	 *
	 * A step that has already projected something passes what is left of its limits: a component that would
	 * take more messages or rows than that is not written at all and comes back `deferred`, so the step ends
	 * within its limits and the next one starts with that component. The portion of a merge above
	 * `$componentMax` is bounded by what is left of the rows.
	 *
	 * A message of a conversation the caller already knows to be above `$componentMax` - or a neighbour of one - is
	 * merged in portions at once, without reading its component again: otherwise every letter of such a
	 * conversation would walk the closure up to the limit, and the pass would read the conversation once a letter.
	 *
	 * @param int|null $rowBudget rows the step still may write, null when the component is the first of the step
	 * @param int|null $messageBudget messages the step still may account for, null for the first component
	 * @param int[] $largeConversationIds conversations the caller has met above `$componentMax`
	 * @return array{rows: int, messageIds: int[], oversized: bool, failed: bool, complete: bool, deferred?: true,
	 *     conversationId?: int}
	 *     `messageIds` - the messages the call accounts for: the whole component or the merged message; a failure
	 *     accounts for the whole component once it has been read, otherwise for the message alone;
	 *     `conversationId` - only after a portion of the incremental merge: the conversation it merged into, whose
	 *     activity the merge could only advance, see {@see reconcileActivities()}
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
		$rowLimit = max(1, $rowLimit);
		$componentMax = max(1, $componentMax);
		$failedIds = [$messageId];
		// A letter of a conversation known to be large is merged in portions at once, its component is not read.
		$anchorId = $this->belongsToLargeConversation($messageId, $mailboxId, $largeConversationIds)
			? $messageId
			: null
		;
		for ($attempt = 1; $anchorId === null && $attempt <= self::MAX_WRITE_ATTEMPTS; $attempt++)
		{
			$failedIds = [$messageId];
			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$componentIds = $this->repository->findConnectedMessageIds($messageId, $mailboxId, $componentMax + 1);
				if (count($componentIds) > $componentMax)
				{
					$connection->commitTransaction();
					// The merge runs its own transactions: it is called outside the try that rolls this one back.
					$anchorId = min($componentIds);
					break;
				}
				if ($messageBudget !== null && count($componentIds) > max(0, $messageBudget))
				{
					$connection->commitTransaction();

					return $this->componentResult(0, [$messageId], false, deferred: true);
				}

				if ($componentIds !== [])
				{
					$failedIds = $componentIds;
				}
				if (
					$rowBudget !== null
					&& $componentIds !== []
					&& $this->estimateComponentRows($componentIds, $mailboxId) > max(0, $rowBudget)
				)
				{
					// The step has no room for this component: nothing is written, the next step starts with it.
					$connection->commitTransaction();

					return $this->componentResult(0, [$messageId], false, deferred: true);
				}
				$rows = $componentIds === [] ? 0 : $this->writeComponent($componentIds, $mailboxId);
				if ($rowBudget !== null && $rows > max(0, $rowBudget))
				{
					// A safeguard: the component changed between the estimate and the write.
					$connection->rollbackTransaction();

					return $this->componentResult(0, [$messageId], false, deferred: true);
				}
				$connection->commitTransaction();

				return $this->componentResult($rows, $componentIds, $rows > $rowLimit);
			}
			catch (DuplicateEntryException|ConversationConcurrentChangeException)
			{
				// A parallel synchronization claimed one of the messages or changed one of the conversations;
				// the component is read again.
				$connection->rollbackTransaction();
			}
			catch (ConversationProjectionException|SqlQueryException)
			{
				$connection->rollbackTransaction();

				return $this->componentResult(0, $failedIds, false, true);
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				throw $exception;
			}
		}

		if ($anchorId === null)
		{
			return $this->componentResult(0, $failedIds, false, true);
		}
		if ($rowBudget !== null && $rowBudget <= 0)
		{
			return $this->componentResult(0, [$messageId], false, deferred: true);
		}

		try
		{
			return $this->projectComponentIncrementally(
				$messageId,
				$anchorId,
				$mailboxId,
				$rowBudget === null ? $rowLimit : min($rowLimit, $rowBudget),
			);
		}
		catch (ConversationProjectionException|SqlQueryException)
		{
			return $this->componentResult(0, [$messageId], false, true);
		}
	}

	/**
	 * Drops the message from its conversation and splits what is left into the components it really
	 * consists of. The old identifier stays with the component holding the newest message; the other
	 * components get new conversations, and an emptied conversation is deleted.
	 *
	 * Precondition: the message row is already gone from `b_mail_message`. While it is stored, it
	 * still connects the closure and the remaining messages would be read back as one component.
	 *
	 * Must not be called from inside a transaction, see the class contract.
	 */
	public function remove(int $messageId, int $mailboxId): Result
	{
		$result = new Result();
		if ($this->repository->isMessageStored($messageId, $mailboxId))
		{
			return $result->addError(new Error(
				'A conversation member is removed only after the message row itself is deleted.',
				self::ERROR_MESSAGE_NOT_REMOVED,
			));
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$rebuildRequired = $this->splitConversationOf($messageId, $mailboxId);
			$connection->commitTransaction();

			return $result->setData(['rebuildRequired' => $rebuildRequired]);
		}
		catch (ConversationProjectionException|SqlQueryException $exception)
		{
			$connection->rollbackTransaction();

			return $result->addError(new Error($exception->getMessage(), self::ERROR_PROJECTION_FAILED));
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * Drops a batch of members and rebuilds every affected conversation once.
	 *
	 * @param int[] $messageIds
	 */
	public function removeMany(array $messageIds, int $mailboxId): Result
	{
		return $this->removeMembers($messageIds, $mailboxId, false);
	}

	/**
	 * The same for the background pass, which answers for the rows it writes: a conversation too large to split
	 * here is not dropped at once but named in `dismantle`, and the caller drops it in bounded portions.
	 *
	 * @param int[] $messageIds
	 */
	public function removeManyDeferringLargeRebuild(array $messageIds, int $mailboxId): Result
	{
		return $this->removeMembers($messageIds, $mailboxId, true);
	}

	/** @param int[] $messageIds */
	private function removeMembers(array $messageIds, int $mailboxId, bool $deferLargeRebuild): Result
	{
		$messageIds = array_values(array_unique(array_filter(
			array_map('intval', $messageIds),
			static fn(int $messageId): bool => $messageId > 0,
		)));
		$result = new Result();
		if ($messageIds === [])
		{
			return $result->setData(['removed' => 0, 'rebuildRequired' => false, 'dismantle' => []]);
		}

		if ($this->repository->findStoredMessageIds($messageIds, $mailboxId) !== [])
		{
			return $result->addError(new Error(
				'Conversation members are removed only after their message rows are deleted.',
				self::ERROR_MESSAGE_NOT_REMOVED,
			));
		}

		$memberships = $this->repository->findMemberships($messageIds);
		$conversationIds = [];
		foreach ($memberships as $membership)
		{
			if ($membership['mailboxId'] !== $mailboxId)
			{
				return $result->addError(new Error(
					'A message cannot be removed from a conversation in another mailbox.',
					self::ERROR_PROJECTION_FAILED,
				));
			}
			$conversationIds[$membership['conversationId']] = true;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->repository->deleteMembers(array_keys($memberships), $mailboxId);
			$rebuildRequired = false;
			$dismantle = $deferLargeRebuild ? [] : null;
			$rows = count($memberships);
			foreach (array_keys($conversationIds) as $conversationId)
			{
				$rebuildRequired = $this->rebuildConversation($conversationId, $mailboxId, $dismantle, $rows)
					|| $rebuildRequired;
			}
			$connection->commitTransaction();

			return $result->setData([
				'removed' => count($memberships),
				'rows' => $rows,
				'rebuildRequired' => $rebuildRequired,
				'dismantle' => $dismantle ?? [],
			]);
		}
		catch (ConversationProjectionException|SqlQueryException $exception)
		{
			$connection->rollbackTransaction();

			return $result->addError(new Error($exception->getMessage(), self::ERROR_PROJECTION_FAILED));
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * Rebuilds only activity rows for placement changes that do not alter conversation membership.
	 *
	 * @param int[] $messageIds
	 */
	public function refreshActivitiesForMessages(array $messageIds, int $mailboxId): Result
	{
		$messageIds = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
		$result = new Result();
		if ($messageIds === [])
		{
			return $result;
		}

		$conversationIds = [];
		foreach ($this->repository->findMemberships($messageIds) as $membership)
		{
			if ($membership['mailboxId'] !== $mailboxId)
			{
				return $result->addError(new Error(
					'A placement cannot refresh a conversation in another mailbox.',
					self::ERROR_PROJECTION_FAILED,
				));
			}
			$conversationIds[$membership['conversationId']] = true;
		}
		if ($conversationIds === [])
		{
			return $result;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->repository->incrementConversationRevisions(array_keys($conversationIds), $mailboxId);
			$this->repository->refreshConversationActivities(array_keys($conversationIds), $mailboxId);
			$connection->commitTransaction();

			return $result;
		}
		catch (ConversationProjectionException|SqlQueryException $exception)
		{
			$connection->rollbackTransaction();

			return $result->addError(new Error($exception->getMessage(), self::ERROR_PROJECTION_FAILED));
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * @param array{conversationId: int, mailboxId: int}|null $knownMembership
	 * @return array{conversationId: int, complete: bool, merged: bool, processed: int,
	 *     affectedConversationIds: int[], activityMessageIds: int[], conversationRedirect: array{int, int}|null}
	 * @throws ConversationProjectionException
	 */
	private function mergeAdjacentConversations(
		int $messageId,
		int $mailboxId,
		int $participantLimit,
		?array $knownMembership = null,
		bool $membershipIsKnown = false,
		bool $refreshActivities = true,
		?array $knownAdjacent = null,
		bool $adjacencyIsKnown = false,
		bool $knownAdditionalAdjacency = false,
	): array
	{
		$membership = $membershipIsKnown ? $knownMembership : $this->repository->findMembership($messageId);
		if ($membership !== null && $membership['mailboxId'] !== $mailboxId)
		{
			throw new ConversationProjectionException('A message cannot be merged across mailboxes.');
		}

		$now = new DateTime();
		$currentConversationId = $membership['conversationId'] ?? null;
		$adjacent = $adjacencyIsKnown
			? $knownAdjacent
			: $this->repository->findAdjacentMembership($messageId, $mailboxId, $currentConversationId);
		if ($currentConversationId === null)
		{
			$rows = $adjacent === null ? 1 : 0;
			$conversationId = $adjacent === null
				? $this->repository->createConversation($mailboxId, $now)
				: $adjacent['conversationId'];
			if (!$adjacencyIsKnown)
			{
				$this->repository->assertConversationsBelongToMailbox([$conversationId], $mailboxId);
			}
			$written = $membershipIsKnown
				? $this->repository->upsertMembersWithKnownMemberships(
					[$messageId],
					$conversationId,
					$mailboxId,
					$now,
					$membership === null ? [] : [$messageId => $membership],
				)
				: $this->repository->upsertMembers([$messageId], $conversationId, $mailboxId, $now);
			$rows += $written;
			if ($adjacent !== null && $written > 0)
			{
				$this->repository->incrementConversationRevisions([$conversationId], $mailboxId);
				$rows++;
			}
			if ($refreshActivities)
			{
				$rows += $this->repository->updateConversationActivitiesForMessages([$messageId], $mailboxId);
			}

			return [
				'conversationId' => $conversationId,
				'complete' => $adjacencyIsKnown
					? !$knownAdditionalAdjacency
					: $this->repository->findAdjacentMembership(
						$messageId,
						$mailboxId,
						$conversationId,
					) === null,
				'merged' => false,
				'processed' => 1,
				'rows' => $rows,
				'affectedConversationIds' => [$conversationId],
				'activityMessageIds' => [$messageId],
				'conversationRedirect' => null,
			];
		}

		if ($adjacent === null)
		{
			$rows = $refreshActivities
				? $this->repository->updateConversationActivitiesForMessages([$messageId], $mailboxId)
				: 0
			;

			return [
				'conversationId' => $currentConversationId,
				'complete' => true,
				'merged' => false,
				'processed' => 1,
				'rows' => $rows,
				'affectedConversationIds' => [$currentConversationId],
				'activityMessageIds' => [$messageId],
				'conversationRedirect' => null,
			];
		}

		$adjacentConversationId = $adjacent['conversationId'];
		if (!$membershipIsKnown || !$adjacencyIsKnown)
		{
			$this->repository->assertConversationsBelongToMailbox(
				[$currentConversationId, $adjacentConversationId],
				$mailboxId,
			);
		}
		$canonicalId = min($currentConversationId, $adjacentConversationId);
		$sourceId = max($currentConversationId, $adjacentConversationId);
		$move = $this->repository->moveConversationMembers(
			$sourceId,
			$canonicalId,
			$mailboxId,
			$now,
			$participantLimit,
		);
		$deletedRows = $this->repository->deleteConversationRowsIfEmpty($sourceId, $mailboxId);
		$sourceDeleted = $deletedRows > 0;
		$rows = $move['moved'] + $deletedRows;
		if ($move['moved'] > 0)
		{
			$changedConversationIds = [$canonicalId];
			if (!$sourceDeleted)
			{
				$changedConversationIds[] = $sourceId;
			}
			$this->repository->incrementConversationRevisions($changedConversationIds, $mailboxId);
			$rows += count($changedConversationIds);
		}
		$activityMessageIds = array_values(array_unique([$messageId, ...$move['messageIds']]));
		if ($refreshActivities)
		{
			$rows += $this->repository->updateConversationActivitiesForMessages($activityMessageIds, $mailboxId);
		}

		return [
			'conversationId' => $canonicalId,
			'complete' => $sourceDeleted,
			'merged' => true,
			'processed' => max(1, $move['moved']),
			'rows' => $rows,
			'affectedConversationIds' => [$canonicalId, $sourceId],
			'activityMessageIds' => $activityMessageIds,
			'conversationRedirect' => $sourceDeleted ? [$sourceId, $canonicalId] : null,
		];
	}

	/** @throws ConversationProjectionException */
	private function splitConversationOf(int $messageId, int $mailboxId): bool
	{
		$membership = $this->repository->findMembership($messageId);
		if ($membership === null)
		{
			return false;
		}
		if ($membership['mailboxId'] !== $mailboxId)
		{
			throw new ConversationProjectionException(
				'A message cannot be removed from a conversation in another mailbox.',
			);
		}

		$conversationId = $membership['conversationId'];
		$this->repository->assertConversationsBelongToMailbox([$conversationId], $mailboxId);
		$this->repository->deleteMember($messageId);

		return $this->rebuildConversation($conversationId, $mailboxId);
	}

	/**
	 * @param int[]|null $dismantle when given, a conversation too large to split is added to it instead of
	 *     being dropped here
	 * @param int $rows grows by the rows of the projection the rebuild writes; the drop of a conversation too large
	 *     to split, which only the inline path does, is not counted
	 * @throws ConversationProjectionException
	 */
	private function rebuildConversation(
		int $conversationId,
		int $mailboxId,
		?array &$dismantle = null,
		int &$rows = 0,
	): bool
	{
		$this->repository->assertConversationsBelongToMailbox([$conversationId], $mailboxId);

		$remainingMessageIds = $this->repository->findConversationMessageIds(
			$conversationId,
			$mailboxId,
			self::MAX_PARTICIPANTS_PER_CALL + 1,
		);
		if ($remainingMessageIds === [])
		{
			$rows += $this->repository->deleteConversationRowsIfEmpty($conversationId, $mailboxId);

			return false;
		}
		if (count($remainingMessageIds) > self::MAX_PARTICIPANTS_PER_CALL)
		{
			$this->diagnostics->conversationRebuildRequired(
				$mailboxId,
				$conversationId,
				self::MAX_PARTICIPANTS_PER_CALL,
			);
			if ($dismantle !== null)
			{
				$dismantle[] = $conversationId;

				return true;
			}
			$this->repository->deleteConversationProjection($conversationId, $mailboxId);

			return true;
		}

		$components = $this->partitionMessageIds($remainingMessageIds, $mailboxId);
		$retainedComponentIndex = $this->findNewestComponentIndex($components, $mailboxId);
		$now = new DateTime();
		$affectedConversationIds = [$conversationId];
		foreach ($components as $index => $componentIds)
		{
			if ($index === $retainedComponentIndex)
			{
				// Its members already point at this conversation; only its composition has changed.
				$this->repository->incrementConversationRevisions([$conversationId], $mailboxId);
				$rows++;

				continue;
			}

			$newConversationId = $this->repository->createConversation($mailboxId, $now);
			$rows += 1 + $this->repository->upsertMembers(
				$componentIds,
				$newConversationId,
				$mailboxId,
				$now,
			);
			$affectedConversationIds[] = $newConversationId;
		}
		$rows += $this->repository->refreshConversationActivities($affectedConversationIds, $mailboxId);

		return false;
	}

	/**
	 * Whether the message belongs to one of the conversations known to be above the limit of materialization or
	 * is a neighbour of one; only reads. A failed read answers no: the component is then read as usual.
	 *
	 * @param int[] $largeConversationIds
	 */
	private function belongsToLargeConversation(int $messageId, int $mailboxId, array $largeConversationIds): bool
	{
		if ($largeConversationIds === [])
		{
			return false;
		}

		$large = array_fill_keys(array_map('intval', $largeConversationIds), true);
		try
		{
			$membership = $this->repository->findMembership($messageId);
			if ($membership !== null && $membership['mailboxId'] !== $mailboxId)
			{
				return false;
			}
			$conversationId = $membership['conversationId'] ?? null;
			if ($conversationId !== null && isset($large[$conversationId]))
			{
				return true;
			}
			$adjacent = $this->repository->findAdjacentMembership($messageId, $mailboxId, $conversationId);

			return $adjacent !== null && isset($large[$adjacent['conversationId']]);
		}
		catch (ConversationProjectionException|SqlQueryException)
		{
			return false;
		}
	}

	/**
	 * Merges the message into its projected neighbours by a portion, as the inline path does. The anchor of the
	 * component is projected first: the messages joining it then join one conversation instead of making a
	 * conversation each that would have to be merged member by member afterwards.
	 *
	 * @return array{rows: int, messageIds: int[], oversized: bool, failed: bool, complete: bool, deferred?: true}
	 */
	private function projectComponentIncrementally(
		int $messageId,
		int $anchorId,
		int $mailboxId,
		int $rowLimit,
	): array
	{
		$participantLimit = max(1, min($rowLimit, self::MAX_PARTICIPANTS_PER_CALL));
		$anchorRows = 0;
		if ($anchorId !== $messageId && $this->repository->findMembership($anchorId) === null)
		{
			$anchor = $this->index($anchorId, $mailboxId, $participantLimit);
			if (!$anchor->isSuccess())
			{
				return $this->componentResult(0, [$messageId], false, true);
			}
			$anchorRows = (int)($anchor->getData()['rows'] ?? 0);
		}

		$membership = $this->repository->findMembership($messageId);
		if (
			$membership !== null
			&& $membership['mailboxId'] === $mailboxId
			&& $this->repository->findAdjacentMembership($messageId, $mailboxId, $membership['conversationId']) === null
		)
		{
			// Already a member with nothing left to merge. Its activity is not advanced here: the caller brings the
			// conversation to its exact activity, which writes only what has changed.
			return $this->componentResult($anchorRows, [$messageId], $anchorRows > $rowLimit)
				+ ['conversationId' => $membership['conversationId']];
		}

		$result = $this->index($messageId, $mailboxId, $participantLimit);
		if (!$result->isSuccess())
		{
			return $this->componentResult($anchorRows, [$messageId], $anchorRows > $rowLimit, true);
		}

		// The activity rows depend on the folders of the moved members, not on their number: the portion may
		// write more than its limit, and the caller then compensates with a pause.
		$rows = $anchorRows + (int)($result->getData()['rows'] ?? 0);

		// A merge of one neighbouring conversation may leave others: the message is repeated until none is left.
		$projection = $this->componentResult(
			$rows,
			[$messageId],
			$rows > $rowLimit,
			false,
			(bool)($result->getData()['complete'] ?? true) && !(bool)($result->getData()['merged'] ?? false),
		);
		$conversationId = (int)($result->getData()['conversationId'] ?? 0);

		// The merge only advances activity: the caller brings the conversation to its exact activity afterwards.
		return $conversationId > 0 ? $projection + ['conversationId' => $conversationId] : $projection;
	}

	/**
	 * Writes the differences between the stored projection of the component and the one it must have, and
	 * returns how many rows of the projection tables that touched.
	 *
	 * The component keeps the smallest of the conversations its members belong to, as the incremental
	 * merge does; the other ones are emptied and deleted, or keep the members outside the component.
	 *
	 * @param int[] $componentIds
	 * @throws ConversationProjectionException
	 */
	private function writeComponent(array $componentIds, int $mailboxId): int
	{
		$memberships = $this->repository->findMemberships($componentIds);
		$conversationIds = [];
		foreach ($memberships as $membership)
		{
			if ($membership['mailboxId'] !== $mailboxId)
			{
				throw new ConversationProjectionException('A message cannot be merged across mailboxes.');
			}
			$conversationIds[$membership['conversationId']] = true;
		}
		$conversationIds = array_keys($conversationIds);
		sort($conversationIds, SORT_NUMERIC);

		$now = new DateTime();
		$rows = 0;
		$revisions = [];
		if ($conversationIds === [])
		{
			$targetId = $this->repository->createConversation($mailboxId, $now);
			$rows++;
			$storedActivities = [];
		}
		else
		{
			$targetId = $conversationIds[0];
			$revisions = $this->repository->assertConversationsBelongToMailbox($conversationIds, $mailboxId);
			$storedActivities = $this->repository->findConversationActivities($conversationIds, $mailboxId);
		}

		$written = $this->repository->upsertMembersWithKnownMemberships(
			$componentIds,
			$targetId,
			$mailboxId,
			$now,
			$memberships,
		);
		$rows += $written;

		$changedConversationIds = $written > 0 && $conversationIds !== [] ? [$targetId] : [];
		$keptConversationIds = [$targetId];
		foreach (array_slice($conversationIds, 1) as $sourceId)
		{
			if ($this->repository->deleteConversationIfEmpty($sourceId, $mailboxId))
			{
				$rows += 1 + count($storedActivities[$sourceId] ?? []);

				continue;
			}

			// The source still holds messages outside the component: only its composition has changed.
			$changedConversationIds[] = $sourceId;
			$keptConversationIds[] = $sourceId;
		}
		if ($changedConversationIds !== [])
		{
			$this->repository->incrementConversationRevisions($changedConversationIds, $mailboxId);
			$rows += count($changedConversationIds);
			foreach ($changedConversationIds as $changedId)
			{
				if (isset($revisions[$changedId]))
				{
					$revisions[$changedId]++;
				}
			}
		}

		return $rows + $this->writeActivityDifferences($keptConversationIds, $storedActivities, $mailboxId, $revisions);
	}

	/**
	 * How many rows {@see writeComponent()} would touch for the component, worked out by reads only, so a
	 * component that does not fit what is left of the step is put off without being written and rolled back.
	 * Follows the same rules: the members moved, the conversation created or the emptied ones deleted with their
	 * activity, the revisions advanced and the activity rows that differ from the stored ones.
	 *
	 * @param int[] $componentIds
	 * @throws ConversationProjectionException
	 */
	private function estimateComponentRows(array $componentIds, int $mailboxId): int
	{
		$memberships = $this->repository->findMemberships($componentIds);
		$conversationIds = [];
		foreach ($memberships as $membership)
		{
			if ($membership['mailboxId'] !== $mailboxId)
			{
				throw new ConversationProjectionException('A message cannot be merged across mailboxes.');
			}
			$conversationIds[$membership['conversationId']] = true;
		}
		$conversationIds = array_keys($conversationIds);
		sort($conversationIds, SORT_NUMERIC);
		$componentActivities = $this->repository->computeMessageSetActivities($componentIds, $mailboxId);
		if ($conversationIds === [])
		{
			return 1 + count($componentIds) + count($componentActivities);
		}

		$targetId = $conversationIds[0];
		$moved = 0;
		foreach ($componentIds as $messageId)
		{
			if (($memberships[$messageId]['conversationId'] ?? null) !== $targetId)
			{
				$moved++;
			}
		}
		$storedActivities = $this->repository->findConversationActivities($conversationIds, $mailboxId);
		$remainingActivities = $this->repository->computeConversationActivitiesWithout(
			$conversationIds,
			$mailboxId,
			$componentIds,
		);
		$keptSourceIds = $this->repository->findConversationsWithOtherMembers(
			array_slice($conversationIds, 1),
			$componentIds,
			$mailboxId,
		);

		$rows = $moved + ($moved > 0 ? 1 : 0);
		foreach (array_slice($conversationIds, 1) as $sourceId)
		{
			// A source keeping other members gets its revision and new activity; an emptied one is deleted with it.
			$stored = $storedActivities[$sourceId] ?? [];
			$rows += 1 + (isset($keptSourceIds[$sourceId])
				? $this->countActivityDifferences($remainingActivities[$sourceId] ?? [], $stored)
				: count($stored)
			);
		}
		$targetActivities = $remainingActivities[$targetId] ?? [];
		foreach ($componentActivities as $scopeKey => $lastActivity)
		{
			$current = $targetActivities[$scopeKey] ?? null;
			if (!$current instanceof DateTime || $lastActivity > $current)
			{
				$targetActivities[$scopeKey] = $lastActivity;
			}
		}

		return $rows + $this->countActivityDifferences($targetActivities, $storedActivities[$targetId] ?? []);
	}

	/**
	 * Activity rows {@see writeActivityDifferences()} writes to bring the stored rows to the expected ones.
	 *
	 * @param array<string, DateTime> $expected
	 * @param array<string, DateTime> $stored
	 */
	private function countActivityDifferences(array $expected, array $stored): int
	{
		$count = count(array_diff_key($stored, $expected));
		foreach ($expected as $scopeKey => $lastActivity)
		{
			if (!isset($stored[$scopeKey]) || $stored[$scopeKey]->getTimestamp() !== $lastActivity->getTimestamp())
			{
				$count++;
			}
		}

		return $count;
	}

	/**
	 * Brings the activity rows of the conversations to what their members say, a value lower than the stored one
	 * included: the incremental merge of a component above the limit of materialization only advances them.
	 * One transaction; a conversation that no longer exists is passed over.
	 *
	 * Must not be called from inside a transaction, see the class contract.
	 *
	 * @param int[] $conversationIds
	 * @return array{rows: int, failed: bool}
	 */
	public function reconcileActivities(array $conversationIds, int $mailboxId): array
	{
		for ($attempt = 1; $attempt <= self::MAX_WRITE_ATTEMPTS; $attempt++)
		{
			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$revisions = $this->repository->findConversationRevisions($conversationIds, $mailboxId);
				$rows = $revisions === [] ? 0 : $this->writeActivityDifferences(
					array_keys($revisions),
					$this->repository->findConversationActivities(array_keys($revisions), $mailboxId),
					$mailboxId,
					$revisions,
				);
				$connection->commitTransaction();

				return ['rows' => $rows, 'failed' => false];
			}
			catch (ConversationConcurrentChangeException)
			{
				$connection->rollbackTransaction();
			}
			catch (ConversationProjectionException|SqlQueryException)
			{
				$connection->rollbackTransaction();

				return ['rows' => 0, 'failed' => true];
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				throw $exception;
			}
		}

		return ['rows' => 0, 'failed' => true];
	}

	/**
	 * Values written here replace the stored ones, unlike the advance of the inline path. A concurrent writer
	 * that has changed a conversation since `$revisions` were read - a new letter joining it, a placement
	 * mutation, a removal - advances its revision, so the conversations are locked and their revisions compared
	 * before anything is written: a change in between rolls the write back instead of replacing a newer
	 * activity with an older one. The inline projection of a letter already in its conversation advances activity
	 * without the revision, so every row is also changed only while it holds the value read. Nothing to write
	 * takes no lock.
	 *
	 * @param int[] $conversationIds
	 * @param array<int, array<string, DateTime>> $storedActivities
	 * @param array<int, int> $revisions revisions of the conversations the computed values are based on, own
	 *     changes of the transaction included; a conversation without one is new and known to nobody else
	 * @throws ConversationProjectionException
	 */
	private function writeActivityDifferences(
		array $conversationIds,
		array $storedActivities,
		int $mailboxId,
		array $revisions = [],
	): int
	{
		$expectedActivities = $this->repository->computeConversationActivities($conversationIds, $mailboxId);
		$upserts = [];
		$deletions = [];
		foreach ($conversationIds as $conversationId)
		{
			$expected = $expectedActivities[$conversationId] ?? [];
			$stored = $storedActivities[$conversationId] ?? [];
			foreach ($expected as $scopeKey => $lastActivity)
			{
				if (
					!isset($stored[$scopeKey])
					|| $stored[$scopeKey]->getTimestamp() !== $lastActivity->getTimestamp()
				)
				{
					$upserts[] = [
						'conversationId' => $conversationId,
						'scopeKey' => (string)$scopeKey,
						'lastActivity' => $lastActivity,
					];
				}
			}
			$vanishedScopes = array_map('strval', array_keys(array_diff_key($stored, $expected)));
			if ($vanishedScopes !== [])
			{
				$deletions[$conversationId] = $vanishedScopes;
			}
		}
		if (($upserts !== [] || $deletions !== []) && $revisions !== [])
		{
			$known = array_intersect_key($revisions, array_flip($conversationIds));
			$locked = $this->repository->lockConversationRevisions(array_keys($known), $mailboxId);
			ksort($known);
			ksort($locked);
			if ($locked !== $known)
			{
				throw new ConversationConcurrentChangeException(
					'A conversation changed while its activity was computed.',
				);
			}
		}
		$this->repository->writeConversationActivityChanges($mailboxId, $upserts, $deletions, $storedActivities);

		return count($upserts) + array_sum(array_map('count', $deletions));
	}

	/**
	 * @param int[] $messageIds
	 * @return array{rows: int, messageIds: int[], oversized: bool, failed: bool, complete: bool, deferred?: true}
	 *     `deferred` is present only for a component left to the next step, so the shape stays the one of P4
	 */
	private function componentResult(
		int $rows,
		array $messageIds,
		bool $oversized,
		bool $failed = false,
		bool $complete = true,
		bool $deferred = false,
	): array
	{
		$result = [
			'rows' => $rows,
			'messageIds' => $messageIds,
			'oversized' => $oversized,
			'failed' => $failed,
			'complete' => $complete,
		];

		return $deferred ? $result + ['deferred' => true] : $result;
	}

	/**
	 * @param array{conversationId: int|null, complete: bool, merged: bool, processed: int, rows: int} $projection
	 * @return array{conversationId: int|null, complete: bool, merged: bool, processed: int, rows: int}
	 *     `rows` - rows of the projection the call wrote, the activity rows it merged into included
	 */
	private function publicProjection(array $projection): array
	{
		return [
			'conversationId' => $projection['conversationId'],
			'complete' => $projection['complete'],
			'merged' => $projection['merged'],
			'processed' => $projection['processed'],
			'rows' => $projection['rows'],
		];
	}

	/**
	 * @param array{conversationId: int, mailboxId: int}|null $membership
	 * @param array<int, int[]> $adjacentCandidates
	 * @param array<int, int[]> $batchRelations
	 * @param array<int, array{conversationId: int, mailboxId: int}> $knownMemberships
	 * @return array{membership: array{conversationId: int, mailboxId: int}|null, hasAnother: bool}
	 */
	private function batchAdjacentMembership(
		int $messageId,
		?array $membership,
		array $adjacentCandidates,
		array $batchRelations,
		array $knownMemberships,
		int $mailboxId,
	): array
	{
		$currentConversationId = $membership['conversationId'] ?? null;
		$candidates = [];
		foreach ($adjacentCandidates[$messageId] ?? [] as $conversationId)
		{
			if ($conversationId !== $currentConversationId)
			{
				$candidates[$conversationId] = true;
			}
		}
		foreach ($batchRelations[$messageId] ?? [] as $relatedMessageId)
		{
			$conversationId = $knownMemberships[$relatedMessageId]['conversationId'] ?? null;
			if ($conversationId !== null && $conversationId !== $currentConversationId)
			{
				$candidates[$conversationId] = true;
			}
		}

		$conversationIds = array_keys($candidates);
		sort($conversationIds, SORT_NUMERIC);
		$conversationId = $conversationIds[0] ?? null;

		return [
			'membership' => $conversationId === null
				? null
				: ['conversationId' => $conversationId, 'mailboxId' => $mailboxId],
			'hasAnother' => count($conversationIds) > 1,
		];
	}

	/**
	 * @param array<int, array{conversationId: int, mailboxId: int}> $knownMemberships
	 * @param array<int, int[]> $adjacentCandidates
	 */
	private function redirectBatchConversation(
		int $sourceId,
		int $targetId,
		array &$knownMemberships,
		array &$adjacentCandidates,
	): void
	{
		foreach ($knownMemberships as &$knownMembership)
		{
			if ($knownMembership['conversationId'] === $sourceId)
			{
				$knownMembership['conversationId'] = $targetId;
			}
		}
		unset($knownMembership);

		foreach ($adjacentCandidates as &$conversationIds)
		{
			foreach ($conversationIds as &$conversationId)
			{
				if ($conversationId === $sourceId)
				{
					$conversationId = $targetId;
				}
			}
			unset($conversationId);
			$conversationIds = array_values(array_unique($conversationIds));
		}
		unset($conversationIds);
	}

	/**
	 * @param int[] $messageIds
	 * @return array<int, int[]>
	 */
	private function partitionMessageIds(array $messageIds, int $mailboxId): array
	{
		$unassigned = array_fill_keys($messageIds, true);
		$components = [];
		while ($unassigned !== [])
		{
			$anchorId = (int)array_key_first($unassigned);
			$connectedIds = $this->repository->findConnectedMessageIds(
				$anchorId,
				$mailboxId,
				self::MAX_PARTICIPANTS_PER_CALL,
			);
			$component = [];
			foreach ($connectedIds as $connectedId)
			{
				if (isset($unassigned[$connectedId]))
				{
					$component[] = $connectedId;
					unset($unassigned[$connectedId]);
				}
			}
			if ($component === [])
			{
				$component[] = $anchorId;
				unset($unassigned[$anchorId]);
			}
			sort($component, SORT_NUMERIC);
			$components[] = $component;
		}

		return $components;
	}

	/** @param array<int, int[]> $components */
	private function findNewestComponentIndex(array $components, int $mailboxId): int
	{
		$retainedIndex = 0;
		$retainedKey = $this->repository->findNewestMessageKey($components[0], $mailboxId);
		foreach ($components as $index => $component)
		{
			if ($index === 0)
			{
				continue;
			}

			$key = $this->repository->findNewestMessageKey($component, $mailboxId);
			if (
				$key['timestamp'] > $retainedKey['timestamp']
				|| (
					$key['timestamp'] === $retainedKey['timestamp']
					&& $key['messageId'] < $retainedKey['messageId']
				)
			)
			{
				$retainedIndex = $index;
				$retainedKey = $key;
			}
		}

		return $retainedIndex;
	}
}
