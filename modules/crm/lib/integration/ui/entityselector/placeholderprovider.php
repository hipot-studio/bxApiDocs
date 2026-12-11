<?php

namespace Bitrix\Crm\Integration\UI\EntitySelector;

use Bitrix\Crm\Category\ItemCategoryUserField;
use Bitrix\Crm\Integration\DocumentGenerator\DataProvider\CrmEntityDataProvider;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\DocumentGenerator\DataProvider;
use Bitrix\DocumentGenerator\DataProviderManager;
use Bitrix\DocumentGenerator\Document;
use Bitrix\DocumentGenerator\Template;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;
use CCrmOwnerType;

class PlaceholderProvider extends BaseProvider
{
	public const ENTITY_ID = 'placeholder';

	protected const ITEMS_VIEW_TYPE_LIST = 'list';
	protected const ITEMS_VIEW_TYPE_TREE = 'tree';
	protected const ITEM_ID_WHITE_LIST = [
		'BANK_DETAIL',
		'COMPANY',
		'CONTACT',
		'PRODUCTS_PRODUCT',
		'MY_COMPANY',
		'ASSIGNED',
		'REQUISITE',
	];
	protected const ITEM_ID_BLACK_LIST = [
		'OPENED',
		'COMMENTS',
		'REVENUE',
		'WEBFORM_ID',
		'ORIGINATOR_ID',
		'ORIGIN_ID',
		'ORIGIN_VERSION',
		'OBSERVER_IDS',
		'OBSERVERS',
		'OPPORTUNITY_ACCOUNT',
		'ORDER_BINDING',
		'SOURCE_ID',
		'SOURCE_BY',
		'SOURCE_DESCRIPTION',
		'UTM_SOURCE',
		'UTM_MEDIUM',
		'UTM_CAMPAIGN',
		'UTM_CONTENT',
		'UTM_TERM',
		'PRODUCT_ID',
		'QUOTE_ID',
		'BIRTHDAY_SORT',
		'IS_MANUAL_OPPORTUNITY',
		'IS_REPEATED_APPROACH',
		'IS_NEW',
		'MOVED_BY_ID',
		'HISTORY',
		'FULL_HISTORY',
		'EXPORT',
		'BINDINGS',
		'CURRENCY_ID',
		'XML_ID',
		'CLIENT_PHONE',
		'CLIENT_EMAIL',
		'REQUISITE.PRESET_ID',
		'REQUISITE.RQ_COMPANY_ID',
		'CRM_DEAL_RECURRING',
		'.ID', // TODO: temporary disable show ID field
		'LAST_ACTIVITY_BY',
		'LAST_ACTIVITY_TIME',
		'STAGE_ID',
		'CATEGORY_ID',
	];
	protected const INCLUDE_UF_ITEMS_TO_WHITE_LIST = true;

	private const NODE_CHILDREN_PAGE_SIZE = 100;
	private const USER_FIELD_PREFIX = 'UF_CRM';
	private const USER_FIELD_ITEM_NODE = 'ITEM';
	private const PRODUCTS_NODE = 'PRODUCTS';
	private const PRODUCT_RAW_PATH = 'PRODUCTS.PRODUCT';
	private const PRODUCT_BRANCH_ID = 'PRODUCTS_PRODUCT';
	private const LEAF_DIRECT = 'direct';
	private const LEAF_USER_FIELD_ITEM = 'userFieldItem';

