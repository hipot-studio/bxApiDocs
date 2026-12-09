<?php

namespace Bitrix\StaffTrack\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Public\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Main\Loader;

class OfficeDepartmentReader
{
	private ?Node $rootDepartment = null;
	private bool $isRootDepartmentRead = false;

	/** @var int[]|null */
	private ?array $departmentScope = null;

	/**
	 * @param int[] $departmentIds
	 */
	public function withinDepartments(array $departmentIds): static
	{
		$reader = clone $this;
		$reader->departmentScope = IdNormalizer::normalize($departmentIds);

		return $reader;
	}

	public function getRootDepartmentId(): ?int
	{
		$rootId = (int)$this->getRootDepartment()?->id;

		return $rootId > 0 ? $rootId : null;
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, int[]>
	 */
	public function getDepartmentIdsByUserIds(array $userIds): array
	{
		$userIds = IdNormalizer::normalize($userIds);
		if ($userIds === [])
		{
			return [];
		}

		$structureId = (int)$this->getRootDepartment()?->structureId;
		if ($structureId <= 0)
		{
			return [];
		}

		if ($this->departmentScope === [])
		{
			return [];
		}

		$members = Container::getNodeMemberService()->findAllByEntityIds(
			$userIds,
			MemberEntityType::USER,
			$this->departmentScope,
			[NodeEntityType::DEPARTMENT],
			$structureId,
		);

		$departmentIdsByUserId = [];
		foreach ($members as $member)
		{
			$departmentIdsByUserId[$member->entityId][$member->nodeId] = $member->nodeId;
		}

		return array_map('array_values', $departmentIdsByUserId);
	}

	/**
	 * @param int[] $departmentIds
	 * @return array<int, string>
	 */
	public function getDepartmentTitles(array $departmentIds): array
	{
		$departmentIds = IdNormalizer::normalize($departmentIds);
		if ($departmentIds === [] || !Loader::includeModule('humanresources'))
		{
			return [];
		}

		$titles = [];
		foreach (Container::getNodeService()->findAllByIds($departmentIds) as $department)
		{
			$titles[(int)$department->id] = (string)$department->name;
		}

		return $titles;
	}

	private function getRootDepartment(): ?Node
	{
		if (!$this->isRootDepartmentRead)
		{
			$this->rootDepartment = Loader::includeModule('humanresources')
				? Container::getNodeService()->getRootNode()
				: null
			;
			$this->isRootDepartmentRead = true;
		}

		return $this->rootDepartment;
	}
}
