<?php

namespace Bitrix\Crm\Integration\UI\EntitySelector;

use Bitrix\Crm\Comparer\ComparerBase;
use Bitrix\Crm\Controller\Entity;
use Bitrix\Crm\DealTable;
use Bitrix\Crm\Format\PersonNameFormatter;
use Bitrix\Crm\Integration\Main\UISelector\CrmDynamics;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Relation\EntityRelationTable;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Search;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\UI\EntitySelector;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\Collection;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\RecentCollection;
use Bitrix\UI\EntitySelector\RecentItem;
use Bitrix\UI\EntitySelector\SearchQuery;
use Bitrix\UI\EntitySelector\Tab;
use CCrmEntitySelectorHelper;
use CCrmOwnerType;

abstract class EntityProvider extends BaseProvider
{
	protected ?int $ownerId = null;

	protected bool $withRequisites = false;
	protected bool $showTab = false;
	protected bool $showEntityTypeNameInHeader = false;
	protected bool $hideClosedItems = false;

	protected UserPermissions $userPermissions;
	private bool $withoutGlobalRecentItems = false;
	private bool $withoutRecentItems = false;

	protected bool $notLinkedOnly = false;
	private int $sourceTypeId;

	protected bool $allowAllTypeItem = false;
	protected bool $allowUnboundItem = false;

	public const ALL_TYPE_ID_PREFIX = 'ALL_';
	public const UNBOUND_ID = 'NONE';

	abstract protected function getEntityTypeId(): int;

	abstract protected function fetchEntryIds(array $filter): array;

	public function __construct(array $options = [])
	{
		parent::__construct();

		Container::getInstance()->getLocalization()->loadMessages();

		if (isset($options['ownerId']))
		{
			$this->ownerId = (int)$options['ownerId'];
		}

		$this->withRequisites = (bool)($options['withRequisites'] ?? $this->withRequisites);
		$this->options['withRequisites'] = $this->withRequisites;

		// tabs are currently supported in contacts and companies, for other providers you need to add icons first
		$this->showTab = (bool)($options['showTab'] ?? $this->showTab);
		$this->options['showTab'] = $this->showTab;

		if (isset($options['showEntityTypeNameInHeader']))
		{
			$this->showEntityTypeNameInHeader = (bool)$options['showEntityTypeNameInHeader'];
		}

		if (isset($options['hideClosedItems']))
		{
			$this->hideClosedItems = (bool)$options['hideClosedItems'];
		}

		if (isset($options['withoutGlobalRecentItems']))
		{
			$this->withoutGlobalRecentItems = (bool)$options['withoutGlobalRecentItems'];
		}

		if (isset($options['withoutRecentItems']))
		{
			$this->withoutRecentItems = (bool)$options['withoutRecentItems'];
		}

		if (isset($options['notLinkedOnly']))
		{
			$this->notLinkedOnly = (bool)($options['notLinkedOnly'] ?? $this->notLinkedOnly);
		}

		if (isset($options['sourceTypeId']))
		{
			$this->sourceTypeId = (int)$options['sourceTypeId'];
		}

		if (isset($options['allowAllTypeItem']))
		{
			$this->allowAllTypeItem = (bool)$options['allowAllTypeItem'];
		}

		if (isset($options['allowUnboundItem']))
		{
			$this->allowUnboundItem = (bool)$options['allowUnboundItem'];
		}

		$this->userPermissions = Container::getInstance()->getUserPermissions();
	}

	public function isAvailable(): bool
	{
		$restriction = RestrictionManager::getSearchLimitRestriction();
		$entityTypeId = $this->getEntityTypeId();
		if ($restriction->isExceeded($entityTypeId))
		{
			return false;
		}

		$categoryId = $this->getCategoryId();
		if ($categoryId > 0)
		{
			return $this->userPermissions->entityType()->canReadItemsInCategory(
				$entityTypeId,
				$categoryId,
			);
		}

		return $this->userPermissions->entityType()->canReadItems($entityTypeId);
	}

	public function getItems(array $ids): array
	{
		return array_merge($this->makeSyntheticItems($ids), $this->makeItemsByIds($ids));
	}

