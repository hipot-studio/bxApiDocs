<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

use Bitrix\Call\Integration\SyncConnector\ProviderSyncCallSource;
use Bitrix\Call\Logger\Logger;
use Bitrix\Call\Service\CallLogService;
use Bitrix\Call\Service\Exception\InvalidFilterValueException;
use Bitrix\Main\Type\DateTime;

/**
 * A page of the journal as the clients read it: the old calls and the calls of Sync, one list.
 *
 * The order is the time of the row, newest first; within one second the old rows go before the calls of Sync, and
 * within a source the id of the row decides, the larger first. The cursor is the pair the client sends back - the id
 * and the time of the last row of the answer - and the sign of the id tells which source it stands in: the calls of
 * Sync go out under negative ids. Each source gives at most a page from that position - Sync is read once -, the two
 * are merged and cut to the page, so a short page still means the end of the journal - but for the chat lost in
 * between, below - and every row comes on exactly one page.
 *
 * A call of Sync whose chat im does not have is not handed out. The old journal takes the rows of a chat away with the
 * chat, and Sync hears that deletion too, but im deletes some chats without a word - the private chats of a deleted
 * user, the chat of a deleted entity of CRM - and some were deleted before Sync listened. Sync leaves the calls of such
 * chats out of the page it gives ({@see SyncCallSource::page()}), so they cost the page nothing. A chat deleted after
 * Sync gave the page and before the records read the chats makes a record without data ({@see SyncCallRecord}): that
 * call is left out, and the page is shorter by it - it ends at its last row, and the page asked from there goes on
 * behind it, where Sync no longer gives the call.
 *
 * The old rows are read by {@see CallLogService::getPage()}, untouched: a page without calls of Sync is the answer
 * the journal gave before them, field for field and row for row.
 *
 * The steps of Sync run here, in this module - the search of its chats and the records of its calls - fail the way the
 * adapter does: anything thrown is a page of the old rows alone, and the journal of the module gets the class of what
 * was thrown and where, not its message. The calls of Sync of such a page do not come on a later one.
 */
final class JournalMerge
{
	private readonly SyncCallSource $source;

	private readonly SyncCallFilter $filter;

	private readonly SyncCallSearch $search;

	private readonly SyncCallRecord $records;

	public function __construct(
		private readonly CallLogService $journal,
		?SyncCallSource $source = null,
		?SyncCallFilter $filter = null,
		?SyncCallSearch $search = null,
		?SyncCallRecord $records = null,
	)
	{
		$this->source = $source ?? new ProviderSyncCallSource();
		$this->filter = $filter ?? new SyncCallFilter();
		// The people of a name are those the search of the old rows reads: one query of the directory for both.
		$this->search = $search ?? new SyncCallSearch(
			$this->source,
			participantSearch: $this->journal->getParticipantSearch(),
		);
		$this->records = $records ?? new SyncCallRecord();
	}

	/**
	 * @param int $userId
	 * @param array $filter Filter parameters (STATUS, TYPE, EXCLUDE_STATUS, SEARCH)
	 * @param int $lastId Id of the last row the client received: positive - an old row, negative - a call of Sync,
	 *     zero - the first page.
	 * @param int $limit
	 * @param string|null $lastStatusTime statusTime of that row, as the answer handed it over.
	 * @return array Rows of the answer, at most $limit.
	 * @throws \Bitrix\Call\Service\Exception\InvalidFilterValueException If the filter carries an unusable value
	 */
	public function page(int $userId, array $filter, int $lastId, int $limit, ?string $lastStatusTime = null): array
	{
		$limit = CallLogService::normalizeLimit($limit);

		$syncBeforeStartedAt = null;
		$syncBeforeId = null;
		$readSync = true;
		if ($lastId === 0)
		{
			$old = $this->journal->getPage($userId, $filter, 0, $limit);
		}
		elseif ($lastId > 0)
		{
			$time = CallLogService::parseCursorTime($lastStatusTime)
				?? $this->journal->getCursorStatusTime($userId, $lastId);
			$old = $this->journal->getPage($userId, $filter, $lastId, $limit, $time?->format(\DateTime::ATOM));

			// Without the time the old rows fall back to the id alone, and there is no position in Sync to cut by.
			$readSync = $time !== null;
			$syncBeforeStartedAt = $time?->getTimestamp();
		}
		else
		{
			// The minus of PHP_INT_MIN is no int, and no call of Sync stands there: the cursor is refused the way
			// a lost position is, whatever time came with it.
			$time = $lastId === PHP_INT_MIN
				? null
				: CallLogService::parseCursorTime($lastStatusTime) ?? $this->startOfSyncCall($userId, -$lastId);
			if ($time === null)
			{
				// The call the cursor stands at is gone and its time with it: the position is lost, the list ends.
				// The filter is still built, for its refusal: an unusable one is an error on every page.
				$this->journal->buildQueryFilter($userId, $filter);

				return [];
			}

			$old = $this->journal->getPage($userId, $filter, $lastId, $limit, $time->format(\DateTime::ATOM));
			$syncBeforeStartedAt = $time->getTimestamp();
			$syncBeforeId = -$lastId;
		}

		$sync = $readSync ? $this->syncPage($userId, $filter, $limit, $syncBeforeStartedAt, $syncBeforeId) : [];

		return $this->merged($old, $sync, $userId, $limit);
	}

