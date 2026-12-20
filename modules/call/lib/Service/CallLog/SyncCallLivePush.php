<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

use Bitrix\Call\Integration\SyncConnector\ProviderSyncCallSource;
use Bitrix\Call\Logger\Logger;
use Bitrix\Call\Service\CallLogPushService;
use Bitrix\Call\Service\CallLogService;
use Bitrix\Im\Model\RelationTable;
use Bitrix\Main\Loader;

/**
 * The live row of a call of Sync: the people whose record of the call has appeared or changed get its row on their
 * open lists by the command an old row comes by, Call::callLogAdd - the row the journal hands them, plus `userId`.
 *
 * Whom to tell and when is decided by the history of Sync, which names the people; here the row of each of them is
 * built and sent by the rules of the list ({@see JournalMerge}): the record read through the port, a guest bound by
 * the chats they are in now, the row built by {@see SyncCallRecord}, and no row for a call whose chat im does not
 * have. A call named under a chat that is not its own is not sent either: the event is stale or not of this call.
 * Guest membership is read once for the chat and the guests of the event. If that read fails, each guest is checked
 * on their own, with the same isolation of failures as the row delivery.
 *
 * The records are read once for the event, and so is the chat: the rows of all the people are built at once
 * ({@see SyncCallRecord::buildOfPeople()}), each the row the list gives that person. Each row is sent on its own: a
 * failure for one person is a line of the journal of the module - the class of what was thrown and where, without
 * the people - and the next person is still sent. Should the rows fail to build at once, they are built person by
 * person, as the list builds them, so a failure that belongs to one person still costs that person alone the row.
 * Nothing here publishes the counter of missed calls or touches the old journal.
 */
final class SyncCallLivePush
{
	private const COMMAND_ADD = 'Add';

	private readonly SyncCallSource $source;

	private readonly SyncCallRecord $records;

	private readonly CallLogService $journal;

	private readonly \Closure $send;

	/**
	 * @param (\Closure(string, array): void)|null $send sends the row to the person of its `userId` under the
	 *     command; {@see CallLogPushService::sendCallLog()} by default
	 */
	public function __construct(
		?SyncCallSource $source = null,
		?SyncCallRecord $records = null,
		?CallLogService $journal = null,
		?\Closure $send = null,
	)
	{
		$this->source = $source ?? new ProviderSyncCallSource();
		$this->records = $records ?? new SyncCallRecord();
		$this->journal = $journal ?? new CallLogService();
		$this->send = $send ?? static function (string $command, array $params): void {
			CallLogPushService::sendCallLog($command, $params);
		};
	}

	/**
	 * @param int $chatId the chat of the call
	 * @param list<int> $userIds the people whose record of the call has appeared or changed
	 */
	public function push(int $chatId, string $callKey, array $userIds): void
	{
		// Nothing to deliver without pull, so nothing is read.
		if (!Loader::includeModule('pull'))
		{
			return;
		}

		$userIds = array_values(array_unique(array_filter(
			$userIds,
			static fn(mixed $userId): bool => is_int($userId) && $userId > 0,
		)));
		if ($userIds === [])
		{
			return;
		}

		$entries = $this->source->recordsOfCall($callKey, $userIds);
		try
		{
			$this->journal->preloadGuestFlags(array_keys($entries));
		}
		catch (\Throwable $exception)
		{
			// Only a warm-up: the flag of each person is still read on its own.
			Logger::getInstance()->error(
				'Failed to warm up the guest flags for the live rows of a Sync call: ' . get_class($exception)
				. ' at ' . $exception->getFile() . ':' . $exception->getLine()
			);
		}
		try
		{
			$guestMembers = $this->getGuestMembers($chatId, $entries);
		}
		catch (\Throwable $exception)
		{
			// Check person by person below, keeping a failed read from granting access or stopping other recipients.
			$this->logFailure($exception);
			$guestMembers = null;
		}

		$recipients = [];
		foreach ($entries as $userId => $entry)
		{
			try
			{
				if ($this->isRecipient($chatId, $userId, $entry, $guestMembers))
				{
					$recipients[$userId] = $entry;
				}
			}
			catch (\Throwable $exception)
			{
				$this->logFailure($exception);
			}
		}
		if ($recipients === [])
		{
			return;
		}

		try
		{
			$rows = $this->records->buildOfPeople($recipients);
		}
		catch (\Throwable $exception)
		{
			// Built person by person below: a failure that belongs to one person costs that person alone the row.
			$this->logFailure($exception);
			$rows = null;
		}

		foreach ($recipients as $userId => $entry)
		{
			try
			{
				$this->pushTo($userId, $rows === null ? $this->records->build([$entry], $userId)[0] : $rows[$userId]);
			}
			catch (\Throwable $exception)
			{
				$this->logFailure($exception);
			}
		}
	}

	/**
	 * @param array<int, SyncCallEntry> $entries
	 * @return array<int, true> Current guest members, read afresh for every push.
	 */
	private function getGuestMembers(int $chatId, array $entries): array
	{
		$guestIds = [];
		foreach ($entries as $userId => $entry)
		{
			if ($entry->chatId === $chatId && $this->journal->isGuestUser($userId))
			{
				$guestIds[] = $userId;
			}
		}
		if ($guestIds === [])
		{
			return [];
		}

		$rows = RelationTable::query()
			->setSelect(['USER_ID'])
			->where('CHAT_ID', $chatId)
			->whereIn('USER_ID', $guestIds)
			->exec()
		;
		$members = [];
		while ($row = $rows->fetch())
		{
			$members[(int)$row['USER_ID']] = true;
		}

		return $members;
	}

	/**
	 * @param array<int, true>|null $guestMembers Null falls back to the individual membership read.
	 */
	private function isRecipient(int $chatId, int $userId, SyncCallEntry $entry, ?array $guestMembers): bool
	{
		if ($entry->chatId !== $chatId)
		{
			return false;
		}

		if (!$this->journal->isGuestUser($userId))
		{
			return true;
		}

		return $guestMembers === null
			? in_array($chatId, $this->journal->getGuestChatIds($userId, true) ?? [], true)
			: isset($guestMembers[$userId])
		;
	}

	private function pushTo(int $userId, array $row): void
	{
		// The data of a row is empty only when im does not have the chat: the list hands no such row out.
		if (($row['callData'] ?? []) === [])
		{
			return;
		}

		($this->send)(self::COMMAND_ADD, $row + ['userId' => $userId]);
	}

	private function logFailure(\Throwable $exception): void
	{
		Logger::getInstance()->error(
			'Failed to push the live row of a Sync call: ' . get_class($exception)
			. ' at ' . $exception->getFile() . ':' . $exception->getLine()
		);
	}
}
