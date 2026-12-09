<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Service\Access;

/**
 * The warm-up of the departments of the members of the tasks of one answer, declared by the layer that asks for it
 * and carried out by the layer of the rights.
 *
 * @internal The contract exists for the rule of the deletion in the read model of the link "checklist item to
 * task" and is not an invitation to warm up the departments from other code.
 */
interface MembersDepartmentsPreloaderInterface
{
	/**
	 * @param int[] $taskIds
	 */
	public function preloadMembersDepartments(int $userId, array $taskIds): void;
}
