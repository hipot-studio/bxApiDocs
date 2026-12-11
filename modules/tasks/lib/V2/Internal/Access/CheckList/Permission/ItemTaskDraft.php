<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access\CheckList\Permission;

use Attribute;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\V2\Internal\Access\AttributeAccessInterface;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkFeature;

/**
 * Transport gate of the draft the form of creation opens on: the feature has to be on and the caller has to be
 * allowed to edit the requested checklist item.
 *
 * Nothing is written behind this gate, and the creation it precedes goes through the common path of Task.add,
 * where the rights of the task itself are decided by the rule of creation.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class ItemTaskDraft implements AttributeAccessInterface
{
	use ItemSourceTaskTrait;

	public function check(Entity\EntityInterface $entity, Context $context, array $parameters = []): bool
	{
		if (!TaskLinkFeature::isOn())
		{
			return false;
		}

		$sourceTaskId = $this->resolveSourceTaskId($entity);

		return $sourceTaskId > 0 && TaskAccessController::can(
			userId: $context->getUserId(),
			action: ActionDictionary::ACTION_CHECKLIST_EDIT,
			itemId: $sourceTaskId,
			params: ['ID' => (int)$entity->getId()],
		);
	}
}
