<?php

namespace Bitrix\Crm\Integration\UI\EntitySelector;

use Bitrix\Crm\Activity\Provider\ProviderManager;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Format\TextHelper;
use Bitrix\Crm\Search\Result;
use Bitrix\Crm\Search\Result\Provider;
use Bitrix\Crm\Search\SearchEnvironment;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Search\Content;
use Bitrix\Main\Type\Date;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;
use CAllCrmActivity;

class ActivityProvider extends EntityProvider
{
	private ?int $entityId;
	private ?int $entityTypeId;

	protected static ActivityTable|string $dataClass = ActivityTable::class;

	private bool $hasAccess;

	/** @var array<int, array<string, mixed>|null> the activities read for the reader, by the identifier */
	private array $activities = [];

	public function __construct(array $options = [])
	{
		parent::__construct($options);

		$this->entityTypeId = (int)($options['entityTypeId'] ?? 0);
		$this->entityId = (int)($options['entityId'] ?? 0);

		$this->hasAccess =
			\CCrmOwnerType::IsDefined($this->entityTypeId) && $this->entityId > 0
			&& $this->userPermissions->item()->canRead($this->entityTypeId, $this->entityId);
	}

	protected function getEntityTypeId(): int
	{
		return \CCrmOwnerType::Activity;
	}

	public function isAvailable(): bool
	{
		return $this->hasAccess;
	}

	protected function fetchEntryIds(array $filter): array
	{
		if (!$this->hasAccess)
		{
			return [];
		}

		return static::$dataClass::getList(
			[
				'select' => ['ID'],
				'filter' => array_merge($filter, [
					'@PROVIDER_ID' => ProviderManager::getRelatedFilterProviders(),
					'=BINDINGS.OWNER_ID' => $this->entityId,
					'=BINDINGS.OWNER_TYPE_ID' => $this->entityTypeId,
				]),
			]
		)->fetchCollection()
			->getIdList();
	}

	public function getRecentItemIds(string $context): array
	{
		if (!$this->hasAccess)
		{
			return [];
		}

		return static::$dataClass::getList(
			[
				'select' => ['ID'],
				'filter' => [
					'@PROVIDER_ID' => ProviderManager::getRelatedFilterProviders(),
					'=BINDINGS.OWNER_ID' => $this->entityId,
					'=BINDINGS.OWNER_TYPE_ID' => $this->entityTypeId,
				],
				'order' => [
					'ID' => 'ASC',
				],
			]
		)->fetchCollection()
			->getIdList();
	}

	protected function getDefaultItemAvatar(): ?string
	{
		return '/bitrix/images/crm/entity_provider_icons/activity.svg';
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		if (!$this->hasAccess)
		{
			return;
		}

		$filter['FIND'] = trim($searchQuery->getQuery());
		if ($filter['FIND'] === '')
		{
			return;
		}

		SearchEnvironment::convertEntityFilterValues(\CCrmOwnerType::Activity, $filter);

		$filter['BINDINGS'] = [
			[
				'OWNER_ID' => $this->entityId,
				'OWNER_TYPE_ID' => $this->entityTypeId,
			]
		];
		$filter['CHECK_PERMISSIONS'] = 'N';
		$filter['@PROVIDER_ID'] = ProviderManager::getRelatedFilterProviders();
		// The index holds the subject: a search has no activity of a record whose client is closed to the reader.
		$filter = FormActivityConcealment::forHitReader((int)Container::getInstance()->getContext()->getUserId())
			->withoutClosedForms($filter)
		;

		$activities = \CCrmActivity::GetList(
			[],
			$filter,
			false,
			['nTopCount' => Provider::DEFAULT_LIMIT],
			['ID']
		);

		$result = new Result();
		while ($activity = $activities->Fetch())
		{
			$result->addId($activity['ID']);
		}

		$wasFulltextUsed = Content::canUseFulltextSearch($searchQuery->getQuery());
		$searchQuery->setCacheable($wasFulltextUsed);

		$dialog->addItems($this->makeItemsByIds($result->getIds()));
	}

	protected function makeItem(int $entityId): ?Item
	{
		$entityInfo = $this->getActivityInfo($entityId);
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
			'hidden' => !$this->isAvailable(),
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

	protected function makeItemsByIds(array $ids): array
	{
		$this->readActivities($ids);

		return parent::makeItemsByIds($ids);
	}

	/**
	 * The activities of a page, read at once and cut for the reader: the subject of an activity may name the
	 * CRM form or the client of a record the activity is bound to, closed to him there.
	 *
	 * @param array<int|string> $ids
	 */
	private function readActivities(array $ids): void
	{
		$ids = array_values(array_diff(
			array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0),
			array_keys($this->activities),
		));
		if ($ids === [])
		{
			return;
		}

		$rows = [];
		$result = CAllCrmActivity::GetList(
			[],
			['@ID' => $ids, 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			[
				'ID', 'OWNER_TYPE_ID', 'OWNER_ID', 'SUBJECT', 'DESCRIPTION', 'DESCRIPTION_TYPE', 'CREATED', 'TYPE_ID',
				'PROVIDER_ID', 'PROVIDER_TYPE_ID', 'COMPLETED',
			]
		);
		while ($row = $result->Fetch())
		{
			$rows[(int)$row['ID']] = $row;
		}

		$readerId = (int)Container::getInstance()->getContext()->getUserId();
		// The record the activities are selected for is named by the reader himself.
		$namedRecords = [['ENTITY_TYPE_ID' => (int)$this->entityTypeId, 'ENTITY_ID' => (int)$this->entityId]];
		$this->activities += FormActivityConcealment::forHitReader($readerId)->ofActivities($rows, $namedRecords)
			+ array_fill_keys($ids, null)
		;
	}

	private function getActivityInfo(int $entityId): array
	{
		$this->readActivities([$entityId]);
		$activity = $this->activities[$entityId] ?? null;

		if ($activity)
		{
			$created = $activity['CREATED'] ?? null;
			if ($created)
			{
				if ($created instanceof Date)
				{
					$created = (string)$created;
				} else
				{
					$created = \CCrmComponentHelper::TrimDateTimeString(ConvertTimeStamp(MakeTimeStamp($created), 'SHORT', SITE_ID));
				}
			}

			$description = TextHelper::cleanTextByType($activity['DESCRIPTION'], (int)$activity['DESCRIPTION_TYPE']);
			$result['title'] = $activity['SUBJECT'];
			if ($result['title'] === '')
			{
				$provider = \CCrmActivity::GetActivityProvider($activity);
				$result['title'] = $provider ? $provider::getActivityTitle($activity) : "ACTIVITY_{$entityId}";
			}
			$result['desc'] = $description ? html_entity_decode($description, ENT_QUOTES) . ' ' . $created : $created;
		} else
		{
			$result['notFound'] = true;
		}

		return $result;
	}
}