<?php

namespace Bitrix\HumanResources\Repository;

use Bitrix\HumanResources\Access\AuthProvider\StructureAuthProvider;
use Bitrix\HumanResources\Compatibility\Event\NewToOldEventHandler;
use Bitrix\HumanResources\Internals\Repository\Query\RealUserFilter;
use Bitrix\HumanResources\Contract\Service\SemaphoreService;
use Bitrix\HumanResources\Service\EventSenderService;
use Bitrix\HumanResources\Contract\Repository\RoleRepository;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Exception\CreationFailedException;
use Bitrix\HumanResources\Exception\UpdateFailedException;
use Bitrix\HumanResources\Internals\Trait\Repository\TransactionHelperTrait;
use Bitrix\HumanResources\Item;
use Bitrix\HumanResources\Item\Collection\NodeMemberCollection;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\HumanResources\Item\Structure;
use Bitrix\HumanResources\Model;
use Bitrix\HumanResources\Model\NodeMemberTable;
use Bitrix\HumanResources\Result\PropertyResult;
use Bitrix\HumanResources\Result\Repository\UpdateNodeMemberResult;
use Bitrix\HumanResources\Public\Service\Container as PublicContainer;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Service\PositionJournal;
use Bitrix\HumanResources\Enum\EventName;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Type\NodeEntityTypeCollection;
use Bitrix\HumanResources\Type\RelationEntityType;
use Bitrix\HumanResources\Util\CacheManager;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\HumanResources\Contract;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main;
use Bitrix\Main\SystemException;

class NodeMemberRepository implements Contract\Repository\NodeMemberRepository
{
	use TransactionHelperTrait;

	private const CACHE_TTL = 86400;
	private const REMOVAL_PORTION_SIZE = 1000;
	public const NODE_MEMBER_CACHE_DIR = '/node/member/';

	private static array $queryTotalCount = [];

	private readonly EventSenderService $eventSenderService;
	private readonly RoleRepository $roleRepository;
	private readonly CacheManager $cacheManager;

	private readonly StructureAuthProvider $structureAuthProvider;
	private SemaphoreService $locker;

	public function __construct(
		?RoleRepository $roleRepository = null,
		?StructureAuthProvider $structureAuthProvider = null,
	)
	{
		$this->eventSenderService = Container::getEventSenderService();
		$this->roleRepository = $roleRepository ?? Container::getRoleRepository();
		$this->cacheManager = Container::getCacheManager();
		$this->structureAuthProvider = $structureAuthProvider ?? Container::getStructureAuthProvider();
		$this->locker = Container::getSemaphoreService();
	}

	private function convertModelToItem(Model\NodeMember $nodeMember): Item\NodeMember
	{
		return new Item\NodeMember(
			entityType: MemberEntityType::tryFrom($nodeMember->getEntityType()),
			entityId: $nodeMember->getEntityId(),
			nodeId: $nodeMember->getNodeId(),
			active: $nodeMember->getActive(),
			roles: $nodeMember->getRole()?->getIdList(),
			id: $nodeMember->getId(),
			addedBy: $nodeMember->getAddedBy(),
			createdAt: $nodeMember->getCreatedAt(),
			updatedAt: $nodeMember->getUpdatedAt(),
		);
	}

	private function convertModelArrayToItem(array $nodeMember): Item\NodeMember
	{
		return new Item\NodeMember(
			entityType: MemberEntityType::tryFrom($nodeMember['ENTITY_TYPE']),
			entityId: $nodeMember['ENTITY_ID'] ?? null,
			nodeId: $nodeMember['NODE_ID'] ?? null,
			active: $nodeMember['ACTIVE'] ?? null,
			roles: [$nodeMember['HUMANRESOURCES_MODEL_NODE_MEMBER_ROLE_ID'] ?? null],
			id: $nodeMember['ID'] ?? null,
			addedBy: $nodeMember['ADDED_BY'] ?? null,
			createdAt: $nodeMember['CREATED_AT'] ?? null,
			updatedAt: $nodeMember['UPDATED_AT'] ?? null,
		);
	}

