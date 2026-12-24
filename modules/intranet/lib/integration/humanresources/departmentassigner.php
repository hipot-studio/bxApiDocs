<?php

namespace Bitrix\Intranet\Integration\HumanResources;

use Bitrix\HumanResources;
use Bitrix\HumanResources\Item\Collection\NodeMemberCollection;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Intranet\Entity\Collection\DepartmentCollection;
use Bitrix\Intranet\Entity\Collection\UserCollection;
use Bitrix\Intranet\Entity\User;
use Bitrix\Main;

final class DepartmentAssigner
{
	private bool $available;

	public function __construct(
		protected DepartmentCollection $departmentCollection,
	)
	{
		$this->available = Main\Loader::includeModule('humanresources');
	}

	public function assignUsers(
		UserCollection $userCollection,
	): void
	{
		if (!$this->available || $this->departmentCollection->empty() || $userCollection->empty())
		{
			return;
		}

		$this->assignUsersWithExistingMemberMap(
			$userCollection,
			$this->getExistingMemberMap($userCollection->getIds()),
		);
	}

	public function assignUser(
		User $user,
	): void
	{
		if (!$this->available || $this->departmentCollection->empty())
		{
			return;
		}

		$this->assignUserAndGetNewMembers($user);
	}

	public function assignUserAndGetNewMembers(User $user): NodeMemberCollection
	{
		[$newMembers, $usersWithExistingMember] = $this->assignUserAndCollectMemberships($user);
		$this->activateMembersOfActiveUsers($usersWithExistingMember);

		return $newMembers;
	}

	/** @return array{NodeMemberCollection, array<int, User>} */
	private function assignUserAndCollectMemberships(User $user): array
	{
		if (!$this->available)
		{
			throw new Main\LoaderException('Module "humanresources" is not installed.');
		}
		if ($this->departmentCollection->empty())
		{
			return [new NodeMemberCollection(), []];
		}

		return $this->assignUserWithExistingMemberMap(
			$user,
			$this->getExistingMemberMap([$user->getId()]),
		);
	}

	public function assignUserToTeamsAndDepartments(User $user, array $departmentIds): Main\Result
	{
		$result = new Main\Result();
		[$newTeamMembers, $usersWithExistingMember] = $this->assignUserAndCollectMemberships($user);

		if ($departmentIds !== [])
		{
			try
			{
				HumanResources\Public\Service\Container::getUserDepartmentService()->assignToDepartments(
					$user->getId(),
					$departmentIds,
				);
			}
			catch (\Throwable $exception)
			{
				if (!$newTeamMembers->empty() && !Container::getNodeMemberRepository()->removeByCollection($newTeamMembers))
				{
					return $result->addError(new Main\Error(
						'The invitation failed and team memberships could not be reverted.',
						'team_membership_rollback_failed',
					));
				}

				throw $exception;
			}
		}

		$this->activateMembersOfActiveUsers($usersWithExistingMember);

		return $result;
	}

	public function reassignUser(
		User $user,
	): void
	{
		$currentNodeMemberCollection = Container::getNodeMemberRepository()->findAllByEntityIdAndEntityTypeAndNodeType(
			entityId: $user->getId(),
			entityType: MemberEntityType::USER,
			nodeType: NodeEntityType::DEPARTMENT,
		);
		$existingMemberMap = array_replace_recursive(
			$this->getExistingMemberMap([$user->getId()]),
			$this->buildExistingMemberMap($currentNodeMemberCollection),
		);
		$newDepartmentsIds = $this->getDepartmentIdsForReassignment();
		$replaceDepartments = $newDepartmentsIds !== [] || $this->departmentCollection->empty();
		$nodeMemberCollectionToRemove = $currentNodeMemberCollection->filter(
			fn(NodeMember $nodeMember): bool => $replaceDepartments && !in_array($nodeMember->nodeId, $newDepartmentsIds, true),
		);

		if (!$nodeMemberCollectionToRemove->empty())
		{
			HumanResources\Service\Container::getNodeMemberRepository()->removeByCollection($nodeMemberCollectionToRemove);
		}

		if (!$this->available || $this->departmentCollection->empty())
		{
			return;
		}

		[, $usersWithExistingMember] = $this->assignUserWithExistingMemberMap($user, $existingMemberMap);
		$this->activateMembersOfActiveUsers($usersWithExistingMember);
	}