	public function getSelectedItems(array $ids): array
	{
		return array_merge($this->makeSyntheticItems($ids), $this->makeItemsByIds($ids));
	}

	protected function getRecentItemsCount(array $recentItemsByEntityId): int
	{
		return Entity::ITEMS_LIMIT - count($recentItemsByEntityId);
	}

	public function fillDialog(Dialog $dialog): void
	{
		foreach ($this->makeSyntheticItems() as $syntheticItem)
		{
			$dialog->addItem($syntheticItem);
		}

		$itemEntityId = $this->getItemEntityId();
		$recentItems = $this->withoutRecentItems ? $dialog->cleanRecentItems() : $dialog->getRecentItems();
		$recentItemsByEntityId = $recentItems->getEntityItems($itemEntityId);
		$remainingItemsCount = $this->getRecentItemsCount($recentItemsByEntityId);

		if ($remainingItemsCount > 0 && !$this->withoutGlobalRecentItems)
		{
			foreach ($dialog->getGlobalRecentItems()->getEntityItems($this->getItemEntityId()) as $globalRecentItem)
			{
				if ($remainingItemsCount === 0)
				{
					break;
				}

				if (!$recentItems->has($globalRecentItem))
				{
					$recentItems->add($globalRecentItem);
					$remainingItemsCount--;
				}
			}
		}

		if ($remainingItemsCount > 0)
		{
			$context = $dialog->getContext() ?: EntitySelector::CONTEXT;
			$moreItemIds = $this->getRecentItemIds($context);

			foreach ($moreItemIds as $itemId)
			{
				if ($remainingItemsCount === 0)
				{
					break;
				}

				$recentItem = new RecentItem([
					'id' => $itemId,
					'entityId' => $itemEntityId,
				]);

				if (!$recentItems->has($recentItem))
				{
					$recentItems->add($recentItem);
					$remainingItemsCount--;
				}
			}
		}

		$this->addTab($dialog);
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$searchProvider = Search\Result\Factory::createProvider($this->getEntityTypeId());
		$searchProvider->setLimit(CrmDynamics::LIMIT_SEARCH);
		$additionalFilter = $this->getAdditionalFilter();
		$searchProvider->setAdditionalFilter($additionalFilter);
		if (array_key_exists('=CATEGORY_ID', $additionalFilter))
		{
			$searchProvider->setAffectedCategories([(int)$additionalFilter['=CATEGORY_ID']]);
		}

		$result = $searchProvider->getSearchResult($searchQuery->getQuery());

		$searchQuery->setCacheable(false); // required for dynamicSearchMatchMode: 'all'

		$dialog->addItems($this->makeItemsByIds($result->getIds()));
	}

	protected function getEntityTypeName(): string
	{
		return CCrmOwnerType::ResolveName($this->getEntityTypeId());
	}

	/**
	 * Synthetic filter items for the task list "CRM element" filter (DTO-01):
	 * "Whole type" (ALL_{entityTypeId}) and "No CRM binding" (NONE). Disabled by default; enabled
	 * per provider through the dialog options of the filter field, never in the entity card.
	 *
	 * @param array|null $ids when given (getItems/getSelectedItems), only items whose id is in $ids
	 *     are returned; when null (fillDialog), all enabled synthetic items are returned.
	 */
	protected function makeSyntheticItems(?array $ids = null): array
	{
		$items = [];

		$allTypeItem = $this->makeAllTypeItem();
		if ($allTypeItem !== null && ($ids === null || in_array($allTypeItem->getId(), $ids, true)))
		{
			$items[] = $allTypeItem;
		}

		$unboundItem = $this->makeUnboundItem();
		if ($unboundItem !== null && ($ids === null || in_array($unboundItem->getId(), $ids, true)))
		{
			$items[] = $unboundItem;
		}

		return $items;
	}

	protected function makeAllTypeItem(): ?Item
	{
		if (!$this->allowAllTypeItem || !$this->userPermissions->entityType()->canReadItems($this->getEntityTypeId()))
		{
			return null;
		}

		return new Item([
			'id' => static::ALL_TYPE_ID_PREFIX . $this->getEntityTypeId(),
			'entityId' => $this->getItemEntityId(),
			'title' => Loc::getMessage(
				'CRM_ENTITY_SELECTOR_ALL_TYPE_ITEM',
				['#TYPE#' => CCrmOwnerType::GetCategoryCaption($this->getEntityTypeId())],
			),
			'tabs' => $this->getTabsNames(),
			'sort' => -2,
		]);
	}

