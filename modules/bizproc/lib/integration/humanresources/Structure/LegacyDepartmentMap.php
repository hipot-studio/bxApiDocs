<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * Intranet departments mapped onto the nodes of humanresources. A department is addressed by its intranet
 * number, the one its legacy access code D<number> carries. Every read answers empty while the module is
 * not installed.
 */
interface LegacyDepartmentMap
{
	public function isAvailable(): bool;

	/**
	 * The node behind an access code, the code passed to humanresources as it is.
	 */
	public function findNodeByAccessCode(string $accessCode): ?StructureNode;

	public function findNodeByDepartmentId(int $departmentId): ?StructureNode;

	/**
	 * The nodes of many departments at once, each one the node findNodeByDepartmentId() finds for it.
	 * A department without a node is absent; empty and non-positive numbers are skipped.
	 *
	 * @param int[] $departmentIds
	 * @return array<int, StructureNode> department number => node
	 */
	public function findNodesByDepartmentIds(array $departmentIds): array;

	/**
	 * Department numbers from the department up to the root; empty for a department without a node.
	 *
	 * @return list<int>
	 */
	public function getDepartmentChain(int $departmentId): array;

	/**
	 * @param int[] $departmentIds
	 * @return array<int, string> department number => name
	 */
	public function getDepartmentNames(array $departmentIds): array;

	public function getDepartmentHeadId(int $departmentId): ?int;
}
