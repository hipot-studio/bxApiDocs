<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Integration\Intranet;

use Bitrix\Disk\Internal\Interface\DepartmentDirectoryInterface;
use Bitrix\HumanResources\Enum\DepthLevel;
use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Public\Service\Container as HumanResourcesContainer;
use Bitrix\HumanResources\Public\Service\NodeMemberService;
use Bitrix\HumanResources\Public\Service\NodeService;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Iblock\SectionTable;
use Bitrix\Intranet\Contract\Repository\DepartmentRepository;
use Bitrix\Intranet\Entity\Department;
use Bitrix\Intranet\Service\ServiceContainer;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use Throwable;

/**
 * The only place where the personal quotas touch the company structure of intranet and humanresources.
 *
 * The structure is kept either in the iblock or in humanresources; the department selector gives iblock
 * section ids in both cases, and for humanresources they are mapped to nodes by the access code "D<id>".
 */
class DepartmentDirectory implements DepartmentDirectoryInterface
{
	private const USER_CHUNK_SIZE = 500;
	private const ACCESS_CODE_PREFIX = 'D';

	private bool $rootLoaded = false;
	private ?Department $root = null;
	private ?int $structureId = null;

	public function isAvailable(): bool
	{
		return $this->getRootDepartment() !== null;
	}

	public function buildMemberIdQuery(array $departments): ?Query
	{
		$selection = $this->normalizeSelection($departments);
		$root = $this->getRootDepartment();
		if ($selection === null || $root === null)
		{
			return null;
		}

		$query = UserTable::query()
			->setSelect(['ID'])
			->setDistinct()
			->where('ACTIVE', 'Y')
			->where('REAL_USER', 'expr', true)
		;

		if ($root->isIblockSource())
		{
			$sectionIds = $this->resolveSectionSubtrees($selection);
			if ($sectionIds === null)
			{
				return null;
			}
			$query->whereIn('UF_DEPARTMENT', $sectionIds);

			return $query;
		}

		$nodes = $this->resolveNodeSubtrees($selection);
		if ($nodes === null)
		{
			return null;
		}
		$this->getNodeMemberService()->injectUserNodeSubquery(
			$query,
			NodeEntityType::DEPARTMENT,
			true,
			array_keys($nodes),
		);

		return $query;
	}

	public function findDepartmentsByUserIds(array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		$root = $this->getRootDepartment();
		if ($userIds === [] || $root === null)
		{
			return [];
		}

		$departmentIdsByUserId = $root->isIblockSource()
			? $this->findSectionIdsByUserIds($userIds)
			: $this->findNodeIdsByUserIds($userIds);

		$allIds = [];
		foreach ($departmentIdsByUserId as $departmentIds)
		{
			foreach ($departmentIds as $departmentId)
			{
				$allIds[$departmentId] = $departmentId;
			}
		}

		$departments = $root->isIblockSource()
			? $this->findActiveSections(array_values($allIds))
			: $this->findActiveNodes(array_values($allIds));

		$result = array_fill_keys($userIds, []);
		foreach ($departmentIdsByUserId as $userId => $departmentIds)
		{
			foreach ($departmentIds as $departmentId)
			{
				if (isset($departments[$departmentId]))
				{
					$result[$userId][] = $departments[$departmentId];
				}
			}
		}

		return $result;
	}

	public function findSubtreeIds(int $id): array
	{
		$root = $this->getRootDepartment();
		if ($id <= 0 || $root === null)
		{
			return [];
		}

		if ($root->isIblockSource())
		{
			return $this->resolveSectionSubtrees([$id => true]) ?? [];
		}

		$ids = [];
		foreach ($this->resolveNodeSubtrees([$id => true]) ?? [] as $node)
		{
			$sectionId = $this->readSectionId($node);
			if ($sectionId !== null)
			{
				$ids[$sectionId] = $sectionId;
			}
		}

		return array_values($ids);
	}

	protected function isIntranetInstalled(): bool
	{
		return Loader::includeModule('intranet');
	}

	protected function isHumanResourcesInstalled(): bool
	{
		return Loader::includeModule('humanresources');
	}

	protected function getDepartmentRepository(): DepartmentRepository
	{
		return ServiceContainer::getInstance()->departmentRepository();
	}

	protected function getNodeService(): NodeService
	{
		return HumanResourcesContainer::getNodeService();
	}

	protected function getNodeMemberService(): NodeMemberService
	{
		return HumanResourcesContainer::getNodeMemberService();
	}

	protected function getStructureIblockId(): int
	{
		return (int)Option::get('intranet', 'iblock_structure', 0);
	}

