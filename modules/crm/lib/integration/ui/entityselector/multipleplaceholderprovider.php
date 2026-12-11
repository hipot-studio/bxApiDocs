<?php

namespace Bitrix\Crm\Integration\UI\EntitySelector;

use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\Service\Container;
use Bitrix\DocumentGenerator\DataProviderManager;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;
use CCrmOwnerType;

final class MultiplePlaceholderProvider extends PlaceholderProvider
{
	public const ENTITY_ID = 'multiple_placeholder';
	protected const ITEM_ID_WHITE_LIST = [];
	protected const INCLUDE_UF_ITEMS_TO_WHITE_LIST = false;

	protected array $entityTypeIds = [];

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->entityTypeIds = array_filter(
			$options['entityTypeIds'] ?? [],
			static function (int $entityTypeId): bool
			{
				return CCrmOwnerType::IsDefined($entityTypeId)
					&& Container::getInstance()
						->getUserPermissions()
						->entityType()
						->canReadItems($entityTypeId)
				;
			}
		);
		$this->entityTypeIds = array_values($this->entityTypeIds);
	}

	public function isAvailable(): bool
	{
		if (!DocumentGeneratorManager::getInstance()->isEnabled())
		{
			return false;
		}

		return count($this->entityTypeIds) > 0;
	}

	/**
	 * Adds a collapsed branch per entity type: a type loads its fields on expanding.
	 *
	 * @param Dialog $dialog
	 * @return void
	 */
	public function fillDialog(Dialog $dialog): void
	{
		if (!$this->isStreamingMode())
		{
			$dialog->addRecentItems($this->makeItems());

			return;
		}

		foreach ($this->getTypeRootIds() as $entityTypeId => $rootId)
		{
			$root = $this->makeBranchItem($rootId, (string)CCrmOwnerType::GetDescription($entityTypeId));
			$dialog->addRecentItem($root);
			$this->addPreselectedLeaves($dialog, $entityTypeId, [$root]);
		}
		$this->enableDynamicSearch($dialog);
	}

	/**
	 * Returns the whole tree for empty $ids, otherwise only the fields with the requested codes of every type.
	 *
	 * @param array $ids placeholder codes
	 * @return Item[]
	 */
	public function getItems(array $ids): array
	{
		if ($ids === [] || !$this->isStreamingMode())
		{
			return $this->makeItems();
		}

		$result = [];
		foreach ($this->getTypeRootIds() as $entityTypeId => $rootId)
		{
			array_push($result, ...$this->makeAddressedLeaves($entityTypeId, $ids));
		}

		return $result;
	}

	/**
	 * Adds the fields of the expanded entity type.
	 *
	 * @param Item $parentItem
	 * @param Dialog $dialog
	 * @return void
	 */
	public function getChildren(Item $parentItem, Dialog $dialog): void
	{
		if ($parentItem->getEntityId() !== static::ENTITY_ID || !$this->isStreamingMode())
		{
			return;
		}

		$rootId = (string)$parentItem->getId();
		$entityTypeId = array_search($rootId, $this->getTypeRootIds(), true);
		if ($entityTypeId !== false)
		{
			$dialog->addItems($this->makeBranchLeaves($entityTypeId, $rootId));
		}
	}

	/**
	 * Adds every field of every type that matches the query, the complete answer the client cache refines.
	 *
	 * @param SearchQuery $searchQuery
	 * @param Dialog $dialog
	 * @return void
	 */
	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		if (!$this->isStreamingMode())
		{
			return;
		}

		$words = $searchQuery->getQueryWords();
		foreach ($this->getTypeRootIds() as $entityTypeId => $rootId)
		{
			$dialog->addItems($this->searchBranchLeaves($entityTypeId, $rootId, $words));
		}
	}

	protected function makeItems(): array
	{
		if (!$this->isStreamingMode())
		{
			return $this->makeItemsFromTemplateFields();
		}

		$result = [];
		foreach ($this->getTypeRootIds() as $entityTypeId => $rootId)
		{
			$title = (string)CCrmOwnerType::GetDescription($entityTypeId);
			$leaves = array_values($this->readBranchLeaves($entityTypeId, $rootId));
			$result[] = $this->makeBranchItem($rootId, $title, $leaves);
		}

		return $result;
	}

	private function makeItemsFromTemplateFields(): array
	{
		if (!DocumentGeneratorManager::getInstance()->isEnabled())
		{
			return [];
		}

		$dgManager = DocumentGeneratorManager::getInstance();
		$dpManager = DataProviderManager::getInstance();

		$result = [];
		array_walk($this->entityTypeIds, function (int $entityTypeId) use ($dgManager, $dpManager, &$result)
		{
			$this->entityTypeId = $entityTypeId;

			$providerClassName = $dgManager->getCrmOwnerTypeProvider($entityTypeId, false);
			if ($providerClassName !== null)
			{
				$placeholders = $dpManager->getDefaultTemplateFields($providerClassName, [], [], false);
				$placeholders = $this->filterItems($placeholders);
				$placeholders = $this->withoutClosedToReader($placeholders, $providerClassName);

				$result = array_merge($result, $this->makeItemsAsTree($placeholders));
			}
		});

		return $result;
	}

	/**
	 * @return array<int, string> entity type id => its root branch id, in the order of the options
	 */
	private function getTypeRootIds(): array
	{
		$result = [];
		foreach ($this->entityTypeIds as $entityTypeId)
		{
			if ($this->getDataProviderClass($entityTypeId) !== null)
			{
				$result[$entityTypeId] = CCrmOwnerType::ResolveName($entityTypeId);
			}
		}

		return $result;
	}
}
