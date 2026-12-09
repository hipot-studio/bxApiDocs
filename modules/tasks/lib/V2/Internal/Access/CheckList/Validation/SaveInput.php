<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access\CheckList\Validation;

use Attribute;
use Bitrix\Tasks\V2\Internal\Access\AttributeAccessInterface;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Validation\SavePayloadValidator;

#[Attribute(Attribute::TARGET_PARAMETER)]
class SaveInput implements AttributeAccessInterface
{
	public function check(Entity\EntityInterface $entity, Context $context, array $parameters = []): bool
	{
		if (!$entity instanceof Entity\Task)
		{
			return false;
		}

		Container::getInstance()
			->get(SavePayloadValidator::class)
			->validate($entity->checklist, $entity->getId(), strictV2: true)
		;

		return true;
	}
}
