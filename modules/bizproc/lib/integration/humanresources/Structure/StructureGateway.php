<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * Reads of the company structure the resolver needs. The only place allowed to know humanresources
 * is the implementation; the resolver and the activity talk to this interface.
 */
interface StructureGateway
{
	public function isAvailable(StructureBranch $branch): bool;

	/**
	 * Active nodes of the branch the user holds an active membership in. A membership switched off (a
	 * dismissed or deactivated user) and a virtual user (bot, technical account) give no node.
	 *
	 * @return int[]
	 */
	public function getUserNodeIds(int $userId, StructureBranch $branch): array;

	/**
	 * Chain of every node asked for: the node itself, then its ancestors up to the root of the branch.
	 * A node the branch does not hold is absent from the result; the order of $nodeIds is kept.
	 *
	 * @param int[] $nodeIds
	 * @return array<int, int[]> nodeId => chain
	 */
	public function getChainsToRoot(array $nodeIds, StructureBranch $branch): array;

	/**
	 * Business process authority codes (HEAD, DEPUTY_HEAD, TEAM_HEAD, TEAM_DEPUTY, TEAM_EMPLOYEE, ...)
	 * per node. Nodes without a single row are absent from the result.
	 *
	 * @param int[] $nodeIds
	 * @return array<int, list<string>> nodeId => authority codes
	 */
	public function getBusinessProcAuthority(array $nodeIds): array;

	/**
	 * Active user members of the nodes holding the roles the authority codes stand for. Codes that
	 * have no role in the branch are ignored.
	 *
	 * @param int[] $nodeIds
	 * @param string[] $authorityCodes
	 * @return array<int, array<string, int[]>> nodeId => authority code => user ids
	 */
	public function getMemberIdsByAuthority(array $nodeIds, StructureBranch $branch, array $authorityCodes): array;

	/**
	 * Globally active nodes of the branch the user leads themselves: an active membership of a real user
	 * with the head role of the branch. Children of a headed node are not included. Empty while the
	 * structure is not converted; asked anew on every call.
	 *
	 * @return list<int>
	 */
	public function getHeadedNodeIds(int $userId, StructureBranch $branch): array;

	/**
	 * Active real users that are members of the nodes in any role, without descending into child nodes.
	 *
	 * @param int[] $nodeIds
	 * @return list<int>
	 */
	public function getActiveMemberIds(array $nodeIds): array;
}
