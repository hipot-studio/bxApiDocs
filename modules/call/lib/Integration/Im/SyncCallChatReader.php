<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\Im;

use Bitrix\Call\Logger\Logger;
use Bitrix\Call\Repository\CallParticipantsRepository;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\Model\RelationTable;
use Bitrix\Im\Text;
use Bitrix\Im\V2\Chat as ImChat;
use Bitrix\Im\V2\Chat\NullChat;
use Bitrix\Im\V2\Entity\User\Field\NameResolver;
use Bitrix\Main\Loader;

/**
 * The chats of the calls of Sync as the journal shows them to the person, read from im for a page at once
 * ({@see \Bitrix\Call\Service\CallLog\SyncCallRecord}).
 *
 * What is shown of a chat is what the old row of the same chat shows ({@see \Bitrix\Call\Integration\Chat}): a private
 * chat goes by the name, the avatar and the color of the other side, any other chat by its own. The chats, their
 * numbers of people, the other sides of the private ones and those people are read for the whole page, so a page
 * costs the same few queries whatever number of chats it holds. The roster of a non-private chat is told by its
 * members: the previews of the chats the person is in right now ({@see CallParticipantsRepository::getChatPreviews()}).
 * The live row of a call goes to many people at once, so one chat is read for all of them at once too (chatOfPeople()).
 *
 * @internal
 */
class SyncCallChatReader
{
	public const
		CHAT_TYPE_PRIVATE = 'private',
		CHAT_TYPE_VIDEOCONF = 'videoconf',
		CHAT_TYPE_GROUP = 'group'
	;

	private const UNTITLED_CHAT = 'Untitled Chat';

	public function __construct(
		private readonly CallParticipantsRepository $participants = new CallParticipantsRepository(),
	)
	{
	}

	/**
	 * Whether im has the chat, told the way chatsOf() tells it.
	 */
	public static function isChatFound(int $chatId): bool
	{
		return $chatId > 0 && Loader::includeModule('im') && self::isFound(ImChat::getInstance($chatId), $chatId);
	}

	/**
	 * The chat part of the rows, by chat: what the person sees of each chat that exists.
	 *
	 * @param list<int> $chatIds
	 * @return array<int, array{title: string, avatar: string, color: string, userCount: int, dialogId: string,
	 *     chatType: string, participants: array, participantsTotal: int}>
	 */
	public function chatsOf(array $chatIds, int $userId): array
	{
		$chatIds = array_values(array_filter($chatIds, static fn(int $chatId): bool => $chatId > 0));
		if ($chatIds === [] || !Loader::includeModule('im'))
		{
			return [];
		}

		ImChat::fillInstances($chatIds);
		$chats = [];
		$privateChatIds = [];
		foreach ($chatIds as $chatId)
		{
			$chat = ImChat::getInstance($chatId);
			if (!self::isFound($chat, $chatId))
			{
				continue;
			}

			$chats[$chatId] = $chat;
			if ($chat->getType() === ImChat::IM_TYPE_PRIVATE)
			{
				$privateChatIds[] = $chatId;
			}
		}
		if ($chats === [])
		{
			return [];
		}

		$sharedChatIds = array_values(array_diff(array_keys($chats), $privateChatIds));
		$userCounts = $this->userCountsOf($sharedChatIds);
		$previews = $this->previewsOf($sharedChatIds, $userId);
		$companions = $this->companionsOf($privateChatIds, $userId);
		$people = $this->peopleOf(array_values(array_unique($companions)));

		$result = [];
		foreach ($chats as $chatId => $chat)
		{
			$companionId = $companions[$chatId] ?? null;
			$result[$chatId] = $this->partOf(
				$chat,
				$chatId,
				$companionId,
				$people[$companionId] ?? null,
				$userCounts[$chatId] ?? 0,
				$previews[$chatId] ?? null,
			);
		}

		return $result;
	}

