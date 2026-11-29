<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Interface;

use Bitrix\Main\ORM\Query\Query;

/**
 * Answers about departments of the company structure.
 *
 * A department is addressed by the id the department selector of ui.entity-selector gives,
 * that is the id of the intranet structure iblock section, whatever source the structure is kept in.
 */
interface DepartmentDirectoryInterface
{
	public function isAvailable(): bool;

	/**
	 * Builds a query of ids of active real users who are members of the departments.
	 *
	 * @param list<array{id: int, includeNested: bool}> $departments
	 * @return Query|null Null when departments are unavailable or one of them is unknown.
	 */
	public function buildMemberIdQuery(array $departments): ?Query;

	/**
	 * @param int[] $userIds
	 * @return array<int, list<array{id: int, name: string}>> Active departments of every user.
	 */
	public function findDepartmentsByUserIds(array $userIds): array;

	/**
	 * @return int[] Ids of the department and of all its active subdepartments; empty for an unknown one.
	 */
	public function findSubtreeIds(int $id): array;
}