	private function getRootDepartment(): ?Department
	{
		if ($this->rootLoaded)
		{
			return $this->root;
		}
		$this->rootLoaded = true;

		if (!$this->isIntranetInstalled())
		{
			return null;
		}

		try
		{
			$root = $this->getDepartmentRepository()->getRootDepartment();
		}
		catch (Throwable $exception)
		{
			$this->writeToLog($exception);

			return null;
		}

		if ($root === null)
		{
			return null;
		}
		if ($root->isIblockSource())
		{
			if ($this->getStructureIblockId() <= 0 || !Loader::includeModule('iblock'))
			{
				return null;
			}
		}
		elseif (!$this->isHumanResourcesInstalled())
		{
			return null;
		}

		$this->root = $root;

		return $this->root;
	}

	/**
	 * @return array<int, bool>|null Include-nested flag by department id; null for a malformed selection.
	 */
	private function normalizeSelection(array $departments): ?array
	{
		$selection = [];
		foreach ($departments as $department)
		{
			$id = is_array($department) ? (int)($department['id'] ?? 0) : 0;
			if ($id <= 0)
			{
				return null;
			}
			$selection[$id] = ($selection[$id] ?? false) || !empty($department['includeNested']);
		}

		return $selection === [] ? null : $selection;
	}

	/**
	 * @param array<int, bool> $selection
	 * @return int[]|null Ids of the selected sections and of the subsections of nested ones.
	 */
	private function resolveSectionSubtrees(array $selection): ?array
	{
		$iblockId = $this->getStructureIblockId();
		$rows = $this->buildActiveSectionQuery($iblockId)
			->setSelect(['ID', 'LEFT_MARGIN', 'RIGHT_MARGIN'])
			->whereIn('ID', array_keys($selection))
			->fetchAll()
		;
		if (count($rows) !== count($selection))
		{
			return null;
		}

		$ids = [];
		$nestedFilter = Query::filter()->logic('or');
		foreach ($rows as $row)
		{
			$id = (int)$row['ID'];
			$ids[$id] = $id;
			if ($selection[$id] && (int)$row['RIGHT_MARGIN'] - (int)$row['LEFT_MARGIN'] > 1)
			{
				$nestedFilter->where(
					Query::filter()
						->where('LEFT_MARGIN', '>', (int)$row['LEFT_MARGIN'])
						->where('RIGHT_MARGIN', '<', (int)$row['RIGHT_MARGIN']),
				);
			}
		}

		if ($nestedFilter->hasConditions())
		{
			$children = $this->buildActiveSectionQuery($iblockId)
				->setSelect(['ID'])
				->where($nestedFilter)
				->fetchAll()
			;
			foreach ($children as $child)
			{
				$ids[(int)$child['ID']] = (int)$child['ID'];
			}
		}

		return array_values($ids);
	}

	private function buildActiveSectionQuery(int $iblockId): Query
	{
		return SectionTable::query()
			->where('IBLOCK_ID', $iblockId)
			->where('ACTIVE', 'Y')
			->where('GLOBAL_ACTIVE', 'Y')
		;
	}

