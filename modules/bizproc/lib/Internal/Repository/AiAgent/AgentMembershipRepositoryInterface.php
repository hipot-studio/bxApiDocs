<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\AiAgent;

use Bitrix\Main\Type\DateTime;

/**
 * Members of launched AI agent copies.
 *
 * A member is a row in the active state: a row awaiting the removal of its value from the audience of the
 * agent is no membership any more, which is why isMember(), getMemberIds() and getMemberIdsByTemplates()
 * pass it by and only listPendingRevoke() reports it.
 *
 * Rows are returned as arrays: neither a mapper nor an entity stands behind this registry, and what leaves
 * the module is a DTO built by the controller.
 */
interface AgentMembershipRepositoryInterface
{
	/**
	 * Whether the user takes part in the copy right now.
	 */
	public function isMember(int $templateId, int $userId): bool;

	/**
	 * The row of the pair whatever its state, so that a caller can tell an active membership from one
	 * awaiting its removal.
	 *
	 * @return array{
	 *     ID: int,
	 *     TEMPLATE_ID: int,
	 *     USER_ID: int,
	 *     STATE: string,
	 *     IS_AUDIENCE_APPLIED: string,
	 *     AUDIENCE_CONSTANT_IDS: list<string>|null,
	 *     CREATED_BY: int,
	 * }|null
	 */
	public function findMember(int $templateId, int $userId): ?array;

	/**
	 * @return list<int> ids of the active members, ordered by id
	 */
	public function getMemberIds(int $templateId): array;

	/**
	 * The composition of a whole page of the grid in one query, so that the state of a row never costs a
	 * query of its own. A copy without members is absent from the answer.
	 *
	 * @param array<int, int|string> $templateIds
	 * @return array<int, list<int>> templateId => ids of its active members
	 */
	public function getMemberIdsByTemplates(array $templateIds): array;

	/**
	 * Idempotent: a repeated call adds no second row, because the pair is the unique key. A row awaiting
	 * its removal comes back as an active membership instead, which is how an acceptance arriving before
	 * the removal has finished cancels it.
	 *
	 * @return bool whether the pair is an active membership afterwards
	 */
	public function add(int $templateId, int $userId, int $createdBy): bool;

	public function addBatch(int $templateId, array $userIds, int $createdBy): bool;

	/**
	 * Hands the row over to the delayed removal and stamps the moment. The row itself stays: the value it
	 * wrote is still listed in the audience of the agent, and the mark of that write lives nowhere else.
	 */
	public function markRevokeRequested(int $templateId, int $userId): bool;

	/**
	 * Hands every active row of the person in these copies over to the delayed removal at one and the same
	 * moment. A row already awaiting its removal keeps the moment it was first asked for, and the marks of
	 * the audience are left alone: the write of a dismissal must not pretend the value never got there.
	 *
	 * Written in one pass on purpose: a dismissal holds the lock of every copy of the person at once, so
	 * the work under those locks must not grow with their number.
	 *
	 * @param array<int, int|string> $templateIds
	 * @return bool false for a write that reached only a part of the rows, so that the caller takes the
	 *   whole dismissal back
	 */
	public function markRevokeRequestedBatch(int $userId, array $templateIds, DateTime $requestedAt): bool;

	/**
	 * Keeps the legacy summary flag. Only AUDIENCE_CONSTANT_IDS authorizes removal of a constant value.
	 */
	public function markAudienceApplied(int $templateId, int $userId, bool $applied): bool;

	/**
	 * Removes the row, which the delayed removal does only once the value is out of the audience.
	 */
	public function delete(int $templateId, int $userId): bool;

	/**
	 * Whether the copy carries a row at all, whatever its state. The question a clearing asks before it
	 * opens a transaction: the leading column of the key of the pair answers it by one row.
	 */
	public function hasAnyByTemplate(int $templateId): bool;

	public function deleteByTemplate(int $templateId): void;

	public function deletePending(int $templateId, array $userIds): void;

	/**
	 * The same removal named by the rows themselves, so that the copies of a whole dismissal are cleared
	 * by one write instead of one per copy. A row that is no longer awaiting its removal is left alone.
	 *
	 * @param array<int, int|string> $memberIds
	 */
	public function deletePendingByIds(array $memberIds): void;

	public function markAudienceAppliedBatch(int $templateId, array $userIds): void;

	/** @return array<int, list<string>> user id => constants with proven membership-owned values */
	public function getAudienceConstantIdsByUser(int $templateId, array $userIds): array;

	/** @param array<string, list<int>> $addedByConstant only values inserted by a successful audience write */
	public function addAudienceConstantIds(int $templateId, array $addedByConstant): bool;

	/**
	 * Rows awaiting the removal of their value from the audience of the copy.
	 *
	 * @return list<array{ID: int, TEMPLATE_ID: int, USER_ID: int, IS_AUDIENCE_APPLIED: string}>
	 */
	public function listPendingRevoke(int $templateId): array;

	/**
	 * The same rows of several copies at once, for a caller that holds the lock of every one of them.
	 *
	 * @param array<int, int|string> $templateIds
	 * @return list<array{ID: int, TEMPLATE_ID: int, USER_ID: int, IS_AUDIENCE_APPLIED: string}>
	 */
	public function listPendingRevokeByTemplates(array $templateIds): array;

	/**
	 * The copies this person takes part in, whatever the state of the row: the dismissal of an employee has
	 * to find every one of them, including a membership whose removal has not finished yet. The second
	 * index of the table is exactly this question.
	 *
	 * @return list<array{ID: int, TEMPLATE_ID: int, USER_ID: int, STATE: string, IS_AUDIENCE_APPLIED: string}>
	 */
	public function listByUser(int $userId): array;
}
