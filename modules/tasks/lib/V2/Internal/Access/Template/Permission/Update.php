<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access\Template\Permission;

use Attribute;
use Bitrix\Main\Access\AccessibleController;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TemplateAccessController;
use Bitrix\Tasks\V2\Internal\Access\Adapter\TemplateModelAdapter;
use Bitrix\Tasks\V2\Internal\Access\AccessUserErrorInterface;
use Bitrix\Tasks\V2\Internal\Access\AttributeAccessInterface;
use Bitrix\Tasks\V2\Internal\Access\ExistingEntityIdGuardTrait;
use Bitrix\Tasks\V2\Internal\Access\Factory\AccessControllerTrait;
use Bitrix\Tasks\V2\Internal\Access\Registry\TemplateAccessCacheLoader;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;

#[Attribute(Attribute::TARGET_PARAMETER)]
class Update implements AttributeAccessInterface, AccessUserErrorInterface
{
	use AccessControllerTrait;
	use ExistingEntityIdGuardTrait;

	public function check(Entity\EntityInterface|Entity\EntityCollectionInterface $entity, Context $context, array $parameters = []): bool
	{
		$accessController = TemplateAccessController::getInstance($context->getUserId());
		if (!$this->guardExistingEntityId($entity))
		{
			return false;
		}

		if ($entity instanceof Entity\EntityInterface)
		{
			return $this->checkEntity($entity, $accessController);
		}

		Container::getInstance()
			->get(TemplateAccessCacheLoader::class)
			->preloadForAccess($context->getUserId(), $entity->getIds())
		;

		foreach ($entity as $item)
		{
			if (!$this->checkEntity($item, $accessController))
			{
				return false;
			}
		}

		return true;
	}

	private function checkEntity(Entity\EntityInterface $entity, AccessibleController $accessController): bool
	{
		if (!$entity instanceof Entity\Template)
		{
			return false;
		}

		$adapter = $this->getAdapter($entity);
		if (!$adapter instanceof TemplateModelAdapter)
		{
			return false;
		}

		// an update names its template by the id of the operation, and that is the state the fields patch
		$before = $adapter->create();
		$after = $adapter->transformOver((int)$entity->getId());

		return $accessController->check(ActionDictionary::ACTION_TEMPLATE_SAVE, $before, $after);
	}
}
