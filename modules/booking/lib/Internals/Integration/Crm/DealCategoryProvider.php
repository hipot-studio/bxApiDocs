<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Main\Loader;
use CCrmOwnerType;

class DealCategoryProvider
{
	/**
	 * Deal categories the user may read, the default one and the fate of the category already saved
	 * at the resource: keys `crmAvailable`, `categories`, `defaultCategoryId`, `currentCategoryMissing`.
	 * The first one stands apart from an empty list because "crm is off" and "no funnel is available
	 * to you" are different states of the interface.
	 */
	public function getCategories(int $userId, int|null $currentCategoryId = null): array
	{
		if (!$this->isAvailable())
		{
			return $this->buildEmptyCategories(false);
		}

		$factory = $this->getDealFactory();
		if (!$factory)
		{
			return $this->buildEmptyCategories(true);
		}

		$userPermissions = Container::getInstance()->getUserPermissions($userId);
		$defaultCategoryId = $factory->getDefaultCategory()?->getId() ?? 0;

		$categories = [];
		$readableCategories = $userPermissions->category()->filterAvailableForReadingCategories($factory->getCategories());
		foreach ($readableCategories as $category)
		{
			$categories[] = $this->buildCategory(
				(int)$category->getId(),
				$category->getName(),
				$category->getIsDefault(),
				false,
				$userPermissions,
			);
		}

		$currentCategoryMissing = false;
		if ($currentCategoryId !== null && !$this->containsCategory($categories, $currentCategoryId))
		{
			if ($factory->isCategoryExists($currentCategoryId))
			{
				// the name of a category the user may not read stays with the interface
				array_unshift($categories, $this->buildCategory(
					$currentCategoryId,
					null,
					$currentCategoryId === $defaultCategoryId,
					true,
					$userPermissions,
				));
			}
			else
			{
				$currentCategoryMissing = true;
			}
		}

		return [
			'crmAvailable' => true,
			'categories' => $categories,
			'defaultCategoryId' => $defaultCategoryId,
			'currentCategoryMissing' => $currentCategoryMissing,
		];
	}

	protected function isAvailable(): bool
	{
		return Loader::includeModule('crm');
	}

	private function getDealFactory(): Factory|null
	{
		return Container::getInstance()->getFactory(CCrmOwnerType::Deal);
	}

	/**
	 * @return array{id: int, name: string|null, isDefault: bool, canAdd: bool, isHidden: bool}
	 */
	private function buildCategory(
		int $id,
		string|null $name,
		bool $isDefault,
		bool $isHidden,
		UserPermissions $userPermissions,
	): array
	{
		return [
			'id' => $id,
			'name' => $name,
			'isDefault' => $isDefault,
			'canAdd' => $userPermissions->entityType()->canAddItemsInCategory(CCrmOwnerType::Deal, $id),
			'isHidden' => $isHidden,
		];
	}

	private function containsCategory(array $categories, int $categoryId): bool
	{
		foreach ($categories as $category)
		{
			if ($category['id'] === $categoryId)
			{
				return true;
			}
		}

		return false;
	}

	private function buildEmptyCategories(bool $crmAvailable): array
	{
		return [
			'crmAvailable' => $crmAvailable,
			'categories' => [],
			'defaultCategoryId' => 0,
			'currentCategoryMissing' => false,
		];
	}
}
