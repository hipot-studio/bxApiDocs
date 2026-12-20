<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

use Bitrix\Call\Integration\Im\SyncCallChatReader;
use Bitrix\Call\Model\CallUserLogTable;
use Bitrix\Call\Repository\CallParticipantsRepository;
use Bitrix\Main\Type\DateTime;

/**
 * A call of Sync in the form of a row of the journal: the keys of a row of an old call of a chat, in their order,
 * with the id of the row of Sync under the sign minus - the sign is what tells the two sources apart on the way back.
 *
 * The chat part of the row is what the old row of the same chat shows the person
 * ({@see \Bitrix\Call\Integration\Chat}): a private chat goes by the name, the avatar and the color of the other
 * side, any other chat by its own. It is read from im for the whole page at once ({@see SyncCallChatReader}) - the
 * chats, their numbers of people, the other sides of the private ones and those people - so a page costs the same few
 * queries whatever number of chats it holds. No call stands behind such a row, so the roster of a non-private chat
 * is told by the members of the chat: the preview and the total of the old row of a group call, read for the page at
 * once ({@see CallParticipantsRepository::getChatPreviews()}), and the same empty roster as there for whoever is no
 * longer in the chat. The mark of the Copilot outcomes is never set.
 *
 * A call whose chat im does not have makes a row without data. The journal hands no such row out
 * ({@see JournalMerge}), and the roster and the deletion of the call answer as for a call that is not there.
 */
class SyncCallRecord
{
	private readonly SyncCallChatReader $chats;

	public function __construct(CallParticipantsRepository $participants = new CallParticipantsRepository())
	{
		$this->chats = new SyncCallChatReader($participants);
	}

	/**
	 * Whether im has the chat of a call of Sync, told the way build() tells it.
	 */
	public static function isChatFound(int $chatId): bool
	{
		return SyncCallChatReader::isChatFound($chatId);
	}

	/**
	 * @param list<SyncCallEntry> $entries
	 * @param int $userId The person whose journal is read.
	 * @return list<array> Rows of the answer of the journal, in the order of the entries; a call whose chat im does not
	 *     have gets an empty callData.
	 */
	public function build(array $entries, int $userId): array
	{
		if ($entries === [])
		{
			return [];
		}

		$chatIds = array_values(array_unique(array_map(
			static fn(SyncCallEntry $entry): int => $entry->chatId,
			$entries,
		)));
		$chats = $this->chats->chatsOf($chatIds, $userId);

		return array_map(
			fn(SyncCallEntry $entry): array => $this->rowOf($entry, $userId, $chats[$entry->chatId] ?? null),
			$entries,
		);
	}

	/**
	 * The rows of one call for several people at once - the live row of a call goes to everyone named in its event.
	 * Each row is the one build() gives that person for the record; the chat of a record is read once for all the
	 * people of the records of that chat ({@see SyncCallChatReader::chatOfPeople()}), not once per person.
	 *
	 * @param array<int, SyncCallEntry> $entries The record of each person, by person.
	 * @return array<int, array> Rows of the answer of the journal, by person, in the order of the entries; a call whose
	 *     chat im does not have gets an empty callData.
	 */
	public function buildOfPeople(array $entries): array
	{
		$peopleByChat = [];
		foreach ($entries as $userId => $entry)
		{
			$peopleByChat[$entry->chatId][] = (int)$userId;
		}

		$chats = [];
		foreach ($peopleByChat as $chatId => $userIds)
		{
			$chats[$chatId] = $this->chats->chatOfPeople((int)$chatId, $userIds);
		}

		$rows = [];
		foreach ($entries as $userId => $entry)
		{
			$userId = (int)$userId;
			$rows[$userId] = $this->rowOf($entry, $userId, $chats[$entry->chatId][$userId] ?? null);
		}

		return $rows;
	}

	/**
	 * @param array|null $chat The chat part of the row, see SyncCallChatReader::chatsOf(); null - the chat is not
	 *     found.
	 */
	private function rowOf(SyncCallEntry $entry, int $userId, ?array $chat): array
	{
		$isOwn = $entry->initiatorUserId === $userId;

		return [
			'id' => -$entry->id,
			'sourceType' => CallUserLogTable::SOURCE_TYPE_CALL,
			'sourceCallId' => -$entry->id,
			'status' => $this->statusOf($entry, $isOwn),
			'statusTime' => DateTime::createFromTimestamp($entry->startedAt)->format(\DateTime::ATOM),
			'type' => $isOwn ? CallUserLogTable::DIRECTION_OUTGOING : CallUserLogTable::DIRECTION_INCOMING,
			'isUnseen' => $entry->isMissed && !$entry->isSeen,
			'callUuid' => null,
			'callData' => $chat === null ? [] : $this->callDataOf($entry, $chat),
		];
	}

	private function statusOf(SyncCallEntry $entry, bool $isOwn): string
	{
		return match (true)
		{
			$isOwn => CallUserLogTable::STATUS_INITIATED,
			$entry->isMissed => CallUserLogTable::STATUS_MISSED,
			$entry->outcome === SyncCallEntry::OUTCOME_DECLINED => CallUserLogTable::STATUS_DECLINED,
			default => CallUserLogTable::STATUS_ANSWERED,
		};
	}

	/**
	 * The keys of callData of an old row of a chat call, in their order (CallLogService::getImCallData()).
	 */
	private function callDataOf(SyncCallEntry $entry, array $chat): array
	{
		$callData = [
			'chatId' => $entry->chatId,
			'title' => $chat['title'],
			'avatar' => $chat['avatar'],
			'color' => $chat['color'],
			'duration' => $entry->outcome === SyncCallEntry::OUTCOME_HELD ? ($entry->durationSec ?? 0) : 0,
			'userCount' => $chat['userCount'],
			'dialogId' => $chat['dialogId'],
			'chatType' => $chat['chatType'],
		];
		if ($chat['chatType'] !== SyncCallChatReader::CHAT_TYPE_PRIVATE)
		{
			$callData['participants'] = $chat['participants'];
			$callData['participantsTotal'] = $chat['participantsTotal'];
		}
		$callData['hasFollowUp'] = false;

		return $callData;
	}
}
