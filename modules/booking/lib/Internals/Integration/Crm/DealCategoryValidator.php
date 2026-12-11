<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use CCrmOwnerType;

/**
 * The deal funnel a resource points at, checked on the way into storage. One and the same check serves the
 * wizard and REST, so both refuse a resource on the same grounds.
 */
class DealCategoryValidator
{
	/**
	 * A funnel is checked only when it is being changed. Without that, a user who has lost the rights to a
	 * funnel chosen long ago would no longer be able to save the resource at all, over an edit that has
	 * nothing to do with deals.
	 *
	 * Zero is the identifier of a real funnel, so "nothing chosen" is null and only null skips the check.
	 */
	public function validate(int|null $newCategoryId, int|null $savedCategoryId, int $userId): Result
	{
		$result = new Result();

		if ($newCategoryId === null || $newCategoryId === $savedCategoryId)
		{
			return $result;
		}

		if (!$this->isAvailable())
		{
			return $result->addError(new Error('Deal category cannot be chosen while the crm module is off'));
		}

		$factory = $this->getDealFactory();
		if (!$factory || !$factory->isCategoryExists($newCategoryId))
		{
			return $result->addError(new Error('Deal category does not exist'));
		}

		$canAddItems = Container::getInstance()
			->getUserPermissions($userId)
			->entityType()
			->canAddItemsInCategory(CCrmOwnerType::Deal, $newCategoryId)
		;

		if (!$canAddItems)
		{
			return $result->addError(new Error('Access denied to add deals in the chosen category'));
		}

		return $result;
	}

	protected function isAvailable(): bool
	{
		return Loader::includeModule('crm');
	}

	private function getDealFactory(): Factory|null
	{
		return Container::getInstance()->getFactory(CCrmOwnerType::Deal);
	}
}