	/**
	 * The chat part of the rows of one chat for several people at once, by person: what chatsOf() gives each of them
	 * for this chat. The chat, its number of people and its preview are read once for all of them and the membership
	 * of all of them by one query; the other side of a private chat depends on the person and is read as chatsOf()
	 * reads it, for each of them.
	 *
	 * @param list<int> $userIds
	 * @return array<int, array> By person, as chatsOf() gives the chat; empty when im does not have the chat.
	 */
	public function chatOfPeople(int $chatId, array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter($userIds, static fn(int $userId): bool => $userId > 0)));
		if ($chatId <= 0 || $userIds === [] || !Loader::includeModule('im'))
		{
			return [];
		}

		$chat = ImChat::getInstance($chatId);
		if (!self::isFound($chat, $chatId))
		{
			return [];
		}

		$result = [];
		if ($chat->getType() === ImChat::IM_TYPE_PRIVATE)
		{
			foreach ($userIds as $userId)
			{
				$part = $this->chatsOf([$chatId], $userId)[$chatId] ?? null;
				if ($part !== null)
				{
					$result[$userId] = $part;
				}
			}

			return $result;
		}

		$userCount = $this->userCountsOf([$chatId])[$chatId] ?? 0;
		[$memberIds, $preview] = $this->previewOfMembers($chatId, $userIds);
		foreach ($userIds as $userId)
		{
			$result[$userId] = $this->partOf(
				$chat,
				$chatId,
				null,
				null,
				$userCount,
				in_array($userId, $memberIds, true) ? $preview : null,
			);
		}

		return $result;
	}

	/**
	 * What the person sees of the chat.
	 *
	 * @param int|null $companionId The other side of a private chat; null - not found or not a private chat.
	 * @param array|null $companion The other side as peopleOf() gives them.
	 * @param int $userCount USER_COUNT of a non-private chat.
	 * @param array{participants: array, total: int}|null $preview Null - the person is given no roster.
	 */
	private function partOf(
		ImChat $chat,
		int $chatId,
		?int $companionId,
		?array $companion,
		int $userCount,
		?array $preview,
	): array
	{
		$chatType = $this->chatTypeOf($chat);
		if ($chatType === self::CHAT_TYPE_PRIVATE)
		{
			$look = $this->lookOfPerson($companionId, $companion);
		}
		else
		{
			$look = $this->lookOfChat($chat);
		}

		return $look + [
			// im keeps no count of people for a private chat; the old row counts both of its sides.
			'userCount' => $chatType === self::CHAT_TYPE_PRIVATE
				? ($companionId !== null ? 2 : 1)
				: $userCount,
			// A private chat whose other side is not found still opens as a chat.
			'dialogId' => $companionId !== null ? (string)$companionId : 'chat' . $chatId,
			'chatType' => $chatType,
			'participants' => $preview['participants'] ?? [],
			'participantsTotal' => $preview['total'] ?? 0,
		];
	}

	private static function isFound(ImChat $chat, int $chatId): bool
	{
		return !($chat instanceof NullChat) && (int)$chat->getId() === $chatId;
	}

	private function chatTypeOf(ImChat $chat): string
	{
		if ($chat->getType() === ImChat::IM_TYPE_PRIVATE)
		{
			return self::CHAT_TYPE_PRIVATE;
		}

		return $chat->getEntityType() === ImChat::ENTITY_TYPE_VIDEOCONF
			? self::CHAT_TYPE_VIDEOCONF
			: self::CHAT_TYPE_GROUP
		;
	}

	/**
	 * A non-private chat as Chat::toPullFormat() gives it, which is what the old row reads.
	 *
	 * @return array{title: string, avatar: string, color: string}
	 */
	private function lookOfChat(ImChat $chat): array
	{
		return [
			'title' => (string)Text::decodeEmoji((string)$chat->getTitle()) ?: self::UNTITLED_CHAT,
			'avatar' => $chat->getAvatar(true),
			'color' => (string)$chat->getColor(true),
		];
	}

	/**
	 * The other side of a private chat as \Bitrix\Im\User shows it: the full name, the avatar and the color.
	 *
	 * @param array|null $fields The person as CIMContactList::GetUserData() gives them; null - not found.
	 * @return array{title: string, avatar: string, color: string}
	 */
	private function lookOfPerson(?int $personId, ?array $fields): array
	{
		if ($personId === null || $fields === null)
		{
			return ['title' => self::UNTITLED_CHAT, 'avatar' => '', 'color' => ''];
		}

		$name = (new NameResolver($personId))->getName() ?? (string)($fields['name'] ?? '');

		return [
			'title' => $name ?: self::UNTITLED_CHAT,
			'avatar' => (string)($fields['avatar'] ?? ''),
			'color' => (string)($fields['color'] ?? ''),
		];
	}

	/**
	 * USER_COUNT of the chats in one query: Chat::getUserCount() reads it per chat for a chat taken from the cache.
	 *
	 * @param list<int> $chatIds
	 * @return array<int, int>
	 */
	private function userCountsOf(array $chatIds): array
	{
		if ($chatIds === [])
		{
			return [];
		}

		$rows = ChatTable::query()
			->setSelect(['ID', 'USER_COUNT'])
			->whereIn('ID', $chatIds)
			->fetchAll()
		;

		$counts = [];
		foreach ($rows as $row)
		{
			$counts[(int)$row['ID']] = max(0, (int)$row['USER_COUNT']);
		}

		return $counts;
	}

	/**
	 * The previews of the non-private chats the person is a member of right now, as the old row gives its roster
	 * only to a member of the chat of its call: the relation of the person to the chat is all that is asked
	 * (CallLogService::isChatMember()). A preview that cannot be read costs the rows their faces and nothing else,
	 * as on the old row.
	 *
	 * @param list<int> $chatIds
	 * @return array<int, array{participants: array, total: int}> By chat, of the chats of the person alone.
	 */
	private function previewsOf(array $chatIds, int $userId): array
	{
		if ($chatIds === [])
		{
			return [];
		}

		try
		{
			$memberOf = array_map(
				static fn(array $row): int => (int)$row['CHAT_ID'],
				RelationTable::query()
					->setSelect(['CHAT_ID'])
					->whereIn('CHAT_ID', $chatIds)
					->where('USER_ID', $userId)
					->fetchAll(),
			);

			return $memberOf === [] ? [] : $this->participants->getChatPreviews($memberOf);
		}
		catch (\Throwable $exception)
		{
			Logger::getInstance()->error(
				"Failed to read the members of the chats of the calls of Sync for user {$userId}: "
				. $exception->getMessage()
			);

			return [];
		}
	}

	/**
	 * Which of the people are members of a non-private chat right now, by one query, and the preview of the chat if
	 * any of them is, read once for all of them - the rule of previewsOf() for one chat and many people. A preview
	 * that cannot be read costs all of them their faces and nothing else, as there.
	 *
	 * @param list<int> $userIds
	 * @return array{0: list<int>, 1: array{participants: array, total: int}|null} The members among the people and
	 *     the preview; no members - no preview.
	 */
	private function previewOfMembers(int $chatId, array $userIds): array
	{
		try
		{
			$memberIds = array_map(
				static fn(array $row): int => (int)$row['USER_ID'],
				RelationTable::query()
					->setSelect(['USER_ID'])
					->where('CHAT_ID', $chatId)
					->whereIn('USER_ID', $userIds)
					->fetchAll(),
			);
			if ($memberIds === [])
			{
				return [[], null];
			}

			return [$memberIds, $this->participants->getChatPreviews([$chatId])[$chatId] ?? null];
		}
		catch (\Throwable $exception)
		{
			Logger::getInstance()->error(
				"Failed to read the members of the chat {$chatId} of a call of Sync for its people: "
				. $exception->getMessage()
			);

			return [[], null];
		}
	}

	/**
	 * The other side of each private chat.
	 *
	 * @param list<int> $chatIds
	 * @return array<int, int> Person by chat.
	 */
	private function companionsOf(array $chatIds, int $userId): array
	{
		if ($chatIds === [])
		{
			return [];
		}

		$rows = RelationTable::query()
			->setSelect(['CHAT_ID', 'USER_ID'])
			->whereIn('CHAT_ID', $chatIds)
			->whereNot('USER_ID', $userId)
			->fetchAll()
		;

		$companions = [];
		foreach ($rows as $row)
		{
			$companions[(int)$row['CHAT_ID']] = (int)$row['USER_ID'];
		}

		return $companions;
	}

	/**
	 * The people in one query, read the way \Bitrix\Im\User reads one of them. Not cached: that read keeps its cache
	 * per set of ids, and the set of a page is a new one almost every time.
	 *
	 * @param list<int> $userIds
	 * @return array<int, array> Fields by person.
	 */
	private function peopleOf(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$data = \CIMContactList::GetUserData([
			'ID' => $userIds,
			'PHONES' => 'Y',
			'EXTRA_FIELDS' => 'Y',
			'DATE_ATOM' => 'N',
			'SHOW_ONLINE' => 'N',
			'USE_CACHE' => 'N',
		]);

		$people = [];
		$users = is_array($data) && is_array($data['users'] ?? null) ? $data['users'] : [];
		foreach ($users as $id => $fields)
		{
			if (is_array($fields))
			{
				$people[(int)$id] = $fields;
			}
		}

		return $people;
	}
}
