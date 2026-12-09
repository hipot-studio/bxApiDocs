<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Delete\Relation;

use Bitrix\Tasks\V2\Internal\DI\Container;

/**
 * Links die together with the items they hang on, but the mass removal of a checklist runs without post actions,
 * so the cascade needs a cleanup of its own. Denormalised SOURCE_TASK_ID makes it a single delete that does not
 * depend on the order of the checklist table operations.
 */
class DeleteChecklistTaskLinks
{
	public function __invoke(array $fullTaskData): void
	{
		Container::getInstance()->getCheckListTaskLinkRepository()->deleteBySourceTaskId((int)$fullTaskData['ID']);
	}
}
