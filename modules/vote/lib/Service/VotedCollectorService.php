<?php

namespace Bitrix\Vote\Service;

use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Text\Emoji;
use Bitrix\Vote\Attach;
use Bitrix\Vote\EventAnswerTable;
use Bitrix\Vote\EventQuestionTable;
use Bitrix\Vote\EventTable;
use Bitrix\Vote\Integration\Mobile\MobileUserProvider;
use Bitrix\Vote\Model\Dto\VotedIdPage;
use Bitrix\Vote\Model\Dto\VotedUserPage;
use Bitrix\Vote\Service\UserProvider\BaseUserProvider;
use Bitrix\Vote\Service\UserProvider\UserProviderContract;
use Bitrix\Vote\Vote\Anonymity;
use JsonSerializable;

class VotedCollectorService
{
	private const OWN_ANSWER_PAGE_SIZE = 20;

	private UserProviderContract $provider;

	public function __construct(
		bool $isMobileUserFormatter = false,
	) {
		$this->provider = $isMobileUserFormatter ? new MobileUserProvider() : new BaseUserProvider();
	}

	/**
	 * @param Attach $attach
	 * @param int $pageSize
	 *
	 * @return array<int, list<JsonSerializable>>
	 */
	public function getByAttach(Attach $attach, int $pageSize = 50): array
	{
		if (!$this->isVoterListOpen($attach))
		{
			return [];
		}

		$userIds = [];
		$byAnswers = [];
		foreach ($attach['QUESTIONS'] ?? [] as $question)
		{
			foreach ($question['ANSWERS'] ?? [] as $answer)
			{
				if (isset($answer['COUNTER']) && (int)$answer['COUNTER'] > 0)
				{
					$answerId = (int)($answer['ID'] ?? 0);
					$byAnswers[$answerId] = $this->getAnsweredUserIds($answerId, $pageSize)->userIds;
					$userIds += $byAnswers[$answerId];
				}
			}
		}

		if (empty($userIds))
		{
			return [];
		}

		$formattedUsers = $this->provider->getByUserIds($userIds)->toArray();

		$formattedByAnswers = [];
		foreach ($byAnswers as $answerId => $answerUserIds)
		{
			$formatedAnswerUsersById = array_intersect_key($formattedUsers, $answerUserIds);
			$sortedUsers = $this->getUsersInIdOrder($formatedAnswerUsersById, $answerUserIds);
			$formattedByAnswers[$answerId] = array_values($sortedUsers);
		}

		return $formattedByAnswers;
	}

	/**
	 * @param Attach $attach
	 * @param int $answerId
	 * @param int $pageSize
	 * @param int $page
	 *
	 * @return VotedUserPage
	 */
	public function getByAnswerId(Attach $attach, int $answerId, int $pageSize = 50, int $page = 1): VotedUserPage
	{
		if (!$this->isVoterListOpen($attach))
		{
			return new VotedUserPage(
				pageSize: $pageSize,
				page: $page,
				totalCount: 0,
				items: [],
			);
		}

		$userIdsPage = $this->getAnsweredUserIds($answerId, $pageSize, $page);
		$formattedUsers = $this->provider->getByUserIds($userIdsPage->userIds)->toArray();
		$sortedUsers = $this->getUsersInIdOrder($formattedUsers, $userIdsPage->userIds);

		return new VotedUserPage(
			pageSize: $pageSize,
			page: $page,
			totalCount: $userIdsPage->totalCount,
			items: array_values($sortedUsers),
		);
	}

