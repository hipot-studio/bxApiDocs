<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\EntityIdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\IdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\Node\NodeTypeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\RoleFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeMemberFilter;
use Bitrix\HumanResources\Builder\Structure\NodeDataBuilder;
use Bitrix\HumanResources\Builder\Structure\NodeMemberDataBuilder;
use Bitrix\HumanResources\Config\Feature;
use Bitrix\HumanResources\Config\Storage;
use Bitrix\HumanResources\Enum\DepthLevel;
use Bitrix\HumanResources\Enum\Direction;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Public\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Type\NodeMemberRole;
use Bitrix\HumanResources\Type\NodeSettingsAuthorityType;
use Bitrix\Main\Loader;

final class HumanResourcesStructureGateway implements StructureGateway
{
	/** @var array<string, bool> branch value => availability, memoized for the request */
	private static array $availability = [];

	/** @var array<string, bool> branch value => availability, memoized for the instance with the injected check */
	private array $instanceAvailability = [];

	/**
	 * @param \Closure(): bool|null $isModuleIncluded replaces Loader::includeModule('humanresources');
	 * with it the availability is memoized in the instance, not for the request
	 */
	public function __construct(private readonly ?\Closure $isModuleIncluded = null)
	{
	}

	public static function resetAvailabilityCache(): void
	{
		self::$availability = [];
	}

	public function isAvailable(StructureBranch $branch): bool
	{
		if ($this->isModuleIncluded)
		{
			return $this->instanceAvailability[$branch->value] ??= $this->checkAvailability($branch);
		}

		return self::$availability[$branch->value] ??= $this->checkAvailability($branch);
	}

	private function isModuleIncluded(): bool
	{
		return $this->isModuleIncluded ? (bool)($this->isModuleIncluded)() : Loader::includeModule('humanresources');
	}

	private function checkAvailability(StructureBranch $branch): bool
	{
		if (!$this->isModuleIncluded())
		{
			return false;
		}

		if (!Storage::instance()->isCompanyStructureConverted())
		{
			return false;
		}

		return $branch !== StructureBranch::Team || Feature::instance()->isCrossFunctionalTeamsAvailable();
	}

	public function getUserNodeIds(int $userId, StructureBranch $branch): array
	{
		// Not NodeService::findAllByMemberEntityId: it reads memberships of any ACTIVE and virtual users too,
		// while a membership turned off by a dismissal must not give its node.
		$members = NodeMemberDataBuilder::createWithFilter(
			new NodeMemberFilter(
				entityIdFilter: EntityIdFilter::fromEntityId($userId),
				entityType: MemberEntityType::USER,
				nodeFilter: new NodeFilter(
					entityTypeFilter: NodeTypeFilter::fromNodeTypes([$this->nodeType($branch)]),
					active: NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
				),
				active: true,
				withVirtualUsers: false,
			),
		)->getAll();

		return $this->normalizeIds($members->getNodeIds());
	}

	public function getChainsToRoot(array $nodeIds, StructureBranch $branch): array
	{
		$nodeIds = $this->normalizeIds($nodeIds);
		if (!$nodeIds)
		{
			return [];
		}

		// Not NodeService::findParentsByNodeId: it reads the ancestors of one node per call, while the builder
		// turns the whole set plus Direction::ROOT into a single read of the materialized paths. The nodes
		// themselves come back with their ancestors, so the chains are rebuilt without another query.
		$nodes = NodeDataBuilder::createWithFilter(
			new NodeFilter(
				idFilter: IdFilter::fromIds($nodeIds),
				entityTypeFilter: NodeTypeFilter::fromNodeTypes([$this->nodeType($branch)]),
				direction: Direction::ROOT,
				depthLevel: DepthLevel::FULL,
			),
		)->getAll();

		/** @var array<int, Node> $byId */
		$byId = [];
		foreach ($nodes as $node)
		{
			if ($node->id !== null)
			{
				$byId[(int)$node->id] = $node;
			}
		}

		$chains = [];
		foreach ($nodeIds as $nodeId)
		{
			$chain = $this->buildChain($nodeId, $byId);
			if ($chain)
			{
				$chains[$nodeId] = $chain;
			}
		}

		return $chains;
	}

	/**
	 * @param array<int, Node> $byId
	 * @return int[]
	 */
	private function buildChain(int $nodeId, array $byId): array
	{
		$current = $byId[$nodeId] ?? null;
		if ($current === null)
		{
			return [];
		}

		// The order of the read is not relied upon: the chain is rebuilt by parentId.
		$chain = [$nodeId];
		while ($current->parentId !== null)
		{
			$parentId = (int)$current->parentId;
			if (!isset($byId[$parentId]) || in_array($parentId, $chain, true))
			{
				break;
			}

			$chain[] = $parentId;
			$current = $byId[$parentId];
		}

		return $chain;
	}

