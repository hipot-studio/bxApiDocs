<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

use Bitrix\Call\Integration\Chat as ChatIntegration;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\Helper;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Search\Content;

/**
 * The chats a page of the calls of Sync is narrowed to: the search of the journal and the cut of a guest.
 *
 * A call of Sync carries no text of its own, so it is found by its chat: a group chat by its title in the index of
 * the titles of module im, a private chat by the name of the companion in the directory of the portal - the way the
 * search of the journal finds the people of a call ({@see ParticipantSearch}). Both are asked only among the chats of
 * the history of Sync of the person, and for a guest only among the chats they are in right now.
 *
 * Every step is a query over a list of ids, nothing is compared in PHP. The history is read once per search, and only
 * when the query has a word to search by. The people of a name come from the ParticipantSearch it is given: the one
 * of the journal has read them already when the old rows were searched first.
 */
class SyncCallSearch
{
	private ?bool $titleFulltext = null;

	public function __construct(
		private readonly SyncCallSource $source,
		private readonly SearchExpression $searchExpression = new SearchExpression(),
		private readonly ParticipantSearch $participantSearch = new ParticipantSearch(),
	)
	{
	}

	/**
	 * @param int $userId The person whose journal is read.
	 * @param string $search The query, normalized the way the journal normalizes it; empty when there is none.
	 * @param list<int>|null $guestChatIds The chats a guest is in right now; null for anybody but a guest.
	 * @return list<int>|null The chats the calls of Sync are read from; null - any chat.
	 */
	public function chatsOf(int $userId, string $search, ?array $guestChatIds): ?array
	{
		if ($search === '')
		{
			return $guestChatIds;
		}

		$expression = $this->searchExpression->build($search);
		if ($expression === '' || !Loader::includeModule('im'))
		{
			return [];
		}

		$groupIds = [];
		$directIds = [];
		foreach ($this->source->chatsOfUser($userId) as $chat)
		{
			if ($guestChatIds !== null && !in_array($chat['chatId'], $guestChatIds, true))
			{
				continue;
			}

			if ($chat['kind'] === SyncCallEntry::KIND_GROUP)
			{
				$groupIds[] = $chat['chatId'];
			}
			else
			{
				$directIds[] = $chat['chatId'];
			}
		}

		return array_values(array_unique(array_merge(
			$this->groupsByTitle($groupIds, $search, $expression),
			$this->directsByCompanion($directIds, $userId, $search, $expression),
		)));
	}

	/**
	 * The group chats whose title carries the query, asked the way the journal asks its own index when the titles
	 * have a fulltext index, and word by word otherwise.
	 *
	 * @param list<int> $groupIds
	 * @return list<int>
	 */
	private function groupsByTitle(array $groupIds, string $search, string $expression): array
	{
		if ($groupIds === [])
		{
			return [];
		}

		$query = $this->titleFulltext()
			? $this->titleMatchQuery($groupIds, $expression)
			: $this->titleWordsQuery($groupIds, $search)
		;

		return $query === null ? [] : $this->chatIdsOf($query);
	}

	/**
	 * The fulltext way: the expression of the journal against the index of the titles.
	 *
	 * Returned unexecuted so that a test can read its shape: inside the transaction of a case InnoDB does not refresh
	 * a fulltext index, so a title seeded by the case is not found by it.
	 *
	 * @param list<int> $groupIds Not empty.
	 */
	public function titleMatchQuery(array $groupIds, string $expression): Query
	{
		return ChatIntegration::queryTitleIndexOfChats($groupIds)
			->setSelect(['CHAT_ID'])
			->whereMatch('SEARCH_TITLE', $expression)
		;
	}

	/**
	 * The way without the index: every word of the query as the start of a word of the title.
	 *
	 * The title is held the way im writes it - rot13 of the text, signs replaced with spaces, the case kept - so the
	 * words are turned the same way and compared without the case: LIKE on MySQL and ILIKE on PostgreSQL, which the
	 * core makes of the operator. Not the fallback of im itself: it matches the start of the whole title and would
	 * not find "Marketing department" by "department", which the search of the journal does.
	 *
	 * @param list<int> $groupIds Not empty.
	 * @return Query|null Null when the query has no word.
	 */
	public function titleWordsQuery(array $groupIds, string $search): ?Query
	{
		$words = Helper::splitWords(Content::prepareStringToken($search));
		if ($words === [])
		{
			return null;
		}

		$query = ChatIntegration::queryTitleIndexOfChats($groupIds)
			->setSelect(['CHAT_ID'])
		;
		foreach ($words as $word)
		{
			$word = str_replace('_', '\\_', (string)$word);
			$query->where(
				Query::filter()
					->logic('or')
					->whereLike('SEARCH_TITLE', $word . '%')
					->whereLike('SEARCH_TITLE', '% ' . $word . '%')
			);
		}

		return $query;
	}