	/**
	 * Returns a page of the texts of the own answer: rows of valid votes after $afterId in the order of their ids.
	 *
	 * @param Attach $attach
	 * @param int $ownAnswerId
	 * @param int $afterId ID of the last row of the previous page, 0 - the first page.
	 *
	 * @return array{
	 *     items: list<array{id: int, text: string, user: JsonSerializable|null}>,
	 *     hasMore: bool,
	 *     nextAfterId: int|null,
	 * }
	 */
	public function getOwnAnswerPage(Attach $attach, int $ownAnswerId, int $afterId): array
	{
		$rows = EventAnswerTable::getList([
			'select' => [
				'ID',
				'MESSAGE',
				'VISIBLE' => 'EVENT.VISIBLE',
				'AUTH_USER_ID' => 'EVENT.USER.AUTH_USER_ID',
			],
			'filter' => [
				'=ANSWER_ID' => $ownAnswerId,
				'>ID' => $afterId,
				'=EVENT.VOTE_ID' => (int)$attach->getVoteId(),
				'=EVENT.VALID' => 'Y',
			],
			'order' => ['ID' => 'ASC'],
			'limit' => self::OWN_ANSWER_PAGE_SIZE + 1,
			'runtime' => [
				(new Reference(
					'EVENT_QUESTION',
					EventQuestionTable::class,
					Join::on('this.EVENT_QUESTION_ID', 'ref.ID'),
				))->configureJoinType(Join::TYPE_INNER),
				(new Reference(
					'EVENT',
					EventTable::class,
					Join::on('this.EVENT_QUESTION.EVENT_ID', 'ref.ID'),
				))->configureJoinType(Join::TYPE_INNER),
			],
		])->fetchAll();

		$hasMore = count($rows) > self::OWN_ANSWER_PAGE_SIZE;
		$rows = array_slice($rows, 0, self::OWN_ANSWER_PAGE_SIZE);

		$isAnonymous = (int)$attach['ANONYMITY'] === Anonymity::ANONYMOUSLY;
		$userIds = [];
		foreach ($rows as $index => $row)
		{
			$userId = (int)$row['AUTH_USER_ID'];
			$isVisible = $userId > 0 && !$isAnonymous && $row['VISIBLE'] === 'Y';
			$rows[$index]['AUTH_USER_ID'] = $isVisible ? $userId : 0;
			if ($isVisible)
			{
				$userIds[$userId] = $userId;
			}
		}

		$users = $userIds ? $this->provider->getByUserIds(array_values($userIds)) : null;

		$items = [];
		foreach ($rows as $row)
		{
			$userId = (int)$row['AUTH_USER_ID'];
			$items[] = [
				'id' => (int)$row['ID'],
				'text' => OwnAnswerDisplayText::get((string)Emoji::decode((string)$row['MESSAGE'])),
				'user' => $userId > 0 ? $users?->get($userId) : null,
			];
		}

		$lastItem = end($items);

		return [
			'items' => $items,
			'hasMore' => $hasMore,
			'nextAfterId' => $hasMore && $lastItem ? $lastItem['id'] : null,
		];
	}

	/**
	 * The current anonymity of the vote wins over VISIBLE = 'Y' kept by the events cast before it changed.
	 */
	private function isVoterListOpen(Attach $attach): bool
	{
		return Anonymity::isUserVoteVisible(true, (int)($attach['ANONYMITY'] ?? Anonymity::UNDEFINED));
	}

	/**
	 * @param array<int, JsonSerializable> $usersById
	 * @param array<int, int> $sortedUserIds
	 *
	 * @return array<int, JsonSerializable>
	 */
	private function getUsersInIdOrder(array $usersById, array $sortedUserIds): array
	{
		$orderedUsers = [];
		foreach ($sortedUserIds as $userId)
		{
			if (isset($usersById[$userId]))
			{
				$orderedUsers[$userId] = $usersById[$userId];
			}
		}

		return $orderedUsers;
	}

	private function getAnsweredUserIds(int $answerId, int $pageSize =  50, int $page = 1): VotedIdPage
	{
		$dbRes = \CVoteEvent::getUserAnswerStat([],
			[
				'ANSWER_ID' => $answerId,
				'VALID' => 'Y',
				'VISIBLE' => 'Y',
				'bGetVoters' => 'Y',
				'bGetMemoStat' => 'N',
			],
			[
				'nPageSize' => max(min($pageSize, 50), 1),
				'iNumPage' => max($page, 1),
			],
		);

		$userIds = [];
		while ($res = $dbRes->fetch())
		{
			$userId = (int)($res["AUTH_USER_ID"] ?? 0);
			if ($userId)
			{
				$userIds[$userId] = $userId;
			}
		}

		return new VotedIdPage(
			pageSize: $pageSize,
			page: $page,
			totalCount: (int)$dbRes->nSelectedCount,
			userIds: $userIds,
		);
	}
}