	public function getBusinessProcAuthority(array $nodeIds): array
	{
		$nodeIds = $this->normalizeIds($nodeIds);
		if (!$nodeIds)
		{
			return [];
		}

		$settings = Container::getNodeSettingsService()->getBusinessProcAuthoritySettingsForNodes($nodeIds);

		$result = [];
		foreach ($settings as $nodeId => $collection)
		{
			$codes = [];
			foreach ($collection->getItems() as $type)
			{
				if ($type instanceof NodeSettingsAuthorityType)
				{
					$codes[] = $type->value;
				}
			}

			if ($codes)
			{
				$result[(int)$nodeId] = array_values(array_unique($codes));
			}
		}

		return $result;
	}

	public function getMemberIdsByAuthority(array $nodeIds, StructureBranch $branch, array $authorityCodes): array
	{
		$nodeIds = $this->normalizeIds($nodeIds);
		if (!$nodeIds)
		{
			return [];
		}

		$result = [];
		foreach (array_unique($authorityCodes) as $code)
		{
			$role = $this->roleByAuthority($branch, (string)$code);
			if ($role === null)
			{
				continue;
			}

			$members = NodeMemberDataBuilder::createWithFilter(
				new NodeMemberFilter(
					entityType: MemberEntityType::USER,
					nodeFilter: new NodeFilter(idFilter: IdFilter::fromIds($nodeIds)),
					active: true,
					roleFilter: RoleFilter::fromRole($role),
				),
			)->getAll();

			foreach ($members as $member)
			{
				$result[(int)$member->nodeId][$code][] = (int)$member->entityId;
			}
		}

		foreach ($result as $nodeId => $byCode)
		{
			foreach ($byCode as $code => $userIds)
			{
				$result[$nodeId][$code] = array_values(array_unique($userIds));
			}
		}

		return $result;
	}

	public function getHeadedNodeIds(int $userId, StructureBranch $branch): array
	{
		// Not isAvailable(): the answer must not be memoized, and the teams feature is not asked here.
		if (!$this->isModuleIncluded() || !Storage::instance()->isCompanyStructureConverted())
		{
			return [];
		}

		$members = NodeMemberDataBuilder::createWithFilter(
			new NodeMemberFilter(
				entityIdFilter: EntityIdFilter::fromEntityId($userId),
				entityType: MemberEntityType::USER,
				nodeFilter: new NodeFilter(
					entityTypeFilter: NodeTypeFilter::fromNodeTypes([$this->nodeType($branch)]),
					active: NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
				),
				active: true,
				roleFilter: RoleFilter::fromRole($this->headRole($branch)),
				withVirtualUsers: false,
			),
		)->getAll();

		return $this->normalizeIds($members->getNodeIds());
	}

	public function getActiveMemberIds(array $nodeIds): array
	{
		$nodeIds = $this->normalizeIds($nodeIds);
		if (!$nodeIds || !$this->isModuleIncluded())
		{
			return [];
		}

		$members = NodeMemberDataBuilder::createWithFilter(
			new NodeMemberFilter(
				entityType: MemberEntityType::USER,
				nodeFilter: new NodeFilter(idFilter: IdFilter::fromIds($nodeIds)),
				active: true,
				withVirtualUsers: false,
			),
		)->getAll();

		$userIds = [];
		foreach ($members as $member)
		{
			$userIds[] = $member->entityId;
		}

		return $this->normalizeIds($userIds);
	}

	private function headRole(StructureBranch $branch): NodeMemberRole
	{
		return match ($branch)
		{
			StructureBranch::Department => NodeMemberRole::Head,
			StructureBranch::Team => NodeMemberRole::TeamHead,
		};
	}

	private function nodeType(StructureBranch $branch): NodeEntityType
	{
		return match ($branch)
		{
			StructureBranch::Department => NodeEntityType::DEPARTMENT,
			StructureBranch::Team => NodeEntityType::TEAM,
		};
	}

	private function roleByAuthority(StructureBranch $branch, string $code): ?NodeMemberRole
	{
		return match ($branch)
		{
			StructureBranch::Department => match ($code)
			{
				NodeSettingsAuthorityType::DepartmentHead->value => NodeMemberRole::Head,
				NodeSettingsAuthorityType::DepartmentDeputy->value => NodeMemberRole::DeputyHead,
				default => null,
			},
			// A team node carries the department codes too: SaveNodeSettingsCommand does not forbid them for
			// a team, and the default settings agent of humanresources writes HEAD to every node there is.
			// On a team they mean the same thing its own codes do.
			StructureBranch::Team => match ($code)
			{
				NodeSettingsAuthorityType::TeamHead->value,
				NodeSettingsAuthorityType::DepartmentHead->value => NodeMemberRole::TeamHead,
				NodeSettingsAuthorityType::TeamDeputy->value,
				NodeSettingsAuthorityType::DepartmentDeputy->value => NodeMemberRole::TeamDeputyHead,
				NodeSettingsAuthorityType::TeamEmployee->value => NodeMemberRole::TeamEmployee,
				default => null,
			},
		};
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$normalized = [];
		foreach ($ids as $id)
		{
			if ((int)$id > 0)
			{
				$normalized[] = (int)$id;
			}
		}

		return array_values(array_unique($normalized));
	}
}
