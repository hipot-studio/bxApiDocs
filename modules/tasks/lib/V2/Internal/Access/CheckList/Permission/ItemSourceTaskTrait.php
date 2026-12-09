<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access\CheckList\Permission;

use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Repository\CheckListEntityRepositoryInterface;

/**
 * Item driven permission attributes get an item and have to reach the task whose rights decide the action.
 */
trait ItemSourceTaskTrait
{
	protected function resolveSourceTaskId(Entity\EntityInterface $entity): int
	{
		$itemId = (int)$entity->getId();
		if ($itemId <= 0)
		{
			return 0;
		}

		try
		{
			return Container::getInstance()
				->get(CheckListEntityRepositoryInterface::class)
				->getIdByCheckListId($itemId, Entity\CheckList\Type::Task)
			;
		}
		catch (CheckListNotFoundException)
		{
			return 0;
		}
	}
}