	protected function makeUnboundItem(): ?Item
	{
		if (!$this->allowUnboundItem)
		{
			return null;
		}

		// "No CRM binding" is a cross-type item, not specific to this provider's entity, so it lives in
		// the recents tab rather than on the entity's own tab (e.g. Deals).
		return new Item([
			'id' => static::UNBOUND_ID,
			'entityId' => $this->getItemEntityId(),
			'title' => Loc::getMessage('CRM_ENTITY_SELECTOR_UNBOUND_ITEM'),
			'tabs' => ['recents'],
			'sort' => -1,
		]);
	}

	protected function makeItemsByIds(array $ids): array
	{
		$items = [];
		Collection::normalizeArrayValuesByInt($ids);
		if (empty($ids))
		{
			return $items;
		}

		$ids = $this->filterOutNonExistentEntryIds($ids);
		if (count($ids) > 1)
		{
			// Every item is cut by the pipeline of its record: the rules of the pipelines are read at once before them.
			(new LegacyRowConcealment())->readPipelines(
				$this->getEntityTypeId(),
				null,
				(int)Container::getInstance()->getContext()->getUserId(),
			);
		}

		//todo remove queries in cycle!
		foreach ($ids as $entryId)
		{
			$items[] = $this->makeItem($entryId);
		}

		return $items;
	}

	protected function filterOutNonExistentEntryIds(array $ids): array
	{
		return $this->fetchEntryIds([
			'@ID' => $ids,
		]);
	}

	protected function makeItem(int $entityId): ?Item
	{
		$canReadItem = $this->userPermissions->item()->canRead($this->getEntityTypeId(), $entityId);
		$entityInfo = $this->getEntityInfo($entityId, $canReadItem);
		$this->prepareItemAvatar($entityInfo);

		$itemOptions = [
			'id' => $entityId,
			'entityId' => $this->getItemEntityId(),
			'title' => $this->getEntityTitle($entityInfo),
			'subtitle' => $entityInfo['desc'],
			'link' => $entityInfo['url'],
			'linkTitle' => Loc::getMessage('CRM_COMMON_DETAIL'),
			'avatar' => $entityInfo['image'],
			'searchable' => true,
			'hidden' => $this->isHidden($entityId),
			'tabs' => $this->getTabsNames(),
			'customData' => [
				'id' => (string)$entityId,
				'entityInfo' => $entityInfo,
			],
		];

		if ($this->showEntityTypeNameInHeader)
		{
			$itemOptions['supertitle'] = (string)$entityInfo['typeNameTitle'];
			$itemOptions['title'] = $this->getEntityTitle($entityInfo);
			$itemOptions['subtitle'] = null;
		}

		return new Item($itemOptions);
	}

	protected function getEntityInfo(int $entityId, bool $canReadItem): array
	{
		return CCrmEntitySelectorHelper::PrepareEntityInfo(
			$this->getEntityTypeNameForMakeItemMethod(),
			$entityId,
			[
				'ENTITY_EDITOR_FORMAT' => true,
				'IS_HIDDEN' => !$canReadItem,
				'REQUIRE_REQUISITE_DATA' => true,
				'REQUIRE_MULTIFIELDS' => true,
				'NAME_TEMPLATE' => PersonNameFormatter::getFormat(),
				'REQUIRE_EDIT_REQUISITE_DATA' => $this->withRequisites,
				'LARGE_IMAGES' => true,
			]
		);
	}

	protected function getEntityTypeNameForMakeItemMethod(): string
	{
		return $this->getEntityTypeName();
	}

	protected function getItemEntityId(): string
	{
		return mb_strtolower($this->getEntityTypeName());
	}

	protected function getTabIcon(): ?string
	{
		return null;
	}

	protected function getAdditionalFilter(): array
	{
		return [];
	}

	protected function getCategoryId(): int
	{
		return 0;
	}