	/**
	 * @return list<SyncCallEntry>
	 */
	private function syncPage(int $userId, array $filter, int $limit, ?int $beforeStartedAt, ?int $beforeId): array
	{
		$conditions = $this->filter->conditionsOf($filter);
		if ($conditions === [])
		{
			return [];
		}

		$search = $this->journal->normalizeSearch($filter);
		$guestChatIds = $this->journal->getGuestChatIds($userId, true);
		$chatIds = $this->attempted(
			'search',
			[],
			fn(): ?array => $this->search->chatsOf($userId, $search, $guestChatIds),
		);
		if ($chatIds === [])
		{
			return [];
		}

		return $this->source->page(
			new SyncCallPageRequest($userId, $limit, $beforeStartedAt, $beforeId, $conditions, $chatIds)
		);
	}

	private function startOfSyncCall(int $userId, int $id): ?DateTime
	{
		$entry = $this->source->getOfUser($userId, $id);

		return $entry === null ? null : DateTime::createFromTimestamp($entry->startedAt);
	}

	/**
	 * Both sources come newest first, so the page is their merge, cut to the limit. The records of Sync are built for
	 * the calls that made the page alone, in one go; a call whose record came without data, its chat lost since Sync
	 * read it, is left out, and nothing is read in its place.
	 *
	 * @param array $old Rows of the old journal.
	 * @param list<SyncCallEntry> $sync
	 */
	private function merged(array $old, array $sync, int $userId, int $limit): array
	{
		if ($sync === [])
		{
			return array_slice($old, 0, $limit);
		}

		$order = [];
		$taken = [];
		$oldIndex = 0;
		$syncIndex = 0;
		while (count($order) < $limit && (isset($old[$oldIndex]) || isset($sync[$syncIndex])))
		{
			$takeOld = !isset($sync[$syncIndex])
				|| (isset($old[$oldIndex]) && $this->timeOf($old[$oldIndex]) >= $sync[$syncIndex]->startedAt)
			;
			if ($takeOld)
			{
				$order[] = $old[$oldIndex++];
			}
			else
			{
				$order[] = count($taken);
				$taken[] = $sync[$syncIndex++];
			}
		}

		$records = $this->attempted('records', null, fn(): array => $this->records->build($taken, $userId));
		if ($records === null)
		{
			return array_slice($old, 0, $limit);
		}

		$page = [];
		foreach ($order as $item)
		{
			$row = is_int($item) ? $records[$item] : $item;
			// The data of a record is empty only when im does not have the chat (SyncCallRecord::build()).
			if (is_array($item) || ($row['callData'] ?? []) !== [])
			{
				$page[] = $row;
			}
		}

		return $page;
	}

	/**
	 * Runs a step of Sync; anything thrown but a refusal of the filter is the empty answer.
	 *
	 * @template T
	 * @param \Closure(): T $work
	 * @param T $empty
	 * @return T
	 */
	private function attempted(string $step, mixed $empty, \Closure $work): mixed
	{
		try
		{
			return $work();
		}
		catch (InvalidFilterValueException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			Logger::getInstance()->error(
				"Sync call history failed the call log on {$step}: " . get_class($exception)
				. ' at ' . $exception->getFile() . ':' . $exception->getLine()
			);

			return $empty;
		}
	}

	/**
	 * Time of an old row as unix seconds; a row whose time does not read stays ahead of the calls of Sync.
	 */
	private function timeOf(array $row): int
	{
		$time = is_string($row['statusTime'] ?? null)
			? \DateTime::createFromFormat(\DateTime::ATOM, $row['statusTime'])
			: false
		;

		return $time ? $time->getTimestamp() : PHP_INT_MAX;
	}
}
