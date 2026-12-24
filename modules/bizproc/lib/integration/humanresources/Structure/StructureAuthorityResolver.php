<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * Who is authorized for a user by the business process settings of the structure: every node of the
 * user climbs towards the root and the first node with a non-empty set of authorized members answers
 * for its chain. A node without authority rows is not authorized; a node whose set contains the user
 * himself is skipped whole. The gateway is asked in batches: nodes, chains, authority, members.
 *
 * {@see self::resolveChain()} is the same climb read to the end instead of to the first answer: every
 * authorized node of the way answers for a step of its own.
 */
final class StructureAuthorityResolver
{
	public function __construct(private readonly StructureGateway $gateway)
	{
	}

	/**
	 * Whether the branch may be climbed in this hit: it also connects the module of the structure, which a
	 * climb read in a hit of its own (an answer to a task, a resumed process) does not have connected yet.
	 */
	public function isAvailable(StructureBranch $branch): bool
	{
		return $this->gateway->isAvailable($branch);
	}

	public function resolve(int $userId, StructureBranch $branch): StructureResolution
	{
		$climb = $this->readClimb($userId, $branch);
		if ($climb === null)
		{
			return new StructureResolution([], StructureResolution::REASON_NO_NODES, []);
		}

		[$chains, $authority, $members] = $climb;

		$userIds = [];
		$appliedNodes = [];
		foreach ($chains as $chain)
		{
			foreach ($chain as $nodeId)
			{
				$nodeCodes = $authority[$nodeId] ?? [];
				if (!$nodeCodes)
				{
					continue;
				}

				$authorized = $this->authorizedAtNode($members[$nodeId] ?? [], $nodeCodes);
				if (!$authorized || in_array($userId, $authorized, true))
				{
					continue;
				}

				$userIds = array_merge($userIds, $authorized);
				$appliedNodes[$nodeId] = $nodeCodes;
				break;
			}
		}

		$userIds = array_values(array_unique($userIds));

		return new StructureResolution(
			$userIds,
			$userIds ? null : StructureResolution::REASON_NO_AUTHORIZED,
			$appliedNodes,
		);
	}

	/**
	 * The same climb, but it does not stop at the first authorized node: every authorized node of a chain
	 * answers for its own step, and the k-th authorized nodes of all chains of the user make step k of the
	 * branch. The branches are walked whole one after another in the order of the author and their steps
	 * are glued into one chain: an employee stays on the earliest step of it whatever branch asked for him,
	 * a step left without anybody is dropped and the rest move up. $maxSteps bounds the combined chain, so
	 * the next branch is not climbed at all once the limit is full, and such a chain is a truncated one.
	 *
	 * @param list<StructureBranch> $branches
	 */
	public function resolveChain(int $userId, array $branches, int $maxSteps): StructureChainResolution
	{
		$steps = [];
		$appliedNodes = [];
		$taken = [];
		$truncated = false;
		$isKnownInAnyBranch = false;

		foreach ($branches as $branch)
		{
			if (count($steps) >= $maxSteps)
			{
				$truncated = true;
				break;
			}

			$levels = $this->climbLevels($userId, $branch);
			if ($levels === null)
			{
				continue;
			}

			$isKnownInAnyBranch = true;

			foreach ($levels as $level)
			{
				$stepUserIds = self::takeNewcomers($level['users'], $taken);
				if (!$stepUserIds)
				{
					continue;
				}

				if (count($steps) >= $maxSteps)
				{
					$truncated = true;
					break;
				}

				$steps[] = $stepUserIds;
				$appliedNodes[$branch->value] = ($appliedNodes[$branch->value] ?? []) + $level['nodes'];
			}
		}

		return new StructureChainResolution(
			$steps,
			$steps ? null : self::emptyChainReason($isKnownInAnyBranch),
			$appliedNodes,
			$truncated,
		);
	}