	/**
	 * @param array<int, bool> $selection
	 * @return array<int, Node>|null Nodes of the selected departments and of the subdepartments of nested ones.
	 */
	private function resolveNodeSubtrees(array $selection): ?array
	{
		$structureId = $this->getStructureId();
		if ($structureId === null)
		{
			return null;
		}

		$accessCodes = array_map(
			static fn(int $id): string => self::ACCESS_CODE_PREFIX . $id,
			array_keys($selection),
		);

		try
		{
			$selected = $this->getNodeService()->findAllByAccessCodes(
				$accessCodes,
				$structureId,
				[NodeEntityType::DEPARTMENT],
			);
		}
		catch (Throwable $exception)
		{
			$this->writeToLog($exception);

			return null;
		}

		$nodes = [];
		$found = [];
		$nestedNodeIds = [];
		foreach ($selected as $node)
		{
			$sectionId = $this->readSectionId($node);
			if ($sectionId === null || !isset($selection[$sectionId]) || !$this->isActiveDepartment($node))
			{
				continue;
			}
			$found[$sectionId] = true;
			$nodes[(int)$node->id] = $node;
			if ($selection[$sectionId])
			{
				$nestedNodeIds[] = (int)$node->id;
			}
		}
		if (count($found) !== count($selection))
		{
			return null;
		}

		if ($nestedNodeIds !== [])
		{
			try
			{
				$children = $this->getNodeService()->findChildrenByNodeIds(
					$nestedNodeIds,
					$structureId,
					[NodeEntityType::DEPARTMENT],
					DepthLevel::FULL,
				);
			}
			catch (Throwable $exception)
			{
				$this->writeToLog($exception);

				return null;
			}

			foreach ($children as $child)
			{
				if ($this->isActiveDepartment($child))
				{
					$nodes[(int)$child->id] = $child;
				}
			}
		}

		return $nodes;
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, int[]>
	 */
	private function findSectionIdsByUserIds(array $userIds): array
	{
		$result = [];
		foreach (array_chunk($userIds, self::USER_CHUNK_SIZE) as $chunk)
		{
			$rows = UserTable::query()
				->setSelect(['ID', 'UF_DEPARTMENT'])
				->whereIn('ID', $chunk)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$result[(int)$row['ID']] = $this->normalizeIds((array)($row['UF_DEPARTMENT'] ?? []));
			}
		}

		return $result;
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, int[]> Node ids by user id.
	 */
	private function findNodeIdsByUserIds(array $userIds): array
	{
		$structureId = $this->getStructureId();
		if ($structureId === null)
		{
			return [];
		}

		$result = [];
		try
		{
			foreach (array_chunk($userIds, self::USER_CHUNK_SIZE) as $chunk)
			{
				$members = $this->getNodeMemberService()->findAllByEntityIds(
					entityIds: $chunk,
					nodeTypes: [NodeEntityType::DEPARTMENT],
					structureId: $structureId,
					memberActive: true,
				);
				foreach ($members as $member)
				{
					$result[(int)$member->entityId][(int)$member->nodeId] = (int)$member->nodeId;
				}
			}
		}
		catch (Throwable $exception)
		{
			$this->writeToLog($exception);

			return [];
		}

		return array_map('array_values', $result);
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array{id: int, name: string}>
	 */
	private function findActiveSections(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$rows = $this->buildActiveSectionQuery($this->getStructureIblockId())
			->setSelect(['ID', 'NAME'])
			->whereIn('ID', $ids)
			->fetchAll()
		;

		$sections = [];
		foreach ($rows as $row)
		{
			$sections[(int)$row['ID']] = [
				'id' => (int)$row['ID'],
				'name' => (string)$row['NAME'],
			];
		}

		return $sections;
	}

	/**
	 * @param int[] $nodeIds
	 * @return array<int, array{id: int, name: string}> Departments by node id, addressed by section id.
	 */
	private function findActiveNodes(array $nodeIds): array
	{
		$structureId = $this->getStructureId();
		if ($nodeIds === [] || $structureId === null)
		{
			return [];
		}

		try
		{
			$nodes = $this->getNodeService()->findAllByIds($nodeIds, $structureId, [NodeEntityType::DEPARTMENT]);
		}
		catch (Throwable $exception)
		{
			$this->writeToLog($exception);

			return [];
		}

		$departments = [];
		foreach ($nodes as $node)
		{
			$sectionId = $this->readSectionId($node);
			if ($sectionId !== null && $this->isActiveDepartment($node))
			{
				$departments[(int)$node->id] = [
					'id' => $sectionId,
					'name' => (string)$node->name,
				];
			}
		}

		return $departments;
	}

	private function getStructureId(): ?int
	{
		if ($this->structureId !== null)
		{
			return $this->structureId;
		}

		try
		{
			$structureId = (int)$this->getNodeService()->getRootNode()?->structureId;
		}
		catch (Throwable $exception)
		{
			$this->writeToLog($exception);

			return null;
		}

		$this->structureId = $structureId > 0 ? $structureId : null;

		return $this->structureId;
	}

	private function isActiveDepartment(Node $node): bool
	{
		return $node->type === NodeEntityType::DEPARTMENT && $node->active && $node->globalActive;
	}

	/**
	 * The department selector keeps addressing a migrated department by its iblock section id,
	 * which humanresources stores as the access code "D<id>".
	 */
	private function readSectionId(Node $node): ?int
	{
		$accessCode = (string)$node->accessCode;
		if (!preg_match('/^' . self::ACCESS_CODE_PREFIX . '(\d+)$/', $accessCode, $matches))
		{
			return null;
		}

		$id = (int)$matches[1];

		return $id > 0 ? $id : null;
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$result = [];
		foreach ($ids as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$result[$id] = $id;
			}
		}

		return array_values($result);
	}

	private function writeToLog(Throwable $exception): void
	{
		try
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
		catch (Throwable)
		{
		}
	}
}
