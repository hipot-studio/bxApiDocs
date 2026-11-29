<?php

namespace Bitrix\Sign\Service;

use Bitrix\Main\DB\Order;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use Bitrix\Sign\Config;
use Bitrix\Sign\Item\SignersList;
use Bitrix\Sign\Item\SignersListUser;
use Bitrix\Sign\Item\SignersListUserCollection;
use Bitrix\Sign\Repository\SignersList\SignersListRepository;
use Bitrix\Sign\Repository\SignersList\SignersListUserOptionRepository;
use Bitrix\Sign\Repository\SignersList\SignersListUserRepository;
use Bitrix\Sign\Type\SignersList\SortField;
use Bitrix\Sign\Type\SignersList\UserOptionCode;

class SignersListService
{
	private const MAX_SOURCE_USER_COUNT = 1000;

	private readonly SignersListRepository $signersListRepository;
	private readonly SignersListUserRepository $signersListUserRepository;
	private readonly Config\Storage $config;
	private readonly SignersListUserOptionRepository $signersListUserOptionRepository;

	public function __construct(
		?SignersListRepository $signersListRepository = null,
		?SignersListUserRepository $signersListUserRepository = null,
		?Config\Storage $config = null,
		?SignersListUserOptionRepository $signersListUserOptionRepository = null,
	)
	{
		$container = Container::instance();
		$this->signersListRepository = $signersListRepository ?? $container->getSignersListRepository();
		$this->signersListUserRepository = $signersListUserRepository ?? $container->getSignersListUserRepository();
		$this->config = $config ?? Config\Storage::instance();
		$this->signersListUserOptionRepository =
			$signersListUserOptionRepository ?? $container->getSignersListUserOptionRepository()
		;
	}

	public function addUsersToList(int $listId, array $userIds, int $createdById, bool $ignoreDuplicates = false): Result
	{
		$dateCreate = new \Bitrix\Sign\Type\DateTime();

		if ($ignoreDuplicates)
		{
			$filter =
				(new ConditionTree())
					->where('LIST_ID', $listId)
					->whereIn('USER_ID', $userIds)
			;
			$existingSigners = $this->signersListUserRepository->list($filter);
			$existingUserIds = array_map(
				static fn(SignersListUser $signer): int => $signer->userId,
				$existingSigners->toArray()
			);
			$userIds = array_diff($userIds, $existingUserIds);
		}

		if (empty($userIds))
		{
			return new Result();
		}

		$signers = new SignersListUserCollection();
		foreach ($userIds as $userId)
		{
			$signers->add(
				new SignersListUser(
					listId: $listId,
					userId: $userId,
					createdById: $createdById,
					dateCreate: $dateCreate,
				)
			);
		}

		$result = $this->signersListUserRepository->add($signers);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $this->signersListRepository->updateModificationTime([$listId], $createdById, $dateCreate);
	}

	public function deleteUsersFromList(int $listId, array $userIds, int $modifiedById): Result
	{
		$dateModify = new \Bitrix\Sign\Type\DateTime();
		$delResult = $this->signersListUserRepository->deleteSignersFromList($listId, $userIds);
		$updateResult = $this->signersListRepository->updateModificationTime([$listId], $modifiedById, $dateModify);

		return $delResult->addErrors($updateResult->getErrors());
	}

	public function deleteUserFromAllLists(int $userId, int $modifiedById): Result
	{
		$dateModify = new \Bitrix\Sign\Type\DateTime();

		$filter = new ConditionTree();
		$filter->where('USER_ID', $userId);

		$signers = $this->signersListUserRepository->list($filter);
		$listIds = $signers->getListIds();

		$delResult = $this->signersListUserRepository->deleteSignerFromLists($userId, $listIds);
		$updateResult = $this->signersListRepository->updateModificationTime($listIds, $modifiedById, $dateModify);

		return $delResult->addErrors($updateResult->getErrors());
	}

	/**
	 * Drops the personal options (pins) of the user in every list. Only the deletion of the account
	 * does this: a deactivated employee may be activated again and must keep the personal order of
	 * the groups.
	 */
	public function deleteAllUserOptions(int $userId): void
	{
		$this->signersListUserOptionRepository->deleteAllByUser($userId);
	}

	/**
	 * Pins the list for the given user personally. Repeated pinning is a successful no-op.
	 */
	public function pinList(int $listId, int $userId): Result
	{
		if ($listId <= 0 || $userId <= 0)
		{
			return (new Result())->addError(
				new \Bitrix\Main\Error('List id and user id must be positive'),
			);
		}

		return $this->signersListUserOptionRepository->add($listId, $userId, UserOptionCode::Pinned);
	}

