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
 * Transport gate of "create a task from this item": the feature has to be on and the caller has to be allowed to
 * edit the requested checklist item.
 *
 * The right to create the task itself depends on the fields of the form and is checked by the link service over
 * the assembled task, and the root of a checklist is refused there too — the transport does not repeat either.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class CreateTaskFromItem implements AttributeAccessInterface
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
