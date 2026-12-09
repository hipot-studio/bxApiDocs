<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access\CheckList\Permission;

use Attribute;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\V2\Internal\Access\AttributeAccessInterface;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Entity;

/**
 * Right to change the checklist an item belongs to: the link hangs on the item, so releasing it asks for the very
 * right that edits that checklist — the same one the link service decides the operation itself by.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
class ItemLinkEdit implements AttributeAccessInterface
{
	use ItemSourceTaskTrait;

	public function check(Entity\EntityInterface $entity, Context $context, array $parameters = []): bool
	{
		$sourceTaskId = $this->resolveSourceTaskId($entity);

		return $sourceTaskId > 0 && TaskAccessController::can(
			userId: $context->getUserId(),
			action: ActionDictionary::ACTION_CHECKLIST_EDIT,
			itemId: $sourceTaskId,
		);
	}
}