	/**
	 * @param \Bitrix\HumanResources\Item\NodeMember $nodeMember
	 *
	 * @return \Bitrix\HumanResources\Item\NodeMember
	 * @throws \Bitrix\HumanResources\Exception\CreationFailedException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 * @throws \Bitrix\Main\DB\DuplicateEntryException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function create(Item\NodeMember $nodeMember): Item\NodeMember
	{
		if (!$this->validate($nodeMember))
		{
			throw (new CreationFailedException())->addError(
				new Main\Error('nodeMember is invalid'),
			);
		}

		$nodeMemberEntity = Model\NodeMemberTable::getEntity()
			->createObject()
		;
		$currentUserId = CurrentUser::get()
			->getId()
		;

		$existedMember = $this->findByEntityTypeAndEntityIdAndNodeId(
			$nodeMember->entityType,
			$nodeMember->entityId,
			$nodeMember->nodeId,
		);

		if ($existedMember)
		{
			if (!isset($nodeMember->role))
			{
				return $nodeMember;
			}

			$previousMember = clone $existedMember;
			Model\NodeMemberRoleTable::deleteList(['=MEMBER_ID' => $existedMember->id]);
			$existedMember->role = $nodeMember->role;
			$this->insertNodeMemberRole($existedMember, $currentUserId);
			if ($previousMember->nodeId !== $nodeMember->nodeId)
			{
				$this->structureAuthProvider->recalculateCodesForNodeMember($nodeMember);
			}

			$this->eventSenderService->send(
				EventName::OnMemberUpdated,
				[
					'member' => $nodeMember,
					'fields' => ['role'],
					'previousMember' => $previousMember,
				],
			);
			$nodeMemberEntity->entity->cleanCache();

			return $existedMember;
		}

		$nodeMemberEntity->setActive($nodeMember->active === true);

		if (!isset($nodeMember->role))
		{
			$employeeRoleId = Container::getRoleHelperService()->getEmployeeRoleId();

			$nodeMember->role = $employeeRoleId;
		}

		$nodeMemberCreateResult =
			$nodeMemberEntity
				->setNodeId($nodeMember->nodeId)
				->setAddedBy($currentUserId)
				->setEntityId($nodeMember->entityId)
				->setEntityType($nodeMember->entityType->name)
				->save()
		;

		if (!$nodeMemberCreateResult->isSuccess())
		{
			throw (new CreationFailedException())
				->setErrors($nodeMemberCreateResult->getErrorCollection())
			;
		}

		$nodeMember->id = $nodeMemberCreateResult->getId();

		$this->insertNodeMemberRole($nodeMember, $currentUserId);
		$this->structureAuthProvider->recalculateCodesForNodeMember($nodeMember);
		$nodeMemberEntity->entity->cleanCache();

		$this->eventSenderService->send(
			EventName::OnMemberAdded, [
				'member' => $nodeMember,
			],
		);

		return $nodeMember;
	}

	/**
	 * @param \Bitrix\HumanResources\Item\Collection\NodeMemberCollection $nodeMemberCollection
	 *
	 * @return \Bitrix\HumanResources\Item\Collection\NodeMemberCollection
	 * @throws CreationFailedException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function createByCollection(
		Item\Collection\NodeMemberCollection $nodeMemberCollection,
	): Item\Collection\NodeMemberCollection
	{
		$connection = Application::getConnection();
		$this->locker->lock(NewToOldEventHandler::CACHE_CLEARING_LOCK_ID);
		try
		{
			$connection->startTransaction();
			foreach ($nodeMemberCollection as $nodeMember)
			{
				$this->create($nodeMember);
			}
			$connection->commitTransaction();
		}
		catch (\Exception $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
		finally
		{
			$this->locker->unlock(NewToOldEventHandler::CACHE_CLEARING_LOCK_ID);
			NewToOldEventHandler::clearHRNodeMemberCache();
		}

		return $nodeMemberCollection;
	}

	/**
	 * @param \Bitrix\HumanResources\Item\NodeMember $nodeMember
	 *
	 * @return bool
	 */
	public function remove(Item\NodeMember $nodeMember): bool
	{
		try
		{
			$this->structureAuthProvider->recalculateCodesForNodeMember($nodeMember);
			Model\NodeMemberTable::delete($nodeMember->id);
			Model\NodeMemberRoleTable::deleteList(['=MEMBER_ID' => $nodeMember->id]);

			$this->eventSenderService->send(
				EventName::OnMemberDeleted, [
					'member' => $nodeMember,
				],
			);

			return true;
		}
		catch (\Exception)
		{
		}

		return false;
	}

	/**
	 * @param Item\Collection\NodeMemberCollection $nodeMemberCollection
	 *
	 * @return bool
	 * @throws Main\DB\SqlQueryException
	 */
	public function removeByCollection(
		Item\Collection\NodeMemberCollection $nodeMemberCollection,
	): bool
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		$this->locker->lock(NewToOldEventHandler::CACHE_CLEARING_LOCK_ID);

		try
		{
			foreach ($nodeMemberCollection as $nodeMember)
			{
				if (!$this->remove($nodeMember))
				{
					$connection->rollbackTransaction();

					return false;
				}
			}
			$connection->commitTransaction();
		}
		finally
		{
			$this->locker->unlock(NewToOldEventHandler::CACHE_CLEARING_LOCK_ID);
			NewToOldEventHandler::clearHRNodeMemberCache();
		}

