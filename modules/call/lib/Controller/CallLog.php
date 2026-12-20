<?php

namespace Bitrix\Call\Controller;

use Bitrix\Call\Controller\ActionFilter\DenyGuest;
use Bitrix\Call\Controller\ActionFilter\SameOrigin;
use Bitrix\Call\Logger\Logger;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Call\Service\CallLog\JournalMerge;
use Bitrix\Call\Service\CallLogService;
use Bitrix\Call\Service\Exception\InvalidFilterValueException;
use Bitrix\Call\Service\Exception\SyncCallMarkFailedException;

/**
 * @internal
 */
class CallLog extends Controller
{
	private const DEFAULT_LIMIT = 50;
	private const MAX_LIMIT = 100;

	private CallLogService $service;

	public function __construct()
	{
		parent::__construct();
		$this->service = new CallLogService();
	}

	public function configureActions(): array
	{
		// The journal is the only thing a guest is given here: reading it and clearing their own badge.
		// Everything else is denied at the action, because the guest allow-list it used to rely on covers
		// the REST transport alone (@see DenyGuest).
		$denyGuest = ['+prefilters' => [new DenyGuest()]];

		return [
			// The list writes nothing to the session, so it does not hold the session lock while it reads.
			'list' => [
				'+prefilters' => [new ActionFilter\CloseSession()],
			],
			// A guest is authorised by the session cookie alone (@see \Bitrix\Im\V2\Guest\Auth\GuestRestAuth),
			// and the Csrf filter does not run in the REST scope. POST takes away the GET navigation, Origin
			// takes away the cross-site form; the clients already send POST and no Origin or a bare portal host.
			'markAllAsSeen' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new SameOrigin(),
				],
			],
			'markAsSeen' => $denyGuest,
			'delete' => $denyGuest,
			'getChat' => $denyGuest,
		];
	}

	/**
	 * Get list of call events for current user
	 *
	 * @restMethod call.CallLog.list
	 *
	 * @param array $filter Filter parameters (STATUS, TYPE, EXCLUDE_STATUS, SEARCH). STATUS takes a status of the
	 * journal or a list of them, EXCLUDE_STATUS one status whose rows are subtracted from the answer; a value
	 * outside the dictionary of statuses is answered with INVALID_FILTER_VALUE.
	 * @param int $lastId Id of the last row the client received: zero - the first page; positive - a row of an old
	 * call; negative - a call of Sync, which the list hands out under negative ids, and the page goes on behind its
	 * time (@see JournalMerge). A negative id without $lastStatusTime whose call is gone ends the list, and so does
	 * PHP_INT_MIN, where no call of Sync can stand: the answer is an empty page, not an error.
	 * @param int $count Number of records to return (default 50, max 100)
	 * @param string|null $lastStatusTime statusTime of the row $lastId stands at, verbatim as this method
	 * handed it over (DateTime::ATOM). Works only together with $lastId, because the journal is paged by
	 * the pair; on its own it is ignored.
	 * @return array|null
	 */
	public function listAction(
		array $filter = [],
		int $lastId = 0,
		int $count = self::DEFAULT_LIMIT,
		?string $lastStatusTime = null
	): ?array
	{
		$userId = $this->getCurrentUser()->getId();
		if (!$userId)
		{
			$this->addError(new Error('User not authorized', 'USER_NOT_AUTHORIZED'));
			return null;
		}

		// Validate and normalize count
		$count = max(1, min($count, self::MAX_LIMIT));

		try
		{
			// Get call events, enriched and filled up to $count. For a guest an IM call they may no longer
			// open comes back without data (see CallLogService::getImCallData): such an entry is dropped
			// rather than shown nameless, and the page is refilled from behind rather than handed over short
			// (see CallLogService::getPage) - the clients page by the size of the answer.
			// The drop is guest-only on purpose - for everyone else an old row without data is what the journal
			// has always shown, and changing that belongs to its own task.
			// The calls of Sync are merged in (see JournalMerge); a failure of Sync leaves the old rows alone.
			// A call of Sync of a chat im does not have is not handed out to anybody: Sync does not give it.
			$calls = (new JournalMerge($this->service))->page($userId, $filter, $lastId, $count, $lastStatusTime);

			$missedCounter = $this->getMissedCounterForResponse($userId, $filter, $lastId);
			return [
				'calls' => $calls,
				'missedCounter' => $missedCounter
			];
		}
		catch (InvalidFilterValueException $e)
		{
			$this->addError(new Error('Invalid filter value', 'INVALID_FILTER_VALUE'));
			return null;
		}
		catch (\Exception $e)
		{
			$this->addError(new Error('Internal error', 'INTERNAL_ERROR'));
			return null;
		}
	}

	/**
	 * Counter for the answer of the list: the first page without a search publishes it, any other request
	 * takes it from the cache (@see CallLogService::publishCounterForPage()).
	 *
	 * A failed publication is caught here rather than by the catch around the action: the page itself was read
	 * without a problem, and a refused side effect must not replace it with an error. The number is then
	 * recounted rather than taken from the cache, which the publication may have left empty or failed to reach.
	 */
	private function getMissedCounterForResponse(int $userId, array $filter, int $lastId): int
	{
		try
		{
			return $this->service->publishCounterForPage($userId, $filter, $lastId);
		}
		catch (\Throwable $exception)
		{
			Logger::getInstance()->error(
				"Failed to get the missed counter of user {$userId} for the list: {$exception->getMessage()}",
			);
		}

		return $this->service->getMissedCounter($userId);
	}

	/**
	 * Everyone who joined the call, for the participants layer of the journal row.
	 *
	 * No DenyGuest filter here: the page of the journal is open to a guest and so is the roster behind it,
	 * bounded by the journal row of the caller and, for a guest, by the chats they are still in (@see
	 * CallLogService::getParticipantsForUser()). Neither HttpMethod nor SameOrigin is set either: those
	 * guard markAllAsSeen because it writes, and this action changes nothing.
	 *
	 * @restMethod call.CallLog.getParticipants
	 *
	 * @param int $sourceCallId Id of the call SESSION - the value the journal row carries under the same
	 *                          name. The id of the journal ROW, which deleteAction() calls callId, points
	 *                          at another thing entirely and must not be sent here. A negative one - the
	 *                          sourceCallId of a call of Sync - answers with the members of the chat of the
	 *                          call: CALL_NOT_FOUND when the caller has no such row (none, somebody else's,
	 *                          deleted, of a chat a guest is no longer in) or the list does not hand it out
	 *                          (its chat is gone), an empty list when the caller is no longer in the chat.
	 *                          Zero is INVALID_CALL_ID.
	 * @return array|null
	 */
	public function getParticipantsAction(int $sourceCallId = 0): ?array
	{
		$userId = $this->getCurrentUser()->getId();
		if (!$userId)
		{
			$this->addError(new Error('User not authorized', 'USER_NOT_AUTHORIZED'));

			return null;
		}

		if ($sourceCallId === 0)
		{
			$this->addError(new Error('Invalid call ID', 'INVALID_CALL_ID'));

			return null;
		}

		try
		{
			// A call nobody may see and a call that is not there answer alike: two errors would make the
			// action a way of asking whether a call with such an id exists at all.
			$participants = $this->service->getParticipantsForUser($userId, $sourceCallId);
		}
		catch (\Exception $e)
		{
			Logger::getInstance()->error(
				"Failed to read participants of call {$sourceCallId} for user {$userId}: {$e->getMessage()}",
			);
			$this->addError(new Error('Internal error', 'INTERNAL_ERROR'));

			return null;
		}

		if ($participants === null)
		{
			$this->addError(new Error('Call not found', 'CALL_NOT_FOUND'));

			return null;
		}

		return ['participants' => $participants];
	}

	/**
	 * Mark calls as seen
	 *
	 * @restMethod call.CallLog.markAsSeen
	 *
	 * @param array $callIds Array of call log IDs; a negative id - a call of Sync, as the list hands it out - is
	 * marked seen in the history of Sync of the caller alone
	 * @return int|null New counter value; SYNC_MARK_FAILED when Sync did not take the marks of its calls - the old
	 * rows of the request are marked and the counter published all the same
	 */
	public function markAsSeenAction(array $callIds = []): ?int
	{
		$userId = $this->getCurrentUser()->getId();
		if (!$userId)
		{
			$this->addError(new Error('User not authorized', 'USER_NOT_AUTHORIZED'));
			return null;
		}

		try
		{
			return $this->service->markAsSeen($userId, $callIds);
		}
		catch (SyncCallMarkFailedException $e)
		{
			// The old rows are marked and published; the error keeps a client from marking the call of Sync again.
			$this->addError(new Error('Sync did not take the marks of its calls', 'SYNC_MARK_FAILED'));
			return null;
		}
		catch (\Exception $e)
		{
			$this->addError(new Error('Internal error', 'INTERNAL_ERROR'));
			return null;
		}
	}

	/**
	 * Mark all calls as seen for current user
	 *
	 * @restMethod call.CallLog.markAllAsSeen
	 *
	 * @return int|null New counter value (should be 0)
	 */
	public function markAllAsSeenAction(): ?int
	{
		$userId = $this->getCurrentUser()->getId();
		if (!$userId)
		{
			$this->addError(new Error('User not authorized', 'USER_NOT_AUTHORIZED'));
			return null;
		}

		try
		{
			return $this->service->markAllAsSeen($userId);
		}
		catch (\Exception $e)
		{
			$this->addError(new Error('Internal error', 'INTERNAL_ERROR'));
			return null;
		}
	}

	/**
	 * Delete call log entry for current user
	 *
	 * @restMethod call.CallLog.delete
	 *
	 * @param int $callId Call log ID to delete; a negative one - a call of Sync, as the list hands it out - is
	 * deleted from the history of Sync of the caller alone, the other people of the call and the old rows keep
	 * theirs. A row the caller does not see, one deleted before included, answers deleted: false, and so does a
	 * call of Sync the list does not hand out (its chat is gone). Zero is INVALID_CALL_ID. A removed row, of Sync
	 * too, publishes the counter, so missedCounter is the number after the deletion.
	 * @return array|null Result with deletion status and new missed counter
	 */
	public function deleteAction(int $callId = 0): ?array
	{
		$userId = $this->getCurrentUser()->getId();
		if (!$userId)
		{
			$this->addError(new Error('User not authorized', 'USER_NOT_AUTHORIZED'));
			return null;
		}

		if ($callId === 0)
		{
			$this->addError(new Error('Invalid call ID', 'INVALID_CALL_ID'));
			return null;
		}

		try
		{
			$deleted = $this->service->deleteEntry($userId, $callId);
			// A removed row is published by deleteEntry(), which leaves the cache warm; a publication that fails after
			// the row is gone keeps the answer true and may leave the cache cold. A row that is not the user's leaves
			// the cache as it was, the other exits leave it cold, and a cold one is counted by the read.
			$newCounter = $this->service->getCachedMissedCounter($userId);

			return [
				'deleted' => $deleted,
				'missedCounter' => $newCounter
			];
		}
		catch (\Exception $e)
		{
			$this->addError(new Error('Internal error', 'INTERNAL_ERROR'));
			return null;
		}
	}

	/**
	 * Get chat ID between current user and specified user
	 *
	 * @restMethod call.CallLog.getChat
	 *
	 * @param int $userId User ID to get chat with
	 * @return array|null Result with chatId
	 */
	public function getChatAction(int $userId = 0): ?array
	{
		$currentUserId = $this->getCurrentUser()->getId();
		if (!$currentUserId)
		{
			$this->addError(new Error('User not authorized', 'USER_NOT_AUTHORIZED'));
			return null;
		}

		if ($userId <= 0)
		{
			$this->addError(new Error('Invalid user ID', 'INVALID_USER_ID'));
			return null;
		}

		if (!Loader::includeModule('im'))
		{
			return null;
		}
		$chatId = \Bitrix\Im\Dialog::getChatId($userId);

		return ['chatId' => $chatId];
	}
}