	/**
	 * The private chats whose companion carries the name of the query.
	 *
	 * The people come from the directory as the search of the journal reads it, up to its limit. Past the limit the
	 * name is looked for among the companions of these chats alone: a private chat is found only through its
	 * companion, so the answer is the same and the list is bounded by the history.
	 *
	 * @param list<int> $directIds
	 * @return list<int>
	 */
	private function directsByCompanion(array $directIds, int $userId, string $search, string $expression): array
	{
		if ($directIds === [] || !$this->searchExpression->mayCarryAName($search))
		{
			return [];
		}

		$people = $this->matchedUserIds($expression, $userId);
		if (count($people) > ParticipantSearch::MATCHED_USERS_LIMIT)
		{
			$mateIds = $this->userIdsOf(
				ChatIntegration::queryRelationsOfChats($directIds)
					->setSelect(['USER_ID'])
					->whereNot('USER_ID', $userId)
			);
			$people = $mateIds === [] ? [] : $this->matchedCompanionIds($expression, $userId, $mateIds);
		}

		if ($people === [])
		{
			return [];
		}

		return $this->chatIdsOf(
			ChatIntegration::queryRelationsOfChats($directIds)
				->setSelect(['CHAT_ID'])
				->whereIn('USER_ID', $people)
		);
	}

	/**
	 * Whether the titles of chats have their fulltext index. Read only: the option of im is not written here, and
	 * the answer is kept for the lifetime of this object.
	 */
	protected function titleFulltext(): bool
	{
		if ($this->titleFulltext !== null)
		{
			return $this->titleFulltext;
		}

		if (Option::get('im', 'search_title_fulltext_index_created', 'N') === 'Y')
		{
			return $this->titleFulltext = true;
		}

		$connection = Application::getConnection();
		$sql = match ($connection->getType())
		{
			'mysql' => "SHOW INDEX FROM b_im_chat_index where Index_type = 'FULLTEXT' and Column_name = 'SEARCH_TITLE'",
			'pgsql' => "select indexname from pg_indexes where tablename = 'b_im_chat_index'"
				. " and indexdef like '%to_tsvector%search_title%'",
			default => null,
		};

		return $this->titleFulltext = $sql !== null && (bool)$connection->query($sql)->fetch();
	}

	/**
	 * The directory as the search of the old rows reads it: given the ParticipantSearch of the journal, one page asks
	 * it once for both (@see ParticipantSearch::directoryPeopleOf()).
	 *
	 * Protected because the directory is a fulltext index: a person seeded by a test is not in it before the commit.
	 *
	 * @internal Widened for the tests of the search and for nothing else.
	 * @return list<int>
	 */
	protected function matchedUserIds(string $expression, int $userId): array
	{
		return array_values(array_unique($this->participantSearch->directoryPeopleOf($expression, $userId)));
	}

	/**
	 * @internal Widened for the tests of the search and for nothing else.
	 * @param list<int> $mateIds Not empty.
	 * @return list<int>
	 */
	protected function matchedCompanionIds(string $expression, int $userId, array $mateIds): array
	{
		return $this->userIdsOf($this->participantSearch->matchedCompanionsQuery($expression, $userId, $mateIds));
	}

	/**
	 * @return list<int>
	 */
	private function userIdsOf(Query $query): array
	{
		return array_values(array_unique(array_map(
			static fn(array $row): int => (int)$row['USER_ID'],
			$query->fetchAll(),
		)));
	}

	/**
	 * @return list<int>
	 */
	private function chatIdsOf(Query $query): array
	{
		return array_values(array_unique(array_map(
			static fn(array $row): int => (int)$row['CHAT_ID'],
			$query->fetchAll(),
		)));
	}
}
