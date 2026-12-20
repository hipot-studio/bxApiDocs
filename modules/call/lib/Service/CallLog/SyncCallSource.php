<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

/**
 * The history of the calls of Sync, as the journal reads it.
 *
 * A port of the journal: the merge, the filter, the search and the record of the journal work with these types
 * alone, and only the adapter behind the port knows the module that keeps the history. Whatever goes wrong behind
 * it - the module is not there, its storage fails - is an empty answer, never an exception: the journal of the
 * old calls must not turn into an error because of the second source.
 */
interface SyncCallSource
{
	/**
	 * A page of the calls of the person, newest first by the start and by the id within one start.
	 *
	 * Only the calls whose chat im has. The merge reads Sync once for a page and counts on it: a call of a chat im
	 * does not have would make the page short, and the client takes a short page for the end ({@see JournalMerge}).
	 *
	 * @return list<SyncCallEntry>
	 */
	public function page(SyncCallPageRequest $request): array;

	/**
	 * The call of the row $id of the person; null when there is none, it is of somebody else, it is deleted or im
	 * does not have its chat - the rule of page(), so a row the list does not hand out is not found by its id either.
	 */
	public function getOfUser(int $userId, int $id): ?SyncCallEntry;

	/**
	 * The chats of the history of the person that is not deleted, each once, with the kind of the call.
	 *
	 * @return list<array{chatId: int, kind: string}> kind is one of SyncCallEntry::KIND_*
	 */
	public function chatsOfUser(int $userId): array;

	/**
	 * Takes the call of the row $id off the history of the person alone; the other people of the call keep theirs.
	 *
	 * True when the row of the person is deleted now and also when it had been deleted before - getOfUser() tells
	 * the two apart; false for a row of somebody else, for none and for any failure.
	 */
	public function delete(int $userId, int $id): bool;

	/**
	 * The missed calls of the person not seen and not deleted, of chats im has - the part of Sync in the counter
	 * of the journal; 0 for any failure.
	 */
	public function countUnseenMissed(int $userId): int;

	/**
	 * Marks the rows $ids of the person seen; a row of somebody else or none is not marked and not told apart.
	 *
	 * @param list<int> $ids the rows of the person in the history of Sync, without the sign minus
	 * @return bool whether the history took the marks; false for any failure
	 */
	public function markSeen(int $userId, array $ids): bool;

	/**
	 * Marks every missed call of the person not seen and not deleted seen.
	 *
	 * @return list<int>|null the rows marked, without the sign minus, ascending; empty without the module of Sync;
	 *     null for any failure - a part of the marks may be written all the same
	 */
	public function markAllSeen(int $userId): ?array;

	/**
	 * The call of $callKey as each of the people has it, by the rule of getOfUser(): only those who have its row, have
	 * not deleted it, and whose chat im has.
	 *
	 * @param list<int> $userIds at most 100 people: past them the source reads the first 100 alone
	 * @return array<int, SyncCallEntry> by the person; empty for any failure
	 */
	public function recordsOfCall(string $callKey, array $userIds): array;
}