	/**
	 * The authorized levels of the climb of one branch, in the order of the climb: level k unites the k-th
	 * authorized nodes of every chain of the user. Null means the user is in no node of the branch at all.
	 *
	 * @return list<array{users: int[], nodes: array<int, list<string>>}>|null
	 */
	public function climbLevels(int $userId, StructureBranch $branch): ?array
	{
		$climb = $this->readClimb($userId, $branch);
		if ($climb === null)
		{
			return null;
		}

		[$chains, $authority, $members] = $climb;

		return $this->collectLevels($userId, $chains, $authority, $members);
	}

	/**
	 * What the portal is asked for either way the climb is read: the nodes of the user, their chains to
	 * the root, the authority of every node of those chains and the members behind it. Null means the
	 * user is in no node of the branch at all.
	 *
	 * @return array{0: array<int, int[]>, 1: array<int, list<string>>, 2: array<int, array<string, int[]>>}|null
	 */
	private function readClimb(int $userId, StructureBranch $branch): ?array
	{
		$userNodeIds = $this->gateway->getUserNodeIds($userId, $branch);
		if (!$userNodeIds)
		{
			return null;
		}

		$chains = $this->gateway->getChainsToRoot($userNodeIds, $branch);
		$allNodeIds = array_values(array_unique(array_merge(...array_values($chains))));
		$authority = $this->gateway->getBusinessProcAuthority($allNodeIds);

		$members = [];
		$authorizedNodeIds = array_values(array_intersect($allNodeIds, array_keys($authority)));
		$codes = array_values(array_unique(array_merge([], ...array_values($authority))));
		if ($authorizedNodeIds && $codes)
		{
			$members = $this->gateway->getMemberIdsByAuthority($authorizedNodeIds, $branch, $codes);
		}

		return [$chains, $authority, $members];
	}

	/**
	 * @param array<int, int[]> $chains
	 * @param array<int, list<string>> $authority
	 * @param array<int, array<string, int[]>> $members
	 * @return list<array{users: int[], nodes: array<int, list<string>>}> the authorized nodes of every
	 *   chain by their position in it, the chains united level by level
	 */
	private function collectLevels(int $userId, array $chains, array $authority, array $members): array
	{
		$levels = [];
		foreach ($chains as $chain)
		{
			$level = 0;
			foreach ($chain as $nodeId)
			{
				$nodeCodes = $authority[$nodeId] ?? [];
				if (!$nodeCodes)
				{
					continue;
				}

				$authorized = $this->authorizedAtNode($members[$nodeId] ?? [], $nodeCodes);
				if (!$authorized || in_array($userId, $authorized, true))
				{
					continue;
				}

				$levels[$level] ??= ['users' => [], 'nodes' => []];
				$levels[$level]['users'] = array_merge($levels[$level]['users'], $authorized);
				$levels[$level]['nodes'][$nodeId] = $nodeCodes;
				$level++;
			}
		}

		return $levels;
	}

	/**
	 * The members of the level no earlier step of the combined chain has asked for yet.
	 *
	 * @param int[] $levelUserIds
	 * @param array<int, true> $taken the members the chain already keeps, grown by the call
	 * @return list<int>
	 */
	private static function takeNewcomers(array $levelUserIds, array &$taken): array
	{
		$stepUserIds = [];
		foreach ($levelUserIds as $memberId)
		{
			if (!isset($taken[$memberId]))
			{
				$taken[$memberId] = true;
				$stepUserIds[] = $memberId;
			}
		}

		return $stepUserIds;
	}

	/**
	 * The structure knows nothing about the user only when no branch of the climb has a node of him: one
	 * branch that does is enough for the empty chain to mean nobody authorized above him.
	 */
	private static function emptyChainReason(bool $isKnownInAnyBranch): string
	{
		return $isKnownInAnyBranch ? StructureResolution::REASON_NO_AUTHORIZED : StructureResolution::REASON_NO_NODES;
	}

	/**
	 * @param array<string, int[]> $membersByCode
	 * @param list<string> $nodeCodes
	 * @return int[]
	 */
	private function authorizedAtNode(array $membersByCode, array $nodeCodes): array
	{
		$authorized = [];
		foreach ($nodeCodes as $code)
		{
			foreach ($membersByCode[$code] ?? [] as $memberId)
			{
				$authorized[] = (int)$memberId;
			}
		}

		return array_values(array_unique($authorized));
	}
}