	/**
	 * Unpins the list for the given user personally. Unpinning a list which is not pinned is a no-op,
	 * non-positive identifiers are ignored: there is nothing which can fail here.
	 */
	public function unpinList(int $listId, int $userId): void
	{
		if ($listId <= 0 || $userId <= 0)
		{
			return;
		}

		$this->signersListUserOptionRepository->delete($listId, $userId, UserOptionCode::Pinned);
	}

	/**
	 * @param int[] $listIds
	 *
	 * @return int[] identifiers of the given lists pinned by the user
	 */
	public function listPinnedListIds(int $userId, array $listIds): array
	{
		return $this->signersListUserOptionRepository->listListIdsWithOption(
			$userId,
			$listIds,
			UserOptionCode::Pinned,
		);
	}

	public function renameList(int $listId, string $title, int $modifiedById): Result
	{
		if ($this->isRejectedList($listId))
		{
			return (new Result())->addError(
				new \Bitrix\Main\Error('You cannot rename the rejected list')
			);
		}

		$signersList = $this->signersListRepository->getById($listId);

		if (!$signersList)
		{
			return (new Result())->addError(
				new \Bitrix\Main\Error('List not found')
			);
		}

		$title = trim($title);

		if ($signersList->title === $title)
		{
			return new Result();
		}

		$signersList->title = $title;
		$signersList->modifiedById = $modifiedById;
		$signersList->dateModify = new \Bitrix\Sign\Type\DateTime();
		return $this->signersListRepository->update($signersList);
	}

	public function createList(string $title, int $createdById): \Bitrix\Main\ORM\Data\AddResult
	{
		$newList = new SignersList(
			title: trim($title),
			createdById: $createdById,
			id: null,
			dateCreate: new \Bitrix\Sign\Type\DateTime(),
		);

		return $this->signersListRepository->add($newList);
	}

	public function getById(int $listId): ?SignersList
	{
		return $this->signersListRepository->getById($listId);
	}

	public function list($limit = 0): \Bitrix\Sign\Item\SignersListCollection
	{
		return $this->listWithFilter(new ConditionTree(), $limit);
	}

	public function listWithFilter(
		ConditionTree $filter,
		int $limit = 0,
		int $offset = 0,
		?SortField $sortField = null,
		Order $sortDirection = Order::Desc,
		?int $pinnedForUserId = null,
	): \Bitrix\Sign\Item\SignersListCollection
	{
		$filter = $this->prepareListsFilter($filter);
		return $this->signersListRepository->list(
			$filter,
			$limit,
			$offset,
			$sortField,
			$sortDirection,
			$pinnedForUserId,
		);
	}

	public function listSigners(int $listId): SignersListUserCollection
	{
		return $this->signersListUserRepository->list((new ConditionTree())->where('LIST_ID', $listId));
	}

	/**
	 * @param list<int> $excludedUserIds
	 *
	 * @return list<int>
	 */
	public function listSignerUserIds(
		int $listId,
		int $limit = self::MAX_SOURCE_USER_COUNT + 1,
		array $excludedUserIds = [],
	): array
	{
		if ($listId < 1)
		{
			return [];
		}

		return $this->listSignerUserIdsByListIds([$listId], $limit, $excludedUserIds);
	}

	/**
	 * @param list<int> $listIds
	 * @param list<int> $excludedUserIds
	 *
	 * @return list<int>
	 */
	public function listSignerUserIdsByListIds(
		array $listIds,
		int $limit = self::MAX_SOURCE_USER_COUNT + 1,
		array $excludedUserIds = [],
	): array
	{
		$listIds = $this->normalizePositiveIds($listIds);
		$limit = min(max(0, $limit), self::MAX_SOURCE_USER_COUNT + 1);
		if ($listIds === [] || $limit === 0)
		{
			return [];
		}

		$excludedUserIds = $this->normalizePositiveIds($excludedUserIds);
		$intranetUserQuery = UserTable::query()
			->setSelect(['ID'])
			->where('ACTIVE', 'Y')
			->where('REAL_USER', 'expr', true)
			->where('UF_DEPARTMENT', '!=', false)
		;
		$filter = (new ConditionTree())
			->whereIn('LIST_ID', $listIds)
			->where('USER_ID', '>', 0)
			->whereIn('USER_ID', $intranetUserQuery)
		;
		if ($excludedUserIds !== [])
		{
			$filter->whereNotIn('USER_ID', $excludedUserIds);
		}

		return $this->signersListUserRepository->listUniqueUserIdsByFilter($filter, $limit);
	}

	public function listRejectedSigners(): SignersListUserCollection
	{
		$listId = $this->config->getSignersListRejectedId();

		if (!$listId)
		{
			return new SignersListUserCollection();
		}

		return $this->listSigners($listId);
	}