	protected string $viewType;
	protected int $entityTypeId;
	protected ?int $categoryId;
	protected int $entityId;
	private array $entityCategoryDependentCache = [];
	private bool $isForReader = true;
	/**
	 * What isClosedToReader() asks with, by the generation of the settings, the type and the reader: the selector keeps
	 * its provider for the whole process.
	 *
	 * @var array<string, array{providerClassName: string, readerId: int, categoryIdsOfClients: array}|null>
	 */
	private array $closedToReaderContexts = [];

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->entityTypeId = (int)($options['entityTypeId'] ?? 0);
		$this->viewType = $options['viewType'] ?? static::ITEMS_VIEW_TYPE_TREE;
		$this->categoryId = isset($options['categoryId']) ? (int)$options['categoryId'] : null;
		$this->entityId = (int)($options['entityId'] ?? 0);
	}

	/**
	 * All the placeholders of the type, whoever serves the hit: the list a text is converted by between its codes and
	 * its captions, not the one offered to a user.
	 */
	public static function ofAllFields(array $options = []): static
	{
		$provider = new static($options);
		$provider->isForReader = false;

		return $provider;
	}

	public function isAvailable(): bool
	{
		if (!DocumentGeneratorManager::getInstance()->isEnabled())
		{
			return false;
		}

		return
			Container::getInstance()
			->getUserPermissions()
			->entityType()
			->canReadItems($this->entityTypeId)
		;
	}

	/**
	 * Adds the fields of the entity and the other branches collapsed: a branch loads its fields on expanding.
	 *
	 * @param Dialog $dialog
	 * @return void
	 */
	public function fillDialog(Dialog $dialog): void
	{
		if ($this->isServedByMakeItems())
		{
			$dialog->addRecentItems($this->makeItems());

			return;
		}

		$roots = $this->makeLoadedRoots($this->entityTypeId);
		$dialog->addRecentItems($roots);
		$this->addPreselectedLeaves($dialog, $this->entityTypeId, $roots);
		$this->enableDynamicSearch($dialog);
	}

	/**
	 * Returns the whole tree for empty $ids, otherwise only the fields with the requested codes.
	 *
	 * @param array $ids placeholder codes
	 * @return Item[]
	 */
	public function getItems(array $ids): array
	{
		if ($ids === [] || $this->isServedByMakeItems())
		{
			return $this->makeItems();
		}

		return $this->makeAddressedLeaves($this->entityTypeId, $ids);
	}

	/**
	 * Returns the fields with the requested codes.
	 *
	 * @param array $ids placeholder codes
	 * @return Item[]
	 */
	public function getSelectedItems(array $ids): array
	{
		return $this->getItems($ids);
	}

	/**
	 * Adds the fields of the expanded branch.
	 *
	 * @param Item $parentItem
	 * @param Dialog $dialog
	 * @return void
	 */
	public function getChildren(Item $parentItem, Dialog $dialog): void
	{
		if ($this->isServedByMakeItems() || $parentItem->getEntityId() !== static::ENTITY_ID)
		{
			return;
		}

		$dialog->addItems($this->makeBranchLeaves($this->entityTypeId, (string)$parentItem->getId()));
	}

	/**
	 * Adds every field of the tree that matches the query, the complete answer the client cache refines.
	 *
	 * @param SearchQuery $searchQuery
	 * @param Dialog $dialog
	 * @return void
	 */
	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		if ($this->isServedByMakeItems())
		{
			return;
		}

		$dialog->addItems($this->searchLeaves($this->entityTypeId, $searchQuery->getQueryWords()));
	}

	protected function makeItems(): array
	{
		if (!$this->isStreamingMode())
		{
			return $this->makeItemsFromTemplateFields();
		}

		if ($this->viewType === static::ITEMS_VIEW_TYPE_TREE)
		{
			return $this->makeStreamedTree($this->entityTypeId);
		}

		if ($this->viewType === static::ITEMS_VIEW_TYPE_LIST)
		{
			return $this->makeStreamedFlatList();
		}

		return [];
	}

	/**
	 * The fields are read by slices only when the installed documentgenerator has the streaming methods,
	 * otherwise every path gives the whole tree of getDefaultTemplateFields().
	 */
	protected function isStreamingMode(): bool
	{
		return DocumentGeneratorManager::getInstance()->isPlaceholderStreamingAvailable();
	}

	/**
	 * The search of the dialog finds fields of the branches that are not loaded yet.
	 */
	protected function enableDynamicSearch(Dialog $dialog): void
	{
		$dialog->getEntity(static::ENTITY_ID)?->setDynamicSearch(true);
	}

	private function makeItemsFromTemplateFields(): array
	{
		if (!DocumentGeneratorManager::getInstance()->isEnabled())
		{
			return [];
		}

		$providerClassName = DocumentGeneratorManager::getInstance()
			->getCrmOwnerTypeProvider($this->entityTypeId, false)
		;
		if ($providerClassName === null)
		{
			return [];
		}

		$placeholders = DataProviderManager::getInstance()->getDefaultTemplateFields(
			$providerClassName,
			[],
			[],
			false
		);

		$placeholders = $this->filterItems($placeholders);
		$placeholders = $this->filterUserFieldsByCategory($placeholders);
		$placeholders = $this->withoutClosedToReader($placeholders, $providerClassName);
		if ($this->viewType === static::ITEMS_VIEW_TYPE_LIST)
		{
			return $this->makeItemsAsFlatList($placeholders);
		}

		if ($this->viewType === static::ITEMS_VIEW_TYPE_TREE)
		{
			return $this->makeItemsAsTree($placeholders);
		}

		return [];
	}

	protected function filterItems(array $input): array
	{
		$duplicatingItems = [];

		// modify 'PRODUCTS.PRODUCT' key
		array_walk($input, static function (array &$row) use (&$duplicatingItems) {
			static $productProps = [];
			if (str_contains($row['VALUE'], 'PRODUCTS.PRODUCT'))
			{
				$row['VALUE'] = str_replace('PRODUCTS.PRODUCT', 'PRODUCTS_PRODUCT', $row['VALUE']);

				if (str_contains($row['VALUE'], 'PROPERTY_'))
				{
					if (in_array($row['TITLE'], $productProps, true))
					{
						$duplicatingItems[] = $row['VALUE'];
					}
					else
					{
						$productProps[] = $row['TITLE'];
					}

				}
			}
		});

		return array_filter(
			$input,
			static function(array $row) use ($duplicatingItems)
			{
				$value = $row['VALUE'] ?? '';
				$isImageType = isset($row['TYPE']) && $row['TYPE'] === 'IMAGE';
				$isStampType = isset($row['TYPE']) && $row['TYPE'] === 'STAMP';
				$isInBlackList = !empty(
					array_filter(
						static::ITEM_ID_BLACK_LIST,
						static fn(string $word) => str_ends_with($value, $word)
					)
				);
				if (
					$isImageType
					|| $isStampType
					|| $isInBlackList
					|| in_array($value, $duplicatingItems, true)
				)
				{
					return false;
				}

				$valueArr = array_slice(explode('.', $value), 2, -1);
				$val = implode('.', $valueArr);

				return
					empty($valueArr)												// entity placeholders
					|| in_array($val, static::ITEM_ID_WHITE_LIST)	// white list placeholders
					|| (static::isUserField($value) && static::INCLUDE_UF_ITEMS_TO_WHITE_LIST)
				;
			}
		);
	}

	/**
	 * Without the placeholders of the fields closed to the user by the visibility of fields: what he does not see
	 * is not substituted into his text, so it is not offered to him either.
	 */
	protected function withoutClosedToReader(array $input, string $providerClassName): array
	{
		$readerId = (int)Container::getInstance()->getContext()->getUserId();
		if (
			!$this->isForReader
			|| !is_subclass_of($providerClassName, CrmEntityDataProvider::class)
			|| !(new LegacyHistoryGuard())->mayCloseAnythingTo($readerId)
		)
		{
			return $input;
		}

		$categoryIdsOfClients = $this->categoryIdsOfClients();

		return array_filter(
			$input,
			fn (array $row): bool => !$providerClassName::isChainClosedToReader(
				array_slice(explode('.', (string)($row['VALUE'] ?? '')), 2),
				$readerId,
				$this->categoryId,
				$categoryIdsOfClients,
			),
		);
	}

	/**
	 * The categories of the clients of the record the text is composed for, when it is named: the fields of such
	 * a client are asked in its own category, the fields of a record not known in every one.
	 *
	 * @return array<string, int> the field of the provider that links to the client => its category
	 */
	private function categoryIdsOfClients(): array
	{
		$factory =
			$this->entityId > 0
			&& Container::getInstance()->getUserPermissions()->item()->canRead($this->entityTypeId, $this->entityId)
				? Container::getInstance()->getFactory($this->entityTypeId)
				: null
		;
		$item = $factory?->isClientEnabled() ? $factory->getItem($this->entityId) : null;
		if ($item === null)
		{
			return [];
		}

		$result = [];
		$clients = [
			'COMPANY' => [CCrmOwnerType::Company, (int)$item->getCompanyId()],
			'CONTACT' => [CCrmOwnerType::Contact, (int)$item->getContactId()],
		];
		foreach ($clients as $fieldName => [$clientTypeId, $clientId])
		{
			$client = $clientId > 0 ? Container::getInstance()->getFactory($clientTypeId)?->getItem($clientId) : null;
			if ($client !== null)
			{
				$result[$fieldName] = (int)$client->getCategoryId();
			}
		}

		return $result;
	}

	/**
	 * The streamed counterpart of withoutClosedToReader(): whether the placeholder of a field of the type is closed to
	 * the user. Nothing is asked for the list a text is converted by, for a provider of no record and for a reader
	 * nothing may be closed to; the answers for the fields come from the probes of the provider, once per hit.
	 */
	private function isClosedToReader(int $entityTypeId, string $value): bool
	{
		if (!$this->isForReader)
		{
			return false;
		}

		$readerId = (int)Container::getInstance()->getContext()->getUserId();
		$key = AvailabilityService::memoryGeneration() . '|' . $entityTypeId . '|' . $readerId;
		if (!array_key_exists($key, $this->closedToReaderContexts))
		{
			$this->closedToReaderContexts[$key] = $this->makeClosedToReaderContext($entityTypeId, $readerId);
		}
		$context = $this->closedToReaderContexts[$key];
		if ($context === null)
		{
			return false;
		}

		return $context['providerClassName']::isChainClosedToReader(
			array_slice(explode('.', $value), 2),
			$readerId,
			$this->categoryId,
			$context['categoryIdsOfClients'],
		);
	}

	/**
	 * @return array{providerClassName: string, readerId: int, categoryIdsOfClients: array<string, int>}|null
	 */
	private function makeClosedToReaderContext(int $entityTypeId, int $readerId): ?array
	{
		if (!(new LegacyHistoryGuard())->mayCloseAnythingTo($readerId))
		{
			return null;
		}

		$providerClassName = $this->getDataProviderClass($entityTypeId);
		if ($providerClassName === null || !is_subclass_of($providerClassName, CrmEntityDataProvider::class))
		{
			return null;
		}

		return [
			'providerClassName' => $providerClassName,
			'readerId' => $readerId,
			// The record the text is composed for is of the type of the provider.
			'categoryIdsOfClients' => $entityTypeId === $this->entityTypeId ? $this->categoryIdsOfClients() : [],
		];
	}

	protected static function isUserField(string $value): bool
	{
		// The user field name sits at segment index 2 (e.g. "this.SOURCE.UF_CRM_123"),
		// the same position extractUserFieldName() reads. The previous check dropped the
		// trailing segment and required a TITLE/ITEM.VALUE suffix, which silently excluded
		// scalar user fields (string/number/...) whose value carries no such suffix — they
		// leaked past category scoping in both the selector and the insert-time cut.
		$segments = explode('.', $value);

		return isset($segments[2]) && str_starts_with($segments[2], 'UF_CRM');
	}

	protected static function extractUserFieldName(string $value): string
	{
		return explode('.', $value)[2] ?? '';
	}

	protected function isEntityCategoryDependent(): bool
	{
		return $this->isUserFieldCategoryScoped($this->entityTypeId);
	}

	private function isUserFieldCategoryScoped(int $entityTypeId): bool
	{
		// Keyed by entity type because MultiplePlaceholderProvider reuses
		// one instance across several entity types in a single pass.
		$this->entityCategoryDependentCache[$entityTypeId] ??=
			(new ItemCategoryUserField($entityTypeId))->isCategoryDependent();

		return $this->entityCategoryDependentCache[$entityTypeId];
	}

	protected function isCategoryDependentField(string $value): bool
	{
		return static::isUserField($value) && $this->isEntityCategoryDependent();
	}

	/**
	 * Keep only the user fields visible in the current category.
	 *
	 * Opt-in: applies only when a category id is supplied and the entity type is
	 * category-governed (Contact/Company). Base fields and user fields of
	 * category-agnostic entity types pass through untouched. Only the user-field
	 * subset is run through the category filter so an empty mapping does not wipe
	 * the base fields.
	 */
	protected function filterUserFieldsByCategory(array $input): array
	{
		if ($this->categoryId === null)
		{
			return $input;
		}

		$categoryUserFields = new ItemCategoryUserField($this->entityTypeId);
		if (!$categoryUserFields->isCategoryDependent())
		{
			return $input;
		}

		$userFieldKeys = [];
		foreach ($input as $key => $row)
		{
			$value = $row['VALUE'] ?? $key;
			if (static::isUserField($value))
			{
				$userFieldKeys[$key] = static::extractUserFieldName($value);
			}
		}

		if (empty($userFieldKeys))
		{
			return $input;
		}

		$allowedUserFields = $categoryUserFields->filter($this->categoryId, array_flip($userFieldKeys));

		return array_filter(
			$input,
			static function (string $key) use ($userFieldKeys, $allowedUserFields): bool {
				if (!isset($userFieldKeys[$key]))
				{
					return true;
				}

				return isset($allowedUserFields[$userFieldKeys[$key]]);
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	protected function makeItemsAsTree(array $input): array
	{
		if (empty($input))
		{
			return [];
		}

		$rootBranches = $this->makeTreeRootItems($input);
		$groupedItems = $this->groupTreeItems($input);

		$result = [];
		foreach ($rootBranches as $id => $title)
		{
			$result[] = new Item([
				'id' => $id,
				'entityId' => static::ENTITY_ID,
				'title' => $title,
				'tabs' => 'recents',
				'searchable' => false,
				'children' => $this->makeItemChildren($groupedItems[$id] ?? $groupedItems, $id, $title),
			]);
		}

		return $result;
	}

	private function makeItemsAsFlatList(array $input): array
	{
		if (empty($input))
		{
			return [];
		}

		$result = [];
		foreach ($input as $placeholder => $row)
		{
			$result[] = new Item([
				'id' => $placeholder,
				'entityId' => static::ENTITY_ID,
				'title' => $row['TITLE'] ?? $placeholder,
				'customData' => [
					'value' =>  $row['VALUE'] ?? $placeholder,
					'entityTypeName' => static::ENTITY_ID,
					'isUf' => static::isUserField($row['VALUE'] ?? $placeholder),
					'categoryDependent' => $this->isCategoryDependentField($row['VALUE'] ?? $placeholder),
				],
			]);
		}

		return $result;
	}

	private function makeTreeRootItems(array $input): array
	{
		$result = [];

		foreach ($input as $row)
		{
			$valueArr = array_slice(explode('.', $row['VALUE'] ?? ''), 2, -1);
			$cnt = count($valueArr);
			if ($cnt === 0)
			{
				$result[CCrmOwnerType::ResolveName($this->entityTypeId)] = CCrmOwnerType::GetDescription($this->entityTypeId);
			}
			elseif (
				$cnt === 1
				|| (str_starts_with($valueArr[0], 'UF_CRM') && $valueArr[1] === 'ITEM')
			)
			{
				$result[$valueArr[0]] = $row['GROUP'][0];
			}
		}

		return $result;
	}

	private function groupTreeItems(array $input): array
	{
		foreach ($input as $placeholder => &$row)
		{
			$row['placeholder'] = $placeholder;
		}
		unset($row);

		$result = array_reduce($input, static function($carry, $item)
		{
			$uidParts = explode('.', $item['VALUE']);
			$lastUidPart = array_pop($uidParts);

			$currentArray = &$carry;
			foreach ($uidParts as $uidPart)
			{
				if (!isset($currentArray[$uidPart]))
				{
					$currentArray[$uidPart] = [];
				}
				$currentArray = &$currentArray[$uidPart];
			}

			$currentArray[$lastUidPart] = $item;

			return $carry;
		}, []);

		return $result[Document::THIS_PLACEHOLDER][Template::MAIN_PROVIDER_PLACEHOLDER] ?? [];
	}

	private function makeItemChildren(array $input, string $parentId, string $parentTitle): array
	{
		if (empty($input))
		{
			return [];
		}

		if (array_key_exists('ITEM', $input) && str_starts_with($parentId, 'UF_CRM'))
		{
			$input = $input['ITEM'];
		}

		$childrenItems = [];

		$leaves = array_filter(
			$input,
			static function(array $row): bool {
				return array_key_exists('TITLE', $row)
					&& array_key_exists('VALUE', $row)
					&& array_key_exists('GROUP', $row)
				;
			}
		);
		if (!empty($leaves))
		{
			foreach ($leaves as $placeholder => $leave)
			{
				if (str_ends_with($leave['VALUE'], $leave['TITLE']))
				{
					continue; // skip not localized items
				}

				$childrenItems[] = [
					'id' => $leave['placeholder'],
					'entityId' => $parentId,
					'supertitle' => $parentTitle,
					'title' => $leave['TITLE'] ,
					'customData' => [
						'value' => $leave['VALUE'] ?? $placeholder,
						'entityTypeName' => $parentId,
						'isUf' => static::isUserField($leave['VALUE'] ?? $placeholder),
						'categoryDependent' => $this->isCategoryDependentField($leave['VALUE'] ?? $placeholder),
						'fieldName' => str_replace(
							Document::THIS_PLACEHOLDER . '.' . Template::MAIN_PROVIDER_PLACEHOLDER . $parentId,
							'',
							$leave['VALUE']
						),
						'text' => $parentTitle . ': ' . $leave['TITLE'],
					],
				];
			}
		}

		return $childrenItems;
	}

	/**
	 * The compatibility mode, the list view and a subclass building its items in makeItems() keep the whole-tree
	 * contract: load and getItems() give everything makeItems() builds, getChildren() and doSearch() add nothing.
	 */
	private function isServedByMakeItems(): bool
	{
		return
			!$this->isStreamingMode()
			|| $this->viewType !== static::ITEMS_VIEW_TYPE_TREE
			|| (new \ReflectionMethod($this, 'makeItems'))->getDeclaringClass()->getName() !== self::class
		;
	}

	protected function getDataProviderClass(int $entityTypeId): ?string
	{
		if (!DocumentGeneratorManager::getInstance()->isEnabled())
		{
			return null;
		}

		return DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvider($entityTypeId, false);
	}

	/**
	 * @return Item[] the root branches with all their fields, customData.text included
	 */
	protected function makeStreamedTree(int $entityTypeId): array
	{
		$tree = $this->streamTree($entityTypeId);

		$result = [];
		foreach ($tree['roots'] as $branchId => $title)
		{
			$leaves = array_values($tree['leaves'][$branchId] ?? []);
			$result[] = $this->makeBranchItem((string)$branchId, $title, $leaves);
		}

		return $result;
	}

	/**
	 * @return Item[] the entity root with its fields first, then the other branches collapsed
	 */
	protected function makeLoadedRoots(int $entityTypeId): array
	{
		$slice = $this->readWithNodesOrStream(
			fn(): array => $this->readLoadedSliceFromNodes($entityTypeId),
			fn(): array => $this->streamTree($entityTypeId),
		);
		$entityRootId = CCrmOwnerType::ResolveName($entityTypeId);

		$result = [];
		foreach ($slice['roots'] as $branchId => $title)
		{
			$leaves = $branchId === $entityRootId ? array_values($slice['leaves'][$branchId] ?? []) : [];
			$result[] = $this->makeBranchItem((string)$branchId, $title, $leaves === [] ? null : $leaves);
		}

		return $result;
	}

	/**
	 * @return Item[] the fields of one root branch
	 */
	protected function makeBranchLeaves(int $entityTypeId, string $branchId): array
	{
		return $this->makeLeafItems($this->readBranchLeaves($entityTypeId, $branchId));
	}

	/**
	 * @return array<string, array> code => leaf options of the fields of one root branch
	 */
	protected function readBranchLeaves(int $entityTypeId, string $branchId): array
	{
		return $this->readWithNodesOrStream(
			fn(): array => $this->readBranchFromNodes($entityTypeId, $branchId),
			fn(): array => $this->streamTree($entityTypeId)['leaves'][$branchId] ?? [],
		);
	}

	/**
	 * The fields of one root branch that match the query as in searchLeaves().
	 *
	 * @param string[] $words
	 * @return Item[]
	 */
	protected function searchBranchLeaves(int $entityTypeId, string $branchId, array $words): array
	{
		if ($words === [])
		{
			return [];
		}

		$isLeafWanted = $this->makeSearchMatcher($words);
		$leaves = array_filter(
			$this->readBranchLeaves($entityTypeId, $branchId),
			static fn(array $leaf): bool => $isLeafWanted($leaf, (string)$leaf['supertitle']),
		);

		return $this->makeLeafItems($leaves);
	}

	/**
	 * Every word is a case-insensitive substring of "branch title + field title". The answer is complete,
	 * a superset of what the client filter shows, also for the refinements the client cache serves.
	 *
	 * @param string[] $words
	 * @return Item[]
	 */
	protected function searchLeaves(int $entityTypeId, array $words): array
	{
		if ($words === [])
		{
			return [];
		}

		$tree = $this->streamTree($entityTypeId, $this->makeSearchMatcher($words));

		$result = [];
		foreach ($tree['leaves'] as $leaves)
		{
			array_push($result, ...$this->makeLeafItems($leaves));
		}

		return $result;
	}

	/**
	 * Resolves the requested codes by their first raw occurrence without reading the rest of the tree.
	 *
	 * @param array $ids placeholder codes
	 * @return Item[]
	 */
	protected function makeAddressedLeaves(int $entityTypeId, array $ids): array
	{
		$codes = $this->filterPlaceholderCodes($ids);
		$source = $codes === [] ? null : $this->getSourceDataProvider($entityTypeId);
		if ($source === null)
		{
			return [];
		}

		$leaves = $this->readWithNodesOrStream(
			fn(): array => $this->readAddressedLeaves($entityTypeId, $source, $codes),
			fn(): array => $this->pickStreamedLeaves($entityTypeId, $codes),
		);

		return $this->makeLeafItems($leaves);
	}

	/**
	 * Shows the preselected fields of the collapsed branches as tags without expanding the branches.
	 *
	 * @param Item[] $roots the loaded root branches
	 */
	protected function addPreselectedLeaves(Dialog $dialog, int $entityTypeId, array $roots): void
	{
		$branchIds = [];
		foreach ($roots as $root)
		{
			$branchIds[strtolower((string)$root->getId())] = true;
		}

		$codes = [];
		$preselectedItems = $dialog->getPreselectedCollection();
		foreach ($preselectedItems->getAll() as $preselectedItem)
		{
			if (!$preselectedItem->isLoaded() && isset($branchIds[$preselectedItem->getEntityId()]))
			{
				$codes[] = $preselectedItem->getId();
			}
		}

		if ($codes === [])
		{
			return;
		}

		foreach ($this->makeAddressedLeaves($entityTypeId, $codes) as $leaf)
		{
			if ($preselectedItems->getByItem($leaf) !== null)
			{
				$dialog->addItem($leaf);
			}
		}
	}

	/**
	 * @param array[]|null $children null for a collapsed branch that loads its fields on expanding
	 */
	protected function makeBranchItem(string $branchId, string $title, ?array $children = null): Item
	{
		$options = [
			'id' => $branchId,
			'entityId' => static::ENTITY_ID,
			'title' => $title,
			'tabs' => 'recents',
			'searchable' => false,
		];
		if ($children === null)
		{
			$options['nodeOptions'] = ['dynamic' => true];
		}
		else
		{
			$options['children'] = $children;
		}

		return new Item($options);
	}

	/**
	 * One pass over the raw fields: the first raw occurrence of a code (source before document) is its only
	 * candidate, and the master filters decide on that candidate alone. Only the answer is kept in memory.
	 *
	 * @param callable(array, string): bool|null $isLeafWanted gets a leaf candidate and its branch title
	 * @return array{roots: array<string, string>, leaves: array<string, array<string, array>>}
	 *    root branch id => title in the tree order, root branch id => code => leaf options
	 */
	protected function streamTree(int $entityTypeId, ?callable $isLeafWanted = null): array
	{
		$result = ['roots' => [], 'leaves' => []];
		$providerClass = $this->getDataProviderClass($entityTypeId);
		if ($providerClass === null)
		{
			return $result;
		}

		$entityRootId = CCrmOwnerType::ResolveName($entityTypeId);
		$entityRootTitle = (string)CCrmOwnerType::GetDescription($entityTypeId);
		$branches = [];
		$candidates = [];
		$usesStandardUserFieldCheck =
			(new \ReflectionMethod($this, 'isUserField'))->getDeclaringClass()->getName() === self::class
		;
		$lastParentPath = null;
		$lastPlace = null;
		$fields = DataProviderManager::getInstance()->iterateDefaultTemplateFields($providerClass, [], false);
		foreach ($fields as $code => $field)
		{
			if ($this->isHiddenType($field))
			{
				continue;
			}

			$value = $this->normalizeValue((string)($field['VALUE'] ?? ''));
			$parentPath = $usesStandardUserFieldCheck && substr_count($value, '.') >= 3
				? substr($value, 0, strrpos($value, '.'))
				: null
			;
			if ($parentPath !== null && $parentPath === $lastParentPath)
			{
				$place = $lastPlace;
			}
			else
			{
				$place = $this->locateValue($entityRootId, $value, $usesStandardUserFieldCheck);
				$lastParentPath = $parentPath;
				$lastPlace = $place;
			}
			if ($place === null)
			{
				continue;
			}

			$branchId = $place['branchId'];
			$isLeaf = $place['leaf'] !== null && $this->isSourceValue($value) && $this->isLocalized($field, $value);
			// Most raw fields of a wide catalog only confirm a branch that is already known.
			if (!$isLeaf && $this->isBranchKnown($branches[$branchId] ?? null, $place))
			{
				continue;
			}
			if ($this->isDeniedValue($value) || $this->isClosedToReader($entityTypeId, $value))
			{
				continue;
			}

			$branchTitle = $branchId === $entityRootId ? $entityRootTitle : (string)($field['GROUP'][0] ?? '');
			$branches[$branchId] = $this->markBranch($branches[$branchId] ?? null, $place, $branchTitle);
			if (!$isLeaf)
			{
				continue;
			}

			$leaf = $place + ['code' => (string)$code, 'value' => $value, 'title' => (string)$field['TITLE']];
			if ($isLeafWanted === null || $isLeafWanted($leaf, $branchTitle))
			{
				$candidates[] = $leaf;
			}
		}

		$userFields = array_column($candidates, 'userField');
		foreach ($branches as $branch)
		{
			array_push($userFields, ...array_keys($branch['userFields']));
		}
		$visibleUserFields = $this->getVisibleUserFields($entityTypeId, $userFields);

		foreach ($branches as $branchId => $branch)
		{
			if ($branch['hasPlainFields'] || array_intersect_key($branch['userFields'], $visibleUserFields) !== [])
			{
				$result['roots'][$branchId] = $branch['title'];
			}
		}

		foreach ($candidates as $leaf)
		{
			$branchId = $leaf['branchId'];
			if (
				isset($result['roots'][$branchId])
				&& $this->isUserFieldVisible($leaf, $visibleUserFields)
				&& $this->isLeafOfBranchLevel($leaf, $branches[$branchId]['hasUserFieldItem'])
			)
			{
				$result['leaves'][$branchId][$leaf['code']] = $this->makeLeafOptions(
					$entityTypeId,
					$leaf,
					$result['roots'][$branchId]
				);
			}
		}

		return $result;
	}

	private function isBranchKnown(?array $branch, array $place): bool
	{
		if ($branch === null)
		{
			return false;
		}

		$isFieldKindKnown =
			$place['userField'] === null
				? $branch['hasPlainFields']
				: isset($branch['userFields'][$place['userField']])
		;

		return $isFieldKindKnown && (!$place['isUserFieldItem'] || $branch['hasUserFieldItem']);
	}

	private function markBranch(?array $branch, array $place, string $title): array
	{
		$branch ??= [
			'hasPlainFields' => false,
			'userFields' => [],
			'hasUserFieldItem' => false,
		];
		$branch['title'] = $title;
		if ($place['userField'] === null)
		{
			$branch['hasPlainFields'] = true;
		}
		else
		{
			$branch['userFields'][$place['userField']] = true;
		}
		$branch['hasUserFieldItem'] = $branch['hasUserFieldItem'] || $place['isUserFieldItem'];

		return $branch;
	}

	/**
	 * A user field branch shows the fields of its ITEM node once it has one, its own fields otherwise.
	 */
	private function isLeafOfBranchLevel(array $leaf, bool $hasUserFieldItem): bool
	{
		if (!str_starts_with($leaf['branchId'], self::USER_FIELD_PREFIX))
		{
			return true;
		}

		return ($leaf['leaf'] === self::LEAF_USER_FIELD_ITEM) === $hasUserFieldItem;
	}

	private function pickStreamedLeaves(int $entityTypeId, array $codes): array
	{
		$wanted = array_fill_keys($codes, true);
		$tree = $this->streamTree(
			$entityTypeId,
			static fn(array $leaf): bool => isset($wanted[$leaf['code']]),
		);

		$result = [];
		foreach ($tree['leaves'] as $leaves)
		{
			$result += $leaves;
		}

		return $result;
	}

	/**
	 * DocumentGenerator children API refuses a node whose field descriptors it cannot fingerprint
	 * (closures, objects): the slice of such a provider is read from the raw field stream instead.
	 */
	private function readWithNodesOrStream(callable $readFromNodes, callable $readFromStream): array
	{
		try
		{
			return $readFromNodes();
		}
		catch (\InvalidArgumentException)
		{
			return $readFromStream();
		}
	}

	/**
	 * @return array{roots: array<string, string>, leaves: array<string, array<string, array>>}
	 *    every root branch and the fields of the entity root
	 */
	private function readLoadedSliceFromNodes(int $entityTypeId): array
	{
		$source = $this->getSourceDataProvider($entityTypeId);
		if ($source === null)
		{
			return $this->streamTree($entityTypeId);
		}

		$entityRootId = CCrmOwnerType::ResolveName($entityTypeId);
		$entityRootTitle = (string)CCrmOwnerType::GetDescription($entityTypeId);
		$listings = [];
		$entitySlice = $this->readNodeSlice($entityTypeId, $source, '', $entityRootId, $entityRootTitle, $listings);

		// The fields of the document keep the entity root in the tree even without fields of its own.
		$roots = [$entityRootId => $entityRootTitle];

		$userFieldBranches = [];
		foreach ($this->listNodeChildren($source, '', $listings) as $field)
		{
			$branch = $field['HAS_CHILDREN'] ? $this->findNodeBranch($field) : null;
			if ($branch === null)
			{
				continue;
			}

			// A user field node always has fields of its own (an array provider) or of a linked entity.
			if ($branch['userField'] !== null)
			{
				$userFieldBranches[] = $branch['id'];
				$roots[$branch['id']] = $branch['title'];

				continue;
			}

			$slice = $this->readNodeSlice(
				$entityTypeId,
				$source,
				$branch['path'],
				$branch['id'],
				$branch['title'],
				$listings
			);
			if ($slice['hasFields'])
			{
				$roots[$branch['id']] = $branch['title'];
			}
		}

		$visibleUserFields = $this->getVisibleUserFields($entityTypeId, $userFieldBranches);
		foreach ($userFieldBranches as $branchId)
		{
			if (!isset($visibleUserFields[$branchId]))
			{
				unset($roots[$branchId]);
			}
		}

		return ['roots' => $roots, 'leaves' => [$entityRootId => $entitySlice['leaves']]];
	}

	/**
	 * @return array<string, array> code => leaf options
	 */
	private function readBranchFromNodes(int $entityTypeId, string $branchId): array
	{
		$source = $this->getSourceDataProvider($entityTypeId);
		if ($source === null)
		{
			return [];
		}

		$listings = [];
		$entityRootId = CCrmOwnerType::ResolveName($entityTypeId);
		if ($branchId === $entityRootId)
		{
			$title = (string)CCrmOwnerType::GetDescription($entityTypeId);

			return $this->readNodeSlice($entityTypeId, $source, '', $entityRootId, $title, $listings)['leaves'];
		}

		foreach ($this->listNodeChildren($source, '', $listings) as $field)
		{
			$branch = $field['HAS_CHILDREN'] ? $this->findNodeBranch($field) : null;
			if ($branch === null || $branch['id'] !== $branchId)
			{
				continue;
			}

			if ($branch['userField'] !== null)
			{
				$itemSlice = $this->readUserFieldItemSlice($entityTypeId, $source, $branch, $listings);
				if ($itemSlice !== null)
				{
					return $itemSlice['leaves'];
				}
			}

			return $this->readNodeSlice(
				$entityTypeId,
				$source,
				$branch['path'],
				$branchId,
				$branch['title'],
				$listings
			)['leaves'];
		}

		return [];
	}

	/**
	 * @return array{hasFields: bool, leaves: array<string, array>}|null null when the fields of the user field
	 *    node itself are shown instead
	 */
	private function readUserFieldItemSlice(
		int $entityTypeId,
		DataProvider $source,
		array $branch,
		array &$listings
	): ?array
	{
		$hasItemNode = false;
		foreach ($this->listNodeChildren($source, $branch['path'], $listings) as $child)
		{
			if ($child['HAS_CHILDREN'] && $child['NAME'] === self::USER_FIELD_ITEM_NODE)
			{
				$hasItemNode = true;

				break;
			}
		}
		if (!$hasItemNode)
		{
			return null;
		}

		$slice = $this->readNodeSlice(
			$entityTypeId,
			$source,
			$branch['path'] . '.' . self::USER_FIELD_ITEM_NODE,
			$branch['id'],
			$branch['title'],
			$listings
		);

		return $slice['hasFields'] ? $slice : null;
	}

	/**
	 * Reads the fields one level below $path as the leaves of $branchId.
	 *
	 * @return array{hasFields: bool, leaves: array<string, array>} hasFields: a field passes the filters,
	 *    even one not shown for the lack of a localized title
	 */
	private function readNodeSlice(
		int $entityTypeId,
		DataProvider $source,
		string $path,
		string $branchId,
		string $branchTitle,
		array &$listings
	): array
	{
		$entityRootId = CCrmOwnerType::ResolveName($entityTypeId);
		$candidates = [];
		foreach ($this->listNodeChildren($source, $path, $listings) as $field)
		{
			if ($field['HAS_CHILDREN'] || $this->isHiddenType($field))
			{
				continue;
			}

			$value = $this->normalizeValue($this->makeSourceValue((string)$field['VALUE']));
			$place = $this->locateValue($entityRootId, $value);
			if (
				$place === null
				|| $place['leaf'] === null
				|| $place['branchId'] !== $branchId
				|| $this->isDeniedValue($value)
				|| $this->isClosedToReader($entityTypeId, $value)
			)
			{
				continue;
			}

			$candidates[] = $place + [
				'code' => (string)$field['PLACEHOLDER'],
				'rawPath' => (string)$field['VALUE'],
				'value' => $value,
				'title' => $this->isLocalized($field, $value) ? (string)$field['TITLE'] : null,
			];
		}

		$result = ['hasFields' => false, 'leaves' => []];
		if ($candidates === [])
		{
			return $result;
		}

		$firstPaths = $this->findFirstOccurrences($source, array_column($candidates, 'code'), $listings);
		$visibleUserFields = $this->getVisibleUserFields($entityTypeId, array_column($candidates, 'userField'));
		foreach ($candidates as $leaf)
		{
			if (
				($firstPaths[$leaf['code']] ?? null) !== $leaf['rawPath']
				|| !$this->isUserFieldVisible($leaf, $visibleUserFields)
			)
			{
				continue;
			}

			$result['hasFields'] = true;
			if ($leaf['title'] !== null)
			{
				$result['leaves'][$leaf['code']] = $this->makeLeafOptions($entityTypeId, $leaf, $branchTitle);
			}
		}

		return $result;
	}

	/**
	 * @return array<string, array> code => leaf options
	 */
	private function readAddressedLeaves(int $entityTypeId, DataProvider $source, array $codes): array
	{
		$entityRootId = CCrmOwnerType::ResolveName($entityTypeId);
		$entityRootTitle = (string)CCrmOwnerType::GetDescription($entityTypeId);
		$candidates = [];
		foreach (DataProviderManager::getInstance()->resolveProviderPlaceholders($source, $codes) as $code => $field)
		{
			$value = $this->normalizeValue($this->makeSourceValue((string)$field['VALUE']));
			$place = $this->locateValue($entityRootId, $value);
			if (
				$place === null
				|| $place['leaf'] === null
				|| $this->isHiddenType($field)
				|| $this->isDeniedValue($value)
				|| $this->isClosedToReader($entityTypeId, $value)
				|| !$this->isLocalized($field, $value)
			)
			{
				continue;
			}

			$candidates[] = $place + [
				'code' => (string)$code,
				'value' => $value,
				'title' => (string)$field['TITLE'],
				'branchTitle' => $place['branchId'] === $entityRootId
					? $entityRootTitle
					: (string)($field['GROUP'][0] ?? '')
				,
			];
		}

		$listings = [];
		$userFieldItemNodes = [];
		$visibleUserFields = $this->getVisibleUserFields($entityTypeId, array_column($candidates, 'userField'));
		$result = [];
		foreach ($candidates as $leaf)
		{
			$branchId = $leaf['branchId'];
			if (!$this->isUserFieldVisible($leaf, $visibleUserFields))
			{
				continue;
			}

			if (str_starts_with($branchId, self::USER_FIELD_PREFIX))
			{
				$userFieldItemNodes[$branchId] ??= $this->readUserFieldItemSlice(
					$entityTypeId,
					$source,
					['id' => $branchId, 'path' => $branchId, 'title' => $leaf['branchTitle']],
					$listings
				) !== null;
				if (!$this->isLeafOfBranchLevel($leaf, $userFieldItemNodes[$branchId]))
				{
					continue;
				}
			}

			$result[$leaf['code']] = $this->makeLeafOptions($entityTypeId, $leaf, $leaf['branchTitle']);
		}

		return $result;
	}

	/**
	 * Finds where each code occurs first in the raw order of the source fields. Only the nodes whose code
	 * starts a pending code are opened: the code of a field joins the codes of its path segments.
	 *
	 * @param string[] $codes
	 * @return array<string, string> code => raw path of its first occurrence, without the codes the source lacks
	 */
	private function findFirstOccurrences(DataProvider $source, array $codes, array &$listings): array
	{
		$pending = array_fill_keys($codes, true);
		$found = [];
		$stack = [[$this->listNodeChildren($source, '', $listings), 0]];
		while ($stack !== [] && $pending !== [])
		{
			[$children, $position] = array_pop($stack);
			$child = $children[$position] ?? null;
			if ($child === null)
			{
				continue;
			}

			$stack[] = [$children, $position + 1];
			$code = (string)$child['PLACEHOLDER'];
			if (!$child['HAS_CHILDREN'])
			{
				if (isset($pending[$code]))
				{
					$found[$code] = (string)$child['VALUE'];
					unset($pending[$code]);
				}
			}
			elseif ($this->isPrefixOfPendingCode($code, $pending))
			{
				$stack[] = [$this->listNodeChildren($source, (string)$child['VALUE'], $listings), 0];
			}
		}

		return $found;
	}

	private function isPrefixOfPendingCode(string $prefix, array $pending): bool
	{
		foreach ($pending as $code => $_)
		{
			$code = (string)$code;
			if (strlen($code) > strlen($prefix) && str_starts_with($code, $prefix))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array $listings node children already read in the current operation, by node
	 * @return array[] the children of the node at $path in the raw field order
	 */
	private function listNodeChildren(DataProvider $root, string $path, array &$listings): array
	{
		$key = spl_object_id($root) . '|' . $path;
		if (isset($listings[$key]))
		{
			return $listings[$key];
		}

		$manager = DataProviderManager::getInstance();
		$children = [];
		$cursor = null;
		do
		{
			$page = $manager->getProviderNodeChildren($root, $path, $cursor, self::NODE_CHILDREN_PAGE_SIZE);
			array_push($children, ...$page['items']);
			$cursor = $page['nextCursor'];
		}
		while ($page['hasMore']);

		$listings[$key] = $children;

		return $children;
	}

	/**
	 * @return array{id: string, path: string, title: string, userField: ?string}|null the branch a root node opens
	 */
	private function findNodeBranch(array $field): ?array
	{
		$name = (string)$field['NAME'];
		$branch = [
			'id' => $name,
			'path' => $name,
			'title' => $this->getGroupTitle($field),
			'userField' => null,
		];

		if ($name === self::PRODUCTS_NODE && in_array(self::PRODUCT_BRANCH_ID, static::ITEM_ID_WHITE_LIST, true))
		{
			return ['id' => self::PRODUCT_BRANCH_ID, 'path' => self::PRODUCT_RAW_PATH] + $branch;
		}

		if (in_array($name, static::ITEM_ID_WHITE_LIST, true))
		{
			return $branch;
		}

		if (static::INCLUDE_UF_ITEMS_TO_WHITE_LIST && str_starts_with($name, self::USER_FIELD_PREFIX))
		{
			return ['userField' => $name] + $branch;
		}

		return null;
	}

	/**
	 * The title a field gives to the group of the fields below it, as DocumentGenerator forms GROUP.
	 */
	private function getGroupTitle(array $field): string
	{
		if (!empty($field['TITLE']))
		{
			return (string)$field['TITLE'];
		}

		return DataProviderManager::getInstance()->valueToPlaceholder((string)$field['NAME']);
	}

	/**
	 * Where the master tree puts a field that passed the allow list: its root branch and, for a field
	 * shown in the branch, the kind of the leaf.
	 *
	 * @return array{branchId: string, leaf: ?string, userField: ?string, isUserFieldItem: bool}|null
	 *    null for a field out of the allow list or below the levels of the tree
	 */
	private function locateValue(string $entityRootId, string $value, bool $usesStandardUserFieldCheck = false): ?array
	{
		$segments = explode('.', $value);
		$branchPath = array_slice($segments, 2, -1);
		$isUserField = $usesStandardUserFieldCheck
			? isset($segments[2]) && str_starts_with($segments[2], self::USER_FIELD_PREFIX)
			: static::isUserField($value)
		;
		$userField = $isUserField ? $segments[2] : null;
		if (!$this->isAllowedBranchPath($branchPath, $isUserField))
		{
			return null;
		}

		$place = [
			'branchId' => $entityRootId,
			'leaf' => self::LEAF_DIRECT,
			'userField' => $userField,
			'isUserFieldItem' => false,
		];
		if ($branchPath === [])
		{
			return $place;
		}

		$place['branchId'] = $branchPath[0];
		if (count($branchPath) === 1)
		{
			return $place;
		}

		if (str_starts_with($branchPath[0], self::USER_FIELD_PREFIX) && $branchPath[1] === self::USER_FIELD_ITEM_NODE)
		{
			$place['leaf'] = count($branchPath) === 2 ? self::LEAF_USER_FIELD_ITEM : null;
			$place['isUserFieldItem'] = true;

			return $place;
		}

		return null;
	}

	private function isAllowedBranchPath(array $branchPath, bool $isUserField): bool
	{
		return
			$branchPath === []
			|| in_array(implode('.', $branchPath), static::ITEM_ID_WHITE_LIST, true)
			|| ($isUserField && static::INCLUDE_UF_ITEMS_TO_WHITE_LIST)
		;
	}

	private function isHiddenType(array $field): bool
	{
		$type = $field['TYPE'] ?? null;

		return $type === 'IMAGE' || $type === 'STAMP';
	}

	private function isDeniedValue(string $value): bool
	{
		foreach (static::ITEM_ID_BLACK_LIST as $word)
		{
			if (str_ends_with($value, $word))
			{
				return true;
			}
		}

		return false;
	}

	private function isLocalized(array $field, string $value): bool
	{
		return array_key_exists('TITLE', $field) && !str_ends_with($value, (string)$field['TITLE']);
	}

	private function isUserFieldVisible(array $leaf, array $visibleUserFields): bool
	{
		return $leaf['userField'] === null || isset($visibleUserFields[$leaf['userField']]);
	}

	private function normalizeValue(string $value): string
	{
		return str_replace(self::PRODUCT_RAW_PATH, self::PRODUCT_BRANCH_ID, $value);
	}

	private function makeSourceValue(string $rawPath): string
	{
		return Document::THIS_PLACEHOLDER . '.' . Template::MAIN_PROVIDER_PLACEHOLDER . '.' . $rawPath;
	}

	private function isSourceValue(string $value): bool
	{
		return str_starts_with($value, $this->makeSourceValue(''));
	}

	private function getSourceDataProvider(int $entityTypeId): ?DataProvider
	{
		$providerClass = $this->getDataProviderClass($entityTypeId);
		if ($providerClass === null)
		{
			return null;
		}

		return DataProviderManager::getInstance()->getDataProvider($providerClass, ' ') ?: null;
	}

	/**
	 * @return string[] the ids that can be placeholder codes, DocumentGenerator rejects any other request
	 */
	private function filterPlaceholderCodes(array $ids): array
	{
		$codes = [];
		foreach ($ids as $id)
		{
			if ((is_string($id) || is_int($id)) && preg_match('/^[^.\s_{}]+$/u', (string)$id) === 1)
			{
				$codes[(string)$id] = true;
			}
		}

		return array_map('strval', array_keys($codes));
	}

	/**
	 * @param array<?string> $userFields
	 * @return array<string, true> the user fields shown in the current category
	 */
	private function getVisibleUserFields(int $entityTypeId, array $userFields): array
	{
		$fields = array_fill_keys(array_filter($userFields, 'is_string'), true);
		if ($fields === [] || $this->categoryId === null || !$this->isUserFieldCategoryScoped($entityTypeId))
		{
			return $fields;
		}

		return (new ItemCategoryUserField($entityTypeId))->filter($this->categoryId, $fields);
	}

	private function makeLeafOptions(int $entityTypeId, array $leaf, string $branchTitle): array
	{
		$branchId = $leaf['branchId'];
		$isUserField = $leaf['userField'] !== null;

		return [
			'id' => $leaf['code'],
			'entityId' => $branchId,
			'supertitle' => $branchTitle,
			'title' => $leaf['title'],
			'customData' => [
				'value' => $leaf['value'],
				'entityTypeName' => $branchId,
				'isUf' => $isUserField,
				'categoryDependent' => $isUserField && $this->isUserFieldCategoryScoped($entityTypeId),
				'fieldName' => str_replace(
					Document::THIS_PLACEHOLDER . '.' . Template::MAIN_PROVIDER_PLACEHOLDER . $branchId,
					'',
					$leaf['value']
				),
				'text' => $branchTitle . ': ' . $leaf['title'],
			],
		];
	}

	/**
	 * @return Item[]
	 */
	private function makeLeafItems(array $leaves): array
	{
		$result = [];
		foreach ($leaves as $options)
		{
			$result[] = new Item($options);
		}

		return $result;
	}

	/**
	 * @param string[] $words
	 * @return callable(array, string): bool
	 */
	private function makeSearchMatcher(array $words): callable
	{
		$needles = [];
		foreach ($words as $word)
		{
			$needle = self::foldSearchText((string)$word);
			// The client collator may take such a word for other letters: it matches every field.
			if (self::isFoldedTextComparable($needle))
			{
				$needles[] = $needle;
			}
		}
		$needles = array_unique($needles);

		return static function (array $leaf, string $branchTitle) use ($needles): bool {
			$haystack = self::foldSearchText($branchTitle . ' ' . $leaf['title']);
			if (!self::isFoldedTextComparable($haystack))
			{
				return true;
			}

			foreach ($needles as $needle)
			{
				if (!str_contains($haystack, $needle))
				{
					return false;
				}
			}

			return true;
		};
	}

	private static function foldSearchText(string $text): string
	{
		$text = mb_strtolower($text);
		if (class_exists(\Normalizer::class))
		{
			$decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
			if (is_string($decomposed))
			{
				$text = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $text;
			}
		}

		return strtr($text, ['ё' => 'е', 'й' => 'и']);
	}

	/**
	 * Lower-case Latin and Russian letters and ASCII digits are equal for the client collator to themselves
	 * only, so a substring check over them covers its matches.
	 */
	private static function isFoldedTextComparable(string $text): bool
	{
		return preg_match('/(?![a-zа-я])\p{L}|(?![0-9])\p{N}/u', $text) === 0;
	}

	private function makeStreamedFlatList(): array
	{
		$providerClass = $this->getDataProviderClass($this->entityTypeId);
		if ($providerClass === null)
		{
			return [];
		}

		$rows = [];
		$fields = DataProviderManager::getInstance()->iterateDefaultTemplateFields($providerClass, [], false);
		foreach ($fields as $code => $field)
		{
			$value = $this->normalizeValue((string)($field['VALUE'] ?? ''));
			if (
				$this->isAllowedBranchPath(array_slice(explode('.', $value), 2, -1), static::isUserField($value))
				&& !$this->isHiddenType($field)
				&& !$this->isDeniedValue($value)
				&& !$this->isClosedToReader($this->entityTypeId, $value)
			)
			{
				$rows[$code] = ['VALUE' => $value] + $field;
			}
		}

		return $this->makeItemsAsFlatList($this->filterUserFieldsByCategory($rows));
	}
}