	public function reassignUsers(
		UserCollection $userCollection,
	): void
	{
		$currentNodeMemberCollection = Container::getNodeMemberRepository()->findAllByEntityIdsAndEntityTypeAndNodeType(
			entityIds: $userCollection->getIds(),
			entityType: MemberEntityType::USER,
			nodeType: NodeEntityType::DEPARTMENT,
		);
		$existingMemberMap = array_replace_recursive(
			$this->getExistingMemberMap($userCollection->getIds()),
			$this->buildExistingMemberMap($currentNodeMemberCollection),
		);
		$newDepartmentsIds = $this->getDepartmentIdsForReassignment();
		$replaceDepartments = $newDepartmentsIds !== [] || $this->departmentCollection->empty();
		$nodeMemberCollectionToRemove = $currentNodeMemberCollection->filter(
			fn(NodeMember $nodeMember): bool => $replaceDepartments && !in_array($nodeMember->nodeId, $newDepartmentsIds, true),
		);

		if (!$nodeMemberCollectionToRemove->empty())
		{
			HumanResources\Service\Container::getNodeMemberRepository()->removeByCollection($nodeMemberCollectionToRemove);
		}

		if (!$this->available || $this->departmentCollection->empty() || $userCollection->empty())
		{
			return;
		}

		$this->assignUsersWithExistingMemberMap($userCollection, $existingMemberMap);
	}

	private function assignUsersWithExistingMemberMap(
		UserCollection $userCollection,
		array $existingMemberMap,
	): void
	{
		$roleIds = $this->getEmployeeRoleIdsByNodeId();
		$memberCollection = new HumanResources\Item\Collection\NodeMemberCollection();
		$usersWithExistingMember = [];

		foreach ($this->departmentCollection as $department)
		{
			foreach ($userCollection as $user)
			{
				if (isset($existingMemberMap[$user->getId()][$department->getId()]))
				{
					$usersWithExistingMember[$user->getId()] = $user;

					continue;
				}

				$memberCollection->add(
					new HumanResources\Item\NodeMember(
						entityType: HumanResources\Type\MemberEntityType::USER,
						entityId: $user->getId(),
						nodeId: $department->getId(),
						active: true,
						role: $roleIds[$department->getId()],
					),
				);
			}
		}

		if (!$memberCollection->empty())
		{
			HumanResources\Service\Container::getNodeMemberRepository()->createByCollection($memberCollection);
		}

		$this->activateMembersOfActiveUsers($usersWithExistingMember);
	}

	/** @return array{NodeMemberCollection, array<int, User>} */
	private function assignUserWithExistingMemberMap(
		User $user,
		array $existingMemberMap,
	): array
	{
		$roleIds = $this->getEmployeeRoleIdsByNodeId();
		$memberCollection = new HumanResources\Item\Collection\NodeMemberCollection();
		$usersWithExistingMember = [];

		foreach ($this->departmentCollection as $department)
		{
			if (isset($existingMemberMap[$user->getId()][$department->getId()]))
			{
				$usersWithExistingMember[$user->getId()] = $user;

				continue;
			}

			$memberCollection->add(
				new HumanResources\Item\NodeMember(
					entityType: HumanResources\Type\MemberEntityType::USER,
					entityId: $user->getId(),
					nodeId: $department->getId(),
					active: true,
					role: $roleIds[$department->getId()],
				),
			);
		}

		if (!$memberCollection->empty())
		{
			$memberCollection = HumanResources\Service\Container::getNodeMemberRepository()->createByCollection($memberCollection);
		}

		return [$memberCollection, $usersWithExistingMember];
	}