	/**
	 * Identifiers of the employees who refused the electronic signing, without an item built per
	 * employee: a caller that only filters user ids by the group pays for the whole composition
	 * materialized otherwise.
	 *
	 * @see self::listRejectedSigners() the same group as items
	 *
	 * @return list<int>
	 */
	public function listRejectedSignerIds(): array
	{
		$listId = $this->config->getSignersListRejectedId();

		if (!$listId)
		{
			return [];
		}

		return $this->signersListUserRepository->listUserIds($listId);
	}

	/**
	 * @param list<int> $candidateUserIds
	 *
	 * @return list<int>
	 */
	public function listRejectedSignerIdsByUserIds(array $candidateUserIds): array
	{
		$listId = $this->config->getSignersListRejectedId();
		$candidateUserIds = $this->normalizePositiveIds($candidateUserIds);
		if (!$listId || $candidateUserIds === [])
		{
			return [];
		}

		$filter = (new ConditionTree())
			->where('LIST_ID', $listId)
			->whereIn('USER_ID', $candidateUserIds)
		;

		return $this->signersListUserRepository->listUniqueUserIdsByFilter(
			$filter,
			count($candidateUserIds),
		);
	}

	public function listSignersWithFilter(
		int $listId,
		ConditionTree $filter,
		int $limit = 0,
		int $offset = 0,
	): SignersListUserCollection
	{
		$filter->where('LIST_ID', $listId);
		return $this->signersListUserRepository->list($filter, $limit, $offset);
	}

	public function countListsWithFilter(ConditionTree $filter): int
	{
		$filter = $this->prepareListsFilter($filter);
		return $this->signersListRepository->count($filter);
	}

	public function countSignersWithFilter(int $listId, ConditionTree $filter): int
	{
		$filter->where('LIST_ID', $listId);
		return $this->signersListUserRepository->count($filter);
	}

	/**
	 * @param int[] $listIds
	 *
	 * @return list<int> identifiers of the given lists with at least one signer
	 */
	public function listNonEmptyListIds(array $listIds): array
	{
		return $this->signersListUserRepository->listNonEmptyListIds($listIds);
	}

	public function installRejectedList(?int $createdById = null, ?string $title = null): Result
	{
		if ($this->config->getSignersListRejectedId())
		{
			return new Result();
		}

		if ($createdById === null || $title === null)
		{
			return (new Result())->addError(
				new \Bitrix\Main\Error('CreatedById and title are required'),
			);
		}

		$result = $this->createList($title, $createdById);

		if ($result->isSuccess() && is_int($result->getId()))
		{
			$this->config->setSignersListRejectedId($result->getId());
		}

		return $result;
	}

	public function isRejectedList(int $listId): bool
	{
		return $listId === $this->config->getSignersListRejectedId();
	}

	public function deleteListById(int $listId): Result
	{
		if ($this->isRejectedList($listId))
		{
			return (new Result())->addError(
				new \Bitrix\Main\Error('You cannot delete the rejected list'),
			);
		}

		return $this->signersListRepository->delete($listId);
	}

	/**
	 * @param int[] $ids
	 */
	public function listByIds(array $ids): \Bitrix\Sign\Item\SignersListCollection
	{
		if (empty($ids))
		{
			return new \Bitrix\Sign\Item\SignersListCollection();
		}

		$filter = (new ConditionTree())->whereIn('ID', $ids);

		return $this->signersListRepository->list($filter);
	}

	public function search(string $query): \Bitrix\Sign\Item\SignersListCollection
	{
		if (trim($query) === '')
		{
			return new \Bitrix\Sign\Item\SignersListCollection();
		}

		$filter = (new ConditionTree())->whereLike('TITLE', "%$query%");

		return $this->listWithFilter($filter);
	}

	public function listNotEmptyListIds(array $listIds): array
	{
		$notEmptyListIds = $this->signersListUserRepository->listNotEmptyListIds($listIds);

		if (empty($notEmptyListIds))
		{
			return [];
		}

		return array_map(
			fn(array $raw): int => $raw['LIST_ID'],
			$notEmptyListIds
		);
	}

	public function isListEmpty(int $listId): bool
	{
		$users = $this->listSigners($listId);
		return $users->isEmpty();
	}

	/**
	 * @param array<mixed> $ids
	 *
	 * @return list<int>
	 */
	private function normalizePositiveIds(array $ids): array
	{
		$result = [];
		foreach ($ids as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$result[$id] = true;
			}
		}

		return array_keys($result);
	}

	private function prepareListsFilter(?ConditionTree $filter = null): ConditionTree
	{
		$filter = $filter ?? new ConditionTree();

		if ($rejectedList = $this->config->getSignersListRejectedId())
		{
			// exclude special list
			$filter->where('ID', '!=', $rejectedList);
		}

		return $filter;
	}
}