		return true;
	}

	/**
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\HumanResources\Exception\WrongStructureItemException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function findAllByNodeId(
		int $nodeId,
		bool $withAllChildNodes = false,
		int $limit = 100,
		int $offset = 0,
		bool $onlyActive = true,
	): Item\Collection\NodeMemberCollection
	{
		$nodeMemberQuery = $this->getBaseQuery(
			$nodeId,
			$withAllChildNodes,
			$limit,
			$offset,
			$onlyActive,
		)
		->where('ENTITY_TYPE', MemberEntityType::USER->value)
		->setCacheTtl(self::CACHE_TTL)
		->cacheJoins(true)
		;
		RealUserFilter::applyToMemberQuery($nodeMemberQuery);

		return $this->hydrateNodeMemberCollection($nodeMemberQuery);
	}

	private function hydrateNodeMemberCollection(Query $query): Item\Collection\NodeMemberCollection
	{
		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();
		foreach ($query->fetchAll() as $nodeMember)
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($nodeMember));
		}

		return $nodeMemberCollection;
	}

	private function getBaseQuery(
		int $nodeId,
		bool $withAllChildNodes = false,
		int $limit = 100,
		int $offset = 0,
		bool $onlyActive = true,
	): Query
	{
		$baseFieldList = array_merge($this->getBaseFieldList(), ['ROLE']);

		$nodeMemberQuery =
			Model\NodeMemberTable::query()
				->setSelect($baseFieldList)
				->setOffset($offset)
				->setLimit($limit)
				->setCacheTtl(self::CACHE_TTL)
				->cacheJoins(true)
		;

		if ($onlyActive)
		{
			$nodeMemberQuery->where('ACTIVE', 'Y');
		}

		if ($withAllChildNodes)
		{
			$nodeMemberQuery->registerRuntimeField(
					'ncn',
					new Reference(
						'ncn',
						Model\NodePathTable::class,
						Join::on('this.NODE_ID', 'ref.CHILD_ID'),
					),
				)
				->where('ncn.PARENT_ID', $nodeId)
				->addOrder('ncn.DEPTH')
			;
		}
		else
		{
			$nodeMemberQuery->where('NODE_ID', $nodeId);
		}

		$nodeMemberQuery->addOrder('ID');

		return $nodeMemberQuery;
	}

	/**
	 * Finds a node member by their ID.
	 *
	 * @param int $memberId The ID of the node member to find.
	 *
	 * @return Item\NodeMember|null The found node member, or null if not found.
	 */
	public function findById(int $memberId): ?Item\NodeMember
	{
		try
		{
			$baseFieldList = array_merge($this->getBaseFieldList(), ['ROLE']);

			$nodeMember = Model\NodeMemberTable::query()
				->setSelect($baseFieldList)
				->setLimit(1)
				->where('ID', $memberId)
				->fetchObject()
			;
			if ($nodeMember === null)
			{
				return null;
			}

			return $this->convertModelToItem($nodeMember);
		}
		catch (\Exception)
		{
			return null;
		}
	}

	/**
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function findByEntityTypeAndEntityIdAndNodeId(
		MemberEntityType $entityType,
		int $entityId,
		int $nodeId,
	): ?Item\NodeMember
	{
		$baseFieldList = array_merge($this->getBaseFieldList(), ['ROLE']);

		$nodeMember = NodeMemberTable::query()
			->setSelect($baseFieldList)
			->where('ENTITY_TYPE', $entityType->name)
			->where('NODE_ID', $nodeId)
			->where('ENTITY_ID', $entityId)
			->cacheJoins(true)
			->setCacheTtl(self::CACHE_TTL)
			->fetchObject()
		;

		return $nodeMember !== null ? $this->convertModelToItem($nodeMember) : null;
	}

	/**
	 * @param int $nodeId
	 *
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function removeAllMembersByNodeId(int $nodeId): void
	{
		while ($memberIds = $this->findMemberIdsPortion($nodeId))
		{
			if (!$this->removeByCollection($this->findAllWithRolesByIds($memberIds)))
			{
				return;
			}
		}
	}

	/**
	 * A portion is deleted as a whole, so the next call sees the members left after it.
	 *
	 * @return list<int>
	 */
	private function findMemberIdsPortion(int $nodeId): array
	{
		$rows = Model\NodeMemberTable::query()
			->setSelect(['ID'])
			->where('NODE_ID', $nodeId)
			->setLimit(self::REMOVAL_PORTION_SIZE)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * @param list<int> $memberIds
	 */
	private function findAllWithRolesByIds(array $memberIds): NodeMemberCollection
	{
		$rows = Model\NodeMemberTable::query()
			->setSelect(array_merge($this->getBaseFieldList(), ['ROLE']))
			->whereIn('ID', $memberIds)
			->addOrder('ID')
			->fetchAll()
		;

		$membersById = [];
		foreach ($rows as $row)
		{
			$member = $membersById[$row['ID']] ??= $this->convertModelArrayToItem($row);
			$member->roles = array_values(array_unique(array_filter([
				...$member->roles,
				$row['HUMANRESOURCES_MODEL_NODE_MEMBER_ROLE_ID'] ?? null,
			])));
		}

		return new NodeMemberCollection(...array_values($membersById));
	}

	/**
	 * @param \Bitrix\HumanResources\Item\NodeMember $nodeMember
	 * @param int|null $currentUserId
	 *
	 * @return void
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function insertNodeMemberRole(Item\NodeMember $nodeMember, ?int $currentUserId): void
	{
		if ($nodeMember->role === null)
		{
			$employeeRole = $this->roleRepository->findByXmlId(Item\NodeMember::DEFAULT_ROLE_XML_ID['EMPLOYEE']);
			$nodeMember->role = $employeeRole->id;
		}

		NodeMemberTable::cleanCache();

		Model\NodeMemberRoleTable::getEntity()
			->createObject()
			->setRoleId($nodeMember->role)
			->setMemberId($nodeMember->id)
			->setCreatedBy($currentUserId)
			->save()
		;
	}

	/**
	 * @deprecated use {@link \Bitrix\HumanResources\Public\Service\NodeMemberService::findAllByRoleIdAndNodeId} instead
	 * @see \Bitrix\HumanResources\Public\Service\NodeMemberService::findAllByRoleIdAndNodeId
	 */
	public function findAllByRoleIdAndNodeId(
		?int $roleId,
		?int $nodeId,
		?int $limit = null,
		?int $offset = null,
		bool $ascendingSort = true,
	): Item\Collection\NodeMemberCollection
	{
		if ($roleId === null || $nodeId === null)
		{
			return new Item\Collection\NodeMemberCollection();
		}

		return PublicContainer::getNodeMemberService()->findAllByRoleIdAndNodeId(
			$roleId,
			$nodeId,
			MemberEntityType::USER,
			$limit,
			$offset,
			$ascendingSort,
			withVirtualUsers: false,
		);
	}

	/**
	 * @param int[] $roleIdList
	 *
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\HumanResources\Exception\WrongStructureItemException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function findAllByNodeIdAndRoleIdList(
		int $nodeId,
		array $roleIdList,
		int $limit = 100,
		int $offset = 0,
		bool $ascendingSort = true
	): Item\Collection\NodeMemberCollection
	{
		$nodeMemberCollection = Item\Collection\NodeMemberCollection::emptyList();
		$roleIds = array_map(static fn(mixed $roleId): int => (int)$roleId, $roleIdList);

		if (empty($roleIds))
		{
			return $nodeMemberCollection;
		}

		$nodeMemberQuery = NodeMemberTable::query()
			->setSelect(['*'])
			->whereIn('ROLE.ID', $roleIds)
			->where('NODE_ID', $nodeId)
			->where('ACTIVE', 'Y')
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
			->setCacheTtl(self::CACHE_TTL)
			->cacheJoins(true)
		;
		RealUserFilter::applyToMemberQuery($nodeMemberQuery);

		if ($limit > 0)
		{
			$nodeMemberQuery->setLimit($limit);
		}

		if ($offset > 0)
		{
			$nodeMemberQuery->setOffset($offset);
		}

		$sort = $ascendingSort ? 'ASC' : 'DESC';
		$nodeMemberQuery->addOrder('ID', $sort);

		foreach ($nodeMemberQuery->fetchAll() as $nodeMemberEntity)
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($nodeMemberEntity));
		}

		return $nodeMemberCollection;
	}

	/**
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\HumanResources\Exception\WrongStructureItemException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function findAllByRoleIdAndNodeCollection(
		?int $roleId,
		Item\Collection\NodeCollection $nodeCollection,
		int $limit = 0,
		int $offset = 0,
		bool $ascendingSort = true,
	): Item\Collection\NodeMemberCollection
	{
		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();

		if ($nodeCollection->empty())
		{
			return $nodeMemberCollection;
		}

		$nodeIds = [];
		foreach ($nodeCollection as $node)
		{
			$nodeIds[] = $node->id;
		}

		$nodeMemberQuery = NodeMemberTable::query()
			->setSelect($this->getBaseFieldList())
			->where('ROLE.ID', $roleId)
			->whereIn('NODE_ID', $nodeIds)
			->where('ACTIVE', 'Y')
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
		;
		RealUserFilter::applyToMemberQuery($nodeMemberQuery);

		if ($limit > 0)
		{
			$nodeMemberQuery->setLimit($limit);
		}

		if ($offset > 0)
		{
			$nodeMemberQuery->setOffset($offset);
		}

		$nodeMemberQuery->addOrder('ID', $ascendingSort ? 'ASC' : 'DESC');

		$result = $nodeMemberQuery->exec();
		while ($row = $result->fetch())
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($row));
		}

		return $nodeMemberCollection;
	}

	/**
	 * Update a member and send an event
	 *
	 * @param Item\NodeMember $member The member data to update.
	 *
	 * @return Item\NodeMember
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 * @throws UpdateFailedException
	 */
	public function update(Item\NodeMember $member): Item\NodeMember
	{
		$this->updateWithEventQueue($member);
		$this->sendEventQueue();

		return $member;
	}

	/**
	 * @inheritdoc
	 */
	public function updateWithEventQueue(Contract\Item $item): PropertyResult
	{
		if (!($item instanceof Item\NodeMember))
		{
			throw (new UpdateFailedException())->addError(
				new Main\Error('item must be instance of Item\NodeMember'),
			);
		}

		if (!$this->validate($item))
		{
			throw (new UpdateFailedException())->addError(
				new Main\Error('nodeMember is invalid'),
			);
		}

		$nodeMemberEntity = NodeMemberTable::query()
			->setSelect($this->getBaseFieldList())
			->where('ID', $item->id)
			->fetchObject()
		;

		$result = new UpdateNodeMemberResult();

		if (!$nodeMemberEntity)
		{
			return $result;
		}

		$previousMember = $this->convertModelToItem($nodeMemberEntity);
		$updatedFields = [];

		if (isset($item->role))
		{
			$updatedFields[] = 'role';

			Model\NodeMemberRoleTable::deleteList(['=MEMBER_ID' => $item->id]);
			$this->insertNodeMemberRole($item, CurrentUser::get()->getId());
		}

		if (
			$nodeMemberEntity->getNodeId() !== $item->nodeId
		)
		{
			if (
				$this->findByEntityTypeAndEntityIdAndNodeId(
					entityType: $item->entityType,
					entityId: $item->entityId,
					nodeId: $item->nodeId,
				)
			)
			{
				throw (new UpdateFailedException())
					->addError(new Main\Error('Member already belongs to this node', 'MEMBER_ALREADY_BELONGS_TO_NODE'))
				;
			}
			$updatedFields[] = 'nodeId';

			$nodeMemberEntity->setNodeId($item->nodeId);
		}

		$saveResult = $nodeMemberEntity->save();

		if (!$saveResult->isSuccess())
		{
			$result->addErrors($saveResult->getErrors());

			return $result;
		}

		$this->eventSenderService->queueEvent(
			EventName::OnMemberUpdated, [
				'member' => $item,
				'fields' => $updatedFields,
				'previousMember' => $previousMember,
			],
		);
		if ($previousMember->nodeId !== $item->nodeId)
		{
			$this->structureAuthProvider->recalculateCodesForNodeMember($item);
		}

		return $result;
	}

	/**
	 * @param Item\Collection\NodeMemberCollection $nodeMemberCollection
	 *
	 * @return Item\Collection\NodeMemberCollection
	 * @throws ArgumentException
	 * @throws Main\DB\SqlQueryException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws UpdateFailedException
	 */
	public function updateByCollection(
		Item\Collection\NodeMemberCollection $nodeMemberCollection,
	): Item\Collection\NodeMemberCollection
	{
		$connection = Application::getConnection();
		$this->locker->lock(NewToOldEventHandler::CACHE_CLEARING_LOCK_ID);

		try
		{
			$connection->startTransaction();
			foreach ($nodeMemberCollection as $nodeMember)
			{
				$this->updateWithEventQueue($nodeMember);
			}
			$connection->commitTransaction();
			$this->sendEventQueue();
		}
		catch (\Exception $exception)
		{
			$connection->rollbackTransaction();
			$this->clearEventQueue();
			throw $exception;
		}
		finally
		{
			$this->locker->unlock(NewToOldEventHandler::CACHE_CLEARING_LOCK_ID);
			NewToOldEventHandler::clearHRNodeMemberCache();
		}

		return $nodeMemberCollection;
	}

	public function setActiveByEntityTypeAndEntityId(
		MemberEntityType $entityType,
		int $entityId,
		bool $active,
	): Main\Result
	{
		$result = new Main\Result();

		$modelCollection = NodeMemberTable::query()
			->setSelect($this->getBaseFieldList())
			->where('ENTITY_TYPE', $entityType->name)
			->where('ENTITY_ID', $entityId)
			->fetchCollection()
		;

		if ($modelCollection->isEmpty())
		{
			return $result;
		}

		$previousMembers = [];
		foreach ($modelCollection as $model)
		{
			$previousMembers[] = $this->convertModelToItem($model);
			$model->setActive($active);
		}

		$result = $modelCollection->save();
		if ($result->isSuccess())
		{
			$this->recordActivityChangesInPositionJournal($previousMembers, $active);
		}

		return $result;
	}

	/**
	 * @param list<NodeMember> $previousMembers
	 */
	private function recordActivityChangesInPositionJournal(array $previousMembers, bool $active): void
	{
		try
		{
			$journal = Container::getStructurePositionJournal();
			foreach ($previousMembers as $previousMember)
			{
				$member = clone $previousMember;
				$member->active = $active;
				$journal->record(
					EventName::OnMemberUpdated->name,
					['member' => $member, 'fields' => ['active'], 'previousMember' => $previousMember],
				);
			}
		}
		catch (\Throwable $t)
		{
			PositionJournal::logFailure('NodeMemberRepository', $t);
		}
	}

	public function setActiveByEntityTypeAndEntityIds(
		MemberEntityType $entityType,
		array $entityIds,
		bool $active,
	): Main\Result
	{
		$result = new Main\Result();
		if (empty($entityIds))
		{
			return $result;
		}

		$modelCollection = NodeMemberTable::query()
			->where('ENTITY_TYPE', $entityType->name)
			->whereIn('ENTITY_ID', $entityIds)
			->fetchCollection()
		;

		if ($modelCollection->isEmpty())
		{
			return $result;
		}

		foreach ($modelCollection as $model)
		{
			$model->setActive($active);
		}

		return $modelCollection->save();
	}

	/**
	 * @inheritDoc
	 */
	public function findAllByEntityIdAndEntityType(
		int $entityId,
		MemberEntityType $entityType,
	): Item\Collection\NodeMemberCollection
	{
		$nodeMemberEntities = NodeMemberTable::query()
			->setSelect($this->getBaseFieldList())
			->where('ENTITY_ID', $entityId)
			->where('ENTITY_TYPE', $entityType->name)
			->where('ACTIVE', 'Y')
			->setCacheTtl(self::CACHE_TTL)
			->fetchAll()
		;

		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();
		foreach ($nodeMemberEntities as $nodeMemberEntity)
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($nodeMemberEntity));
		}

		return $nodeMemberCollection;
	}

	public function findAllByEntityIdsAndEntityType(
		array $entityIds,
		MemberEntityType $entityType,
	): Item\Collection\NodeMemberCollection
	{
		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();

		if (empty($entityIds))
		{
			return $nodeMemberCollection;
		}

		$nodeMemberEntities = NodeMemberTable::query()
			 ->setSelect($this->getBaseFieldList())
			 ->whereIn('ENTITY_ID', $entityIds)
			 ->where('ENTITY_TYPE', $entityType->name)
			 ->where('ACTIVE', 'Y')
			->setCacheTtl(self::CACHE_TTL)
			 ->fetchAll()
		;

		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();
		foreach ($nodeMemberEntities as $nodeMemberEntity)
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($nodeMemberEntity));
		}

		return $nodeMemberCollection;
	}

	public function findAllByNodeIdAndEntityType(
		int $nodeId,
		MemberEntityType $entityType,
		bool $withAllChildNodes = false,
		int $limit = 100,
		int $offset = 0,
		bool $onlyActive = true,
	): Item\Collection\NodeMemberCollection
	{
		$node = Container::getNodeRepository()->getById($nodeId);

		$nodeMemberQuery = $this->getBaseQuery(
			$nodeId,
			$withAllChildNodes,
			$limit,
			$offset,
			$onlyActive,
		);

		$nodeMemberQuery->where('ENTITY_TYPE', $entityType->name)
			->whereIn('NODE.TYPE' , $node->type->value)
		;

		if ($entityType === MemberEntityType::USER)
		{
			RealUserFilter::applyToMemberQuery($nodeMemberQuery);
		}

		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();
		$this->calculateCount(
			$nodeMemberQuery,
			$nodeMemberCollection,
			$this->getUsersCountCacheKey($nodeId, $entityType, $withAllChildNodes, $onlyActive),
		);

		$nodeMemberEntities = $nodeMemberQuery->fetchCollection();
		foreach ($nodeMemberEntities as $nodeMember)
		{
			$nodeMemberCollection->add($this->convertModelToItem($nodeMember));
		}

		return $nodeMemberCollection;
	}

	private function getUsersCountCacheKey(
		int $nodeId,
		MemberEntityType $entityType,
		bool $withAllChildNodes,
		bool $onlyActive,
	): string
	{
		return sprintf(
			'usersCount:%d:%s:%s:%s',
			$nodeId,
			$entityType->name,
			$withAllChildNodes ? 'Y' : 'N',
			$onlyActive ? 'Y' : 'N',
		);
	}

	private function calculateCount(
		Query $nodeMemberQuery,
		Item\Collection\NodeMemberCollection $nodeMemberCollection,
		string $cacheKey,
	): void
	{
		if (isset(self::$queryTotalCount[$cacheKey]))
		{
			$nodeMemberCollection->setTotalCount(self::$queryTotalCount[$cacheKey]);

			return;
		}

		$countQuery = clone $nodeMemberQuery;
		try
		{
			$count = $countQuery->setSelect(['CNT'])
				->registerRuntimeField('', new ExpressionField('CNT', 'COUNT(*)'))
				->setLimit(null)
				->setOffset(null)
				->setOrder(['CNT' => 'DESC'])
				->exec()
				->fetch()['CNT']
			;
			self::$queryTotalCount[$cacheKey] = (int)$count;
		}
		catch (\Exception)
		{
			self::$queryTotalCount[$cacheKey] = 0;
		}

		$nodeMemberCollection->setTotalCount(self::$queryTotalCount[$cacheKey]);
	}

	/**
	 * @param RelationEntityType $entityType
	 * @param int $entityId
	 * @param list<int> $usersToCompare
	 *
	 * @return list<int>
	 */
	public function getCommonUsersFromRelation(
		RelationEntityType $entityType,
		int $entityId,
		array $usersToCompare,
		NodeEntityTypeCollection $nodeEntityTypeCollection = new NodeEntityTypeCollection(
			NodeEntityType::DEPARTMENT,
			NodeEntityType::TEAM,
		),
	): array
	{
		if (empty($usersToCompare))
		{
			return [];
		}

		if (empty($nodeEntityTypeCollection->getItems()))
		{
			$nodeEntityTypeCollection = new NodeEntityTypeCollection(
				NodeEntityType::DEPARTMENT,
				NodeEntityType::TEAM
			);
		}

		$users = array_values(
			array_filter(
				array_map(intval(...), $usersToCompare),
				static fn(int $userId): bool => $userId > 0,
			)
		);

		if (empty($users))
		{
			return [];
		}

		$nodeTypes = array_values(
			array_map(
				static fn(NodeEntityType $type): string => $type->value,
				$nodeEntityTypeCollection->getItems(),
			)
		);

		$userPlaceholders = implode(', ', array_fill(0, count($users), '?i'));
		$typePlaceholders = implode(', ', array_fill(0, count($nodeTypes), '?s'));

		$expression =
			<<<SQL
				SELECT DISTINCT nm.ENTITY_ID as USER
				FROM ?# nm
				INNER JOIN (
					SELECT DISTINCT n.ID
					FROM ?# n
						INNER JOIN ?# np ON np.CHILD_ID = n.ID
						INNER JOIN ?# nr ON (
						nr.WITH_CHILD_NODES = 'Y' AND (np.PARENT_ID = nr.NODE_ID OR nr.NODE_ID = n.ID) AND n.TYPE IN ($typePlaceholders)
						OR
						nr.WITH_CHILD_NODES = 'N' AND nr.NODE_ID = n.ID
						)
						WHERE nr.ENTITY_TYPE = ?s
						AND nr.ENTITY_ID = ?i
				) as relation ON relation.ID = nm.NODE_ID
				WHERE nm.ENTITY_ID IN ($userPlaceholders)
				AND nm.ENTITY_TYPE = ?s
				AND nm.ACTIVE = 'Y'
			SQL;

		$arguments = [
			Model\NodeMemberTable::getTableName(),
			Model\NodeTable::getTableName(),
			Model\NodePathTable::getTableName(),
			Model\NodeRelationTable::getTableName(),
			...$nodeTypes,
			$entityType->name,
			$entityId,
			...$users,
			MemberEntityType::USER->name,
		];

		$query = (new SqlExpression($expression, ...$arguments))->compile();

		$result = Application::getConnection()->query($query);

		return array_map(intval(...), array_column($result->fetchAll(), 'USER'));
	}

	public function findAllByRoleIdAndStructureId(
		?int $roleId,
		int $structureId,
	): Item\Collection\NodeMemberCollection
	{
		$nodeMemberQuery = Model\NodeMemberTable::query()
			->setSelect(['ID', 'ENTITY_ID', 'ENTITY_TYPE', 'NODE_ID'])
			->registerRuntimeField(
				'role',
				new Reference(
					'role',
					Model\NodeMemberRoleTable::class,
					Join::on('this.ID', 'ref.MEMBER_ID'),
				),
			)
			->registerRuntimeField(
				'node',
				new Reference(
					'node',
					Model\NodeTable::class,
					Join::on('this.NODE_ID', 'ref.ID'),
				),
			)
			->where('ACTIVE', 'Y')
			->where('role.ROLE_ID', $roleId)
			->where('node.STRUCTURE_ID', $structureId)
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
		;
		RealUserFilter::applyToMemberQuery($nodeMemberQuery);

		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();
		foreach ($nodeMemberQuery->fetchAll() as $nodeMember)
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($nodeMember));
		}

		return $nodeMemberCollection;
	}

	/**
	 * @param Structure $structure
	 *
	 * @return array<int, int>
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function countAllByStructureAndGroupByNode(Item\Structure $structure): array
	{
		$countQuery =
			Model\NodeMemberTable::query()
				->setSelect(['CNT', 'NODE_ID'])
				->registerRuntimeField(
					'',
					new ExpressionField(
						'CNT',
						'COUNT(*)',
					),
				)
				->where('NODE.STRUCTURE_ID', $structure->id)
				->where('ACTIVE', 'Y')
				->where('ENTITY_TYPE', MemberEntityType::USER->value)
				->setGroup('NODE_ID')
				->setCacheTtl(self::CACHE_TTL)
				->cacheJoins(true)
		;

		RealUserFilter::applyToMemberQuery($countQuery);

		$nodeMemberCount = $countQuery->fetchAll();
		$result = [];

		foreach ($nodeMemberCount as $nodeMember)
		{
			$result[$nodeMember['NODE_ID']] = (int)$nodeMember['CNT'];
		}

		return $result;
	}

	/**
	 * Counts all members by the given node ID.
	 * This method takes a node ID as a parameter and returns the total count of members associated with that node.
	 *
	 * @param int $nodeId
	 *
	 * @return int The total count of members associated with the given node ID.
	 */
	public function countAllByByNodeId(int $nodeId): int
	{
		return Container::getNodeMemberCounterHelper()->countByNodeId($nodeId);
	}

	/**
	 * Validates a node member.
	 *
	 * @param NodeMember $nodeMember The node member to validate.
	 *
	 * @return bool Returns true if the node member is valid, false otherwise.
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private function validate(Item\NodeMember $nodeMember): bool
	{
		if ($nodeMember->nodeId <= 0 || $nodeMember->entityId <= 0)
		{
			return false;
		}

		$node = Container::getNodeRepository()
			->getById($nodeMember->nodeId)
		;

		if (!$node)
		{
			return false;
		}

		return true;
	}

	/**
	 * Finds the first node member by their entity ID and entity type.
	 *
	 * @param int $entityId
	 * @param MemberEntityType $entityType
	 * @param NodeEntityType $nodeType
	 * @param bool|null $active
	 *
	 * @return NodeMember|null
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function findFirstByEntityIdAndEntityTypeAndNodeTypeAndActive(
		int $entityId,
		MemberEntityType $entityType,
		\Bitrix\HumanResources\Type\NodeEntityType $nodeType,
		?bool $active = null,
	): ?Item\NodeMember
	{
		$baseFieldList = array_merge($this->getBaseFieldList(), ['ROLE']);

		$nodeMember = NodeMemberTable::query()
			->setSelect($baseFieldList)
			->where('ENTITY_ID', $entityId)
			->where('ENTITY_TYPE', $entityType->name)
			->where('NODE.TYPE', $nodeType->name)
			->cacheJoins(true)
			->setCacheTtl(self::CACHE_TTL)
			->setLimit(1)
		;

		if ($active !== null)
		{
			$nodeMember->where('ACTIVE', $active ? 'Y' : 'N');
		}

		$nodeMember = $nodeMember->fetchObject();

		return $nodeMember !== null ? $this->convertModelToItem($nodeMember) : null;
	}

	public function findAllByEntityIdAndEntityTypeAndNodeType(
		int $entityId,
		MemberEntityType $entityType,
		NodeEntityType $nodeType,
		int $limit = 0,
		int $offset = 0,
		NodeActiveFilter $activeFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
	): item\Collection\NodeMemberCollection
	{
		$baseFieldList = array_merge($this->getBaseFieldList(), ['ROLE']);

		$query =
			NodeMemberTable::query()
				->setSelect($baseFieldList)
				 ->where('ENTITY_ID', $entityId)
				 ->where('ENTITY_TYPE', $entityType->name)
				 ->where('NODE.TYPE', $nodeType->name)
				 ->cacheJoins(true)
				 ->setCacheTtl(self::CACHE_TTL)
		;

		$query = $this->setNodeActiveFilter($query, $activeFilter);

		if ($limit)
		{
			$query->setLimit($limit);
		}

		if ($offset)
		{
			$query->setOffset($offset);
		}

		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();
		foreach ($query->fetchAll() as $nodeMember)
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($nodeMember));
		}

		return $nodeMemberCollection;
	}

	protected function setNodeActiveFilter(Query $query, NodeActiveFilter $activeFilter): Query
	{
		return match ($activeFilter)
		{
			NodeActiveFilter::ONLY_ACTIVE => $query->where('NODE.ACTIVE', true),
			NodeActiveFilter::ONLY_GLOBAL_ACTIVE => $query->where('NODE.GLOBAL_ACTIVE', true),
			default => $query,
		};
	}

	public function findAllByEntityIdsAndEntityTypeAndNodeType(
		array $entityIds,
		MemberEntityType $entityType,
		NodeEntityType $nodeType,
		NodeActiveFilter $activeFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
	): Item\Collection\NodeMemberCollection
	{
		$nodeMemberCollection = new Item\Collection\NodeMemberCollection();

		if (empty($entityIds))
		{
			return $nodeMemberCollection;
		}
		$baseFieldList = array_merge($this->getBaseFieldList(), ['ROLE']);

		$query =
			NodeMemberTable::query()
				->setSelect($baseFieldList)
				->whereIn('ENTITY_ID', $entityIds)
				->where('ENTITY_TYPE', $entityType->name)
				->where('NODE.TYPE', $nodeType->name)
				->cacheJoins(true)
				->setCacheTtl(self::CACHE_TTL)
		;
		$query = $this->setNodeActiveFilter($query, $activeFilter);

		foreach ($query->fetchAll() as $nodeMember)
		{
			$nodeMemberCollection->add($this->convertModelArrayToItem($nodeMember));
		}

		return $nodeMemberCollection;
	}

	/**
	 * @inheritdoc
	 */
	public function sendEventQueue(): void
	{
		$this->eventSenderService->sendQueued();
	}

	/**
	 * @inheritdoc
	 */
	public function clearEventQueue(): void
	{
		$this->eventSenderService->clearQueue();
	}

	private function getBaseFieldList(): array
	{
		return [
			'ID',
			'ENTITY_TYPE',
			'ENTITY_ID',
			'NODE_ID',
			'ACTIVE',
			'ADDED_BY',
			'CREATED_AT',
			'UPDATED_AT',
			'ROLE',
		];
	}
}