	private function getDepartmentIdsForReassignment(): array
	{
		$selectedIds = $this->departmentCollection->map(
			fn(\Bitrix\Intranet\Entity\Department $department): ?int => $department->getId(),
		);
		$teams = HumanResources\Public\Service\Container::getNodeService()->findAllByIds(
			nodeIds: $selectedIds,
			nodeTypes: [NodeEntityType::TEAM],
		);

		return array_values(array_diff($selectedIds, $teams->getIds()));
	}

	private function getEmployeeRoleIdsByNodeId(): array
	{
		$roleHelper = Container::getRoleHelperService();
		$nodeIds = $this->departmentCollection->map(
			fn(\Bitrix\Intranet\Entity\Department $department): ?int => $department->getId(),
		);
		$roleIds = array_fill_keys($nodeIds, $roleHelper->getEmployeeRoleId());
		$teamRoleId = null;

		$nodes = HumanResources\Public\Service\Container::getNodeService()->findAllByIds(
			nodeIds: $nodeIds,
			nodeTypes: [NodeEntityType::DEPARTMENT, NodeEntityType::TEAM],
		);
		foreach ($nodes as $node)
		{
			if ($node->type === NodeEntityType::TEAM)
			{
				$teamRoleId ??= $roleHelper->getTeamEmployeeRoleId();
				$roleIds[$node->id] = $teamRoleId;
			}
		}

		return $roleIds;
	}

	/**
	 * Membership activity follows the user activity, but a membership kept since the dismissal stays
	 * inactive when the restored user is assigned back to the same department.
	 *
	 * The activity of the loaded members is not checked here: the members read as arrays report
	 * an inactive membership as active. The repository compares the stored activity itself and writes
	 * only the memberships that change, so a user already active everywhere costs one shared read.
	 *
	 * @param array<int, User> $users
	 */
	private function activateMembersOfActiveUsers(array $users): void
	{
		if (empty($users))
		{
			return;
		}

		$nodeMemberRepository = HumanResources\Service\Container::getNodeMemberRepository();

		// Can be removed later: an older humanresources has no batch method
		if (!method_exists($nodeMemberRepository, 'setActiveByEntityTypeAndEntityIdsWithJournal'))
		{
			return;
		}

		$activeUserIds = $this->filterActiveUserIds($users);
		if (empty($activeUserIds))
		{
			return;
		}

		$nodeMemberRepository->setActiveByEntityTypeAndEntityIdsWithJournal(
			MemberEntityType::USER,
			$activeUserIds,
			true,
		);
	}

	/**
	 * @param array<int, User> $users
	 * @return list<int>
	 */
	private function filterActiveUserIds(array $users): array
	{
		$activeUserIds = [];
		$unknownUserIds = [];

		foreach ($users as $userId => $user)
		{
			$isActive = $user->getActive();
			if ($isActive === null)
			{
				$unknownUserIds[] = $userId;
			}
			elseif ($isActive)
			{
				$activeUserIds[] = $userId;
			}
		}

		if (!empty($unknownUserIds))
		{
			$rows = Main\UserTable::query()
				->setSelect(['ID'])
				->whereIn('ID', $unknownUserIds)
				->where('ACTIVE', true)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$activeUserIds[] = (int)$row['ID'];
			}
		}

		return $activeUserIds;
	}

	private function getExistingMemberMap(array $userIds): array
	{
		if (empty($userIds))
		{
			return [];
		}

		$currentNodeMemberCollection = HumanResources\Public\Service\Container::getNodeMemberService()->findAllByEntityIds(
			entityIds: $userIds,
			memberEntityType: MemberEntityType::USER,
			nodeTypes: [NodeEntityType::DEPARTMENT, NodeEntityType::TEAM],
			memberActive: null,
		);

		return $this->buildExistingMemberMap($currentNodeMemberCollection);
	}

	private function buildExistingMemberMap(NodeMemberCollection $nodeMemberCollection): array
	{
		$result = [];

		foreach ($nodeMemberCollection as $nodeMember)
		{
			$result[$nodeMember->entityId][$nodeMember->nodeId] = true;
		}

		return $result;
	}
}
