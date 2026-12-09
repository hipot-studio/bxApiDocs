<?php

namespace Bitrix\StaffTrack\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\EntityIdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\IdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\Node\NodeTypeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeMemberFilter;
use Bitrix\HumanResources\Builder\Structure\NodeDataBuilder;
use Bitrix\HumanResources\Builder\Structure\NodeMemberDataBuilder;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;

/**
 * The first department of each of a set of people: the first of the departments the structure answers for one
 * person ({@see \Bitrix\HumanResources\Public\Service\NodeService::findAllByMemberEntityId()}), read for the whole
 * set by the same two queries it makes for one person - the memberships first, then their departments, in the
 * order the structure gives them.
 */
class UserDepartmentGateway
{
	private const CHUNK_SIZE = 500;

	/**
	 * @param int[] $userIds
	 * @return array<int, string> user id => the name of the first department; a person of no department is left out
	 * @throws LoaderException without the structure module
	 */
	public function getFirstDepartmentNames(array $userIds): array
	{
		$userIds = IdNormalizer::normalize($userIds);
		if ($userIds === [])
		{
			return [];
		}

		Loader::requireModule('humanresources');

		$names = [];
		foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk)
		{
			$names += $this->loadFirstDepartmentNames($chunk);
		}

		return $names;
	}

	/**
	 * @param non-empty-list<int> $userIds
	 * @return array<int, string>
	 */
	private function loadFirstDepartmentNames(array $userIds): array
	{
		$userIdsByDepartment = $this->loadUserIdsByDepartment($userIds);
		if ($userIdsByDepartment === [])
		{
			return [];
		}

		$names = [];
		foreach ($this->loadDepartmentNames(array_keys($userIdsByDepartment)) as $departmentId => $name)
		{
			foreach ($userIdsByDepartment[$departmentId] ?? [] as $userId)
			{
				$names[$userId] ??= $name;
			}
		}

		return $names;
	}

	/**
	 * @param non-empty-list<int> $userIds
	 * @return array<int, int[]> department id => the people of its memberships, active or not
	 */
	private function loadUserIdsByDepartment(array $userIds): array
	{
		$rows = NodeMemberDataBuilder::createWithFilter(
			new NodeMemberFilter(
				entityIdFilter: EntityIdFilter::fromEntityIds($userIds),
				entityType: MemberEntityType::USER,
				nodeFilter: $this->createDepartmentFilter(),
				active: null,
				withVirtualUsers: true,
			),
		)
			->prepareQuery()
			->setSelect(['ENTITY_ID', 'NODE_ID'])
			->fetchAll()
		;

		$userIdsByDepartment = [];
		foreach ($rows as $row)
		{
			$userIdsByDepartment[(int)$row['NODE_ID']][] = (int)$row['ENTITY_ID'];
		}

		return $userIdsByDepartment;
	}

	/**
	 * @param non-empty-list<int> $departmentIds
	 * @return array<int, string> department id => name, in the order the structure answers them in
	 */
	private function loadDepartmentNames(array $departmentIds): array
	{
		$departments = NodeDataBuilder::createWithFilter(
			$this->createDepartmentFilter(IdFilter::fromIds($departmentIds)),
		)
			->getAll()
		;

		$names = [];
		foreach ($departments as $department)
		{
			$names[(int)$department->id] = (string)$department->name;
		}

		return $names;
	}

	private function createDepartmentFilter(?IdFilter $idFilter = null): NodeFilter
	{
		return new NodeFilter(
			idFilter: $idFilter,
			entityTypeFilter: NodeTypeFilter::fromNodeType(NodeEntityType::DEPARTMENT),
			active: NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
		);
	}
}