	/**
	 * @param string $context
	 * @return array
	 *
	 * Generates a list of the last found items.
	 * If the filters narrow down the list of potentially available elements too much
	 * (for example, selecting contacts linked to a deal),
	 * we recommend redefining this method in the successor class and filtering at the selection stage.
	 */
	protected function getRecentItemIds(string $context): array
	{
		$ids = [];

		$recentItems = Entity::getRecentlyUsedItems($context, $this->getItemEntityId(), [
			'EXPAND_ENTITY_TYPE_ID' => $this->getEntityTypeId(),
			'EXPAND_CATEGORY_ID' => $this->getCategoryId(),
		]);

		foreach ($recentItems as $item)
		{
			$ids[] = $item['ENTITY_ID'];
		}

		return $ids;
	}

	protected function getDefaultItemAvatar(): ?string
	{
		return null;
	}

	protected function prepareItemAvatar(array &$entityInfo): void
	{
		if (empty($entityInfo['image']))
		{
			$entityInfo['image'] = $this->getDefaultItemAvatar();
		}
	}

	protected function getTabsNames(): array
	{
		return [$this->getEntityTypeName()];
	}

	private function addTab(Dialog $dialog): void
	{
		if (!$this->showTab)
		{
			return;
		}

		$icon = $this->getTabIcon();
		if (!$icon)
		{
			return;
		}

		$tab = new Tab([
			'id' => $this->getEntityTypeName(),
			'title' => CCrmOwnerType::GetCategoryCaption($this->getEntityTypeId()),
			'stub' => true,
			'icon' => [
				'default' => $icon,
				'selected' => str_replace('ABB1B8', 'FFF', $icon),
			],
		]);

		$dialog->addTab($tab);
	}

	protected function getEntityTitle(array $entityInfo): string
	{
		return (string)($entityInfo['title'] ?? '');
	}

	protected function isHidden(int $entityId): bool
	{
		$canReadItem = $this->userPermissions->item()->canRead($this->getEntityTypeId(), $entityId);
		$isClosedItem = ComparerBase::isClosed(
			new ItemIdentifier($this->getEntityTypeId(), $entityId),
			false
		);
		$isHidden = !$canReadItem;

		if ($this->hideClosedItems)
		{
			$isHidden = $isHidden || $isClosedItem;
		}

		if (isset($this->ownerId))
		{
			$isHidden = $isHidden || $this->ownerId === $entityId;
		}

		return $isHidden;
	}

	protected function getNotLinkedFilter(): array
	{
		$filter = [];

		if ($this->notLinkedOnly && $this->sourceTypeId)
		{
			$linkedIds = EntityRelationTable::getList([
				'select' => ['DST_ENTITY_ID'],
				'filter' => [
					'=DST_ENTITY_TYPE_ID' => $this->getEntityTypeId(),
					'=SRC_ENTITY_TYPE_ID' => $this->sourceTypeId,
				],
			])->fetchCollection()->getDstEntityIdList();

			if (!empty($linkedIds))
			{
				$filter = ['!@ID' => $linkedIds];
			}
		}

		return $filter;
	}

	protected function getNotLinkedEntityIds(): array
	{
		$ids = [];

		$factory = Container::getInstance()->getFactory($this->getEntityTypeId());
		if ($factory)
		{
			$query = $factory->getDataClass()::query();
			$query->addSelect('ID')
				->addOrder('ID', 'DESC')
				->registerRuntimeField(
					new Reference(
						'ENTITY_RELATION_JOIN',
						EntityRelationTable::class,
						Join::on('this.ID', 'ref.DST_ENTITY_ID')
							->where('ref.DST_ENTITY_TYPE_ID', $this->getEntityTypeId())
							->where('ref.SRC_ENTITY_TYPE_ID', $this->sourceTypeId),
						['join_type' => Join::TYPE_LEFT]
					)
				)
				->whereNull('ENTITY_RELATION_JOIN.DST_ENTITY_TYPE_ID')
				->setLimit(Entity::ITEMS_LIMIT)
			;

			$ids = $query->exec()->fetchCollection()?->getIdList();
		}

		return $ids;
	}
}
