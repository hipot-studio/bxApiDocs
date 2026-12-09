<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\AiAgent;

/**
 * Requests for access to launched AI agent copies.
 *
 * One row per pair template + user: the status lives in it, and the unique key is the pair alone, so a
 * second cycle "request - refusal" reuses the same row instead of hitting the key.
 *
 * Rows are returned as arrays: neither a mapper nor an entity stands behind this registry.
 */
interface AgentAccessRequestRepositoryInterface
{
	/**
	 * @return array{
	 *     ID: int,
	 *     TEMPLATE_ID: int,
	 *     USER_ID: int,
	 *     STATUS: string,
	 *     DECLINE_COUNT: int,
	 *     DECIDED_BY: int|null,
	 * }|null
	 */
	public function findByPair(int $templateId, int $userId): ?array;

	/**
	 * The decision of the owner arrives with the id of the request and with nothing else - the tag of the
	 * notification carries that alone - so the pair it belongs to is read back by it.
	 *
	 * @return array{
	 *     ID: int,
	 *     TEMPLATE_ID: int,
	 *     USER_ID: int,
	 *     STATUS: string,
	 *     DECLINE_COUNT: int,
	 *     DECIDED_BY: int|null,
	 * }|null
	 */
	public function findById(int $requestId): ?array;

	/**
	 * Turns the row of the pair into a pending request, inserting it when the pair has none yet, and
	 * clears the previous decision. The number of refusals is kept: it is a diagnostic of the pair and
	 * not of a single cycle.
	 *
	 * @param array|null $known the row of the pair the caller has already read under the same lock; null
	 *   makes this read it itself. A pair that was taken in between is read back either way.
	 * @return int id of the request, zero when the row could not be written
	 */
	public function upsertPending(int $templateId, int $userId, ?array $known = null): int;

	/**
	 * Writes the status and the decision. The moment and the decider are stamped for a decision taken by
	 * a person and cleared for a request turned back into a pending one.
	 */
	public function setStatus(int $requestId, string $status, ?int $deciderId): bool;

	/** Marks a successfully delivered outcome; callers serialize delivery with the membership lock. */
	public function markOutcomeNotified(int $requestId): bool;

	/** @return list<int> pending requests accepted by this call */
	public function acceptPairs(int $templateId, array $userIds, int $deciderId): array;

	/**
	 * Releases the pairs of this person in these copies: a request that still holds its pair is closed, a
	 * decided one is left as it is. One write for the whole set, because a dismissal holds the lock of
	 * every copy of the person at once.
	 *
	 * @param array<int, int|string> $templateIds
	 * @return list<int> the requests this call closed
	 */
	public function closeLockingPairsOfUser(int $userId, array $templateIds): array;

	/**
	 * Raises the number of refusals of the pair. Diagnostics only: no rule limits a request by it.
	 */
	public function incrementDeclineCount(int $requestId): bool;

	/**
	 * Whether the copy carries a request at all, whatever its status. The question a clearing asks before it
	 * opens a transaction: the leading column of the key of the pair answers it by one row.
	 */
	public function hasAnyByTemplate(int $templateId): bool;

	/**
	 * Removes every request of the copy, whatever its status: the row of the template is deleted physically,
	 * and a request left behind would point at a template id that no longer exists.
	 *
	 * @return int number of the rows removed
	 */
	public function deleteByTemplate(int $templateId): int;

	/**
	 * @return list<array{ID: int, TEMPLATE_ID: int, USER_ID: int, STATUS: string}>
	 */
	public function listByTemplateAndStatus(int $templateId, string $status): array;

	/**
	 * @return list<array{ID: int, TEMPLATE_ID: int, USER_ID: int, STATUS: string}>
	 */
	public function listPendingByUser(int $userId): array;

	public function closePendingByTemplates(array $templateIds): array;

	/**
	 * Closes every undecided request of this person, in pages and not one by one: the dismissal holds the
	 * lock of every copy the person is tied to, so the work under those locks is counted in queries and
	 * not in requests. The outcome of a request closed this way stays unannounced, exactly as a single
	 * close leaves it.
	 *
	 * @return list<int> the requests this call closed
	 */
	public function closePendingByUser(int $userId): array;

	/**
	 * The requests of one user over a whole page of the list, in one query: the state of a row must never
	 * cost a query of its own. Every status is returned, because a refused request is a state of the row
	 * just as a pending one is.
	 *
	 * @param array<int, int|string> $templateIds
	 * @return array<int, array{ID: int, TEMPLATE_ID: int, USER_ID: int, STATUS: string}> by template id
	 */
	public function listByUserAndTemplates(int $userId, array $templateIds): array;
}
