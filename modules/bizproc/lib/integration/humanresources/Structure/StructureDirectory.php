<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * Nodes, employees and team heads of the company structure addressed by the identifiers of humanresources.
 * Every read answers empty while the module is not installed.
 */
interface StructureDirectory
{
	public function isAvailable(): bool;

	/**
	 * Names of the nodes found; a node of another branch, when the branch is given, is absent.
	 *
	 * @param int[] $nodeIds
	 * @return array<int, string> nodeId => name
	 */
	public function getNodeNames(array $nodeIds, ?StructureBranch $branch = null): array;

	/**
	 * Every node of the branch below each node asked for, the node itself included when it is of the branch.
	 * The branch filters the descendants, not the nodes asked for: a department asked for in the Team branch
	 * gives the teams below it without itself. All the nodes are read in one batch, and the order of the
	 * descendants in a list is not guaranteed. A node without a result is absent from the map.
	 *
	 * @param int[] $nodeIds
	 * @return array<int, list<int>> nodeId => descendant node ids
	 */
	public function getDescendantNodeIds(array $nodeIds, StructureBranch $branch): array;

	public function getNode(int $nodeId): ?StructureNode;

	public function getRootDepartment(): ?StructureNode;

	/**
	 * Globally active departments the user is a member of, in the order of humanresources; teams are not read.
	 *
	 * @return list<int>
	 */
	public function getUserNodeIds(int $userId): array;

	/**
	 * Employees of the node, of its child departments too when recursive, in the order of humanresources;
	 * a user of several nodes comes once, at the place of the first membership.
	 *
	 * @return list<int>
	 */
	public function getEmployeeIds(int $nodeId, bool $recursive): array;

	public function isUserSubordinate(int $headUserId, int $subUserId): bool;

	public function areTeamsAvailable(): bool;

	/**
	 * One chain per team of the user, from the team up to the root. Each chain yields nodeId => head ids
	 * and ends at the first node without the TeamHead business process authority. Chains are lazy: a node
	 * is read only when the consumer asks for it.
	 *
	 * @return list<\Generator<int, list<int>>>
	 */
	public function getTeamHeadChains(int $userId): array;
}
