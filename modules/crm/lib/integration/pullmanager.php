<?php

namespace Bitrix\Crm\Integration;

use Bitrix\Crm\Category\Entity\Category;
use Bitrix\Crm\Component\EntityDetails\CardView\ViewKey;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Timeline\TimelineEntry;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Pull\Event;
use Bitrix\Pull\Model\WatchTable;

class PullManager
{
	public const MODULE_ID = 'crm';
	public const EVENT_KANBAN_UPDATED = 'CRM_KANBANUPDATED';

	protected const EVENT_STAGE_ADDED = 'STAGEADDED';
	protected const EVENT_STAGE_UPDATED = 'STAGEUPDATED';
	protected const EVENT_STAGE_DELETED = 'STAGEDELETED';

	protected const EVENT_ITEM_ADDED = 'ITEMADDED';
	protected const EVENT_ITEM_UPDATED = 'ITEMUPDATED';
	protected const EVENT_ITEM_DELETED = 'ITEMDELETED';

	protected const EVENT_CARD_VIEW_CHANGED = 'CARDVIEWCHANGED';

	public const CARD_VIEW_KIND_LAYOUT = 'layout';
	public const CARD_VIEW_KIND_ASSIGNMENT = 'assignment';
	public const CARD_VIEW_KIND_TAB_ORDER = 'tabOrder';

	protected $eventIds = [];
	protected $isEnabled = false;

	private static $instance;

	public static function getInstance(): PullManager
	{
		if (!isset(self::$instance))
		{
			self::$instance = ServiceLocator::getInstance()->get('crm.integration.pullmanager');
		}

		return self::$instance;
	}

	public function __construct()
	{
		$this->isEnabled = $this->includeModule();
	}

	public function setEnabled(bool $enabled): self
	{
		$this->isEnabled = $enabled && $this->includeModule();

		return $this;
	}

	private function __clone()
	{
	}

	/**
	 * @return bool
	 */
	protected function includeModule(): bool
	{
		try
		{
			return Loader::includeModule('pull');
		}
		catch(LoaderException $exception)
		{
			return false;
		}
	}

	/**
	 * @return bool
	 */
	public function isEnabled(): bool
	{
		return $this->isEnabled;
	}

	/**
	 * @param array $item
	 * @param array|null $params
	 * @return bool
	 */
	public function sendItemAddedEvent(array $item, ?array $params = null): bool
	{
		return $this->sendItemEvent(self::EVENT_ITEM_ADDED, $item, $params);
	}

	/**
	 * In some cases may not contain additional payload about `action`.
	 * @param array $item
	 * @param array|null $params
	 * @return bool
	 */
	public function sendItemUpdatedEvent(array $item, ?array $params = null): bool
	{
		return $this->sendItemEvent(self::EVENT_ITEM_UPDATED, $item, $params);
	}

	/**
	 * @param array $item
	 * @param array|null $params
	 * @param array|null $userIds Previously checked recipients keyed by user ID; null checks permissions on send.
	 * @param array|null $itemTagUserIds Previously checked recipients of the item tag; null checks them on send.
	 * @return bool
	 */
	public function sendItemDeletedEvent(
		array $item,
		?array $params = null,
		?array $userIds = null,
		?array $itemTagUserIds = null,
	): bool
	{
		return $this->sendItemEvent(self::EVENT_ITEM_DELETED, $item, $params, $userIds, $itemTagUserIds);
	}

	/**
	 * Returns subscribed users who can read the item, keyed by user ID.
	 *
	 * @param array $item
	 * @param array|null $params
	 * @return array
	 */
	public function getItemEventRecipients(array $item, ?array $params = null): array
	{
		$kanbanTag = $this->getKanbanTag($params['TYPE'], $params);

		return $this->getSubscribedUserIdsWithItemPermissions($item, $kanbanTag);
	}

	/**
	 * Returns subscribers of the item tag who can read the item, keyed by user ID.
	 *
	 * @param array $item
	 * @param array|null $params
	 * @return array
	 */
	public function getItemTagEventRecipients(array $item, ?array $params = null): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		$entityType = (string)($params['TYPE'] ?? '');
		$itemTag = static::getItemEventName(static::EVENT_ITEM_UPDATED, $entityType, (int)($item['id'] ?? 0));
		$entityTypeId = \CCrmOwnerType::ResolveID($entityType);
		// whether the type is an existing entity is checked together with the right to read
		if (!$itemTag || !\CCrmOwnerType::isCorrectEntityTypeId($entityTypeId))
		{
			return [];
		}

		return $this->getItemTagSubscribersWhoCanRead($item, $itemTag, $entityTypeId);
	}

	/**
	 * @param string $eventName
	 * @param array $item
	 * @param array|null $params
	 * @param array|null $userIds
	 * @param array|null $itemTagUserIds
	 * @return bool
	 */
	protected function sendItemEvent(
		string $eventName,
		array $item,
		?array $params = null,
		?array $userIds = null,
		?array $itemTagUserIds = null,
	): bool
	{
		$kanbanTag = $this->getKanbanTag($params['TYPE'], $params);
		$eventParams = $this->prepareItemEventParams($item, $eventName, $params);

		$isKanbanEventSent = $this->sendKanbanEvent($item, $kanbanTag, $eventParams, $userIds);

		$itemEventName = static::getItemEventName(static::EVENT_ITEM_UPDATED, (string)$params['TYPE'], (int)$item['id']);
		if ($itemEventName)
		{
			$itemTagUserIds ??= $this->getItemTagEventRecipients($item, $params);
			if (!empty($itemTagUserIds))
			{
				$this->sendUserEvent($itemEventName, $eventParams, $itemTagUserIds);
			}

			// AddToStack answered true whoever was subscribed, and the sign module stops a document on false
			return $this->isEnabled();
		}

		return $isKanbanEventSent;
	}

	/**
	 * @param array $item
	 * @param array|null $params
	 * @return bool
	 */
	public function sendStageAddedEvent(array $item, ?array $params = null): bool
	{
		return $this->sendStageEvent(self::EVENT_STAGE_ADDED, $item, $params);
	}

	/**
	 * @param array $item
	 * @param array|null $params
	 * @return bool
	 */
	public function sendStageUpdatedEvent(array $item, ?array $params = null): bool
	{
		return $this->sendStageEvent(self::EVENT_STAGE_UPDATED, $item, $params);
	}

	/**
	 * @param array $item
	 * @param array|null $params
	 * @return bool
	 */
	public function sendStageDeletedEvent(array $item, ?array $params = null): bool
	{
		return $this->sendStageEvent(self::EVENT_STAGE_DELETED, $item, $params);
	}

	/**
	 * @param string $eventName
	 * @param array $item
	 * @param array $params
	 * @return bool
	 */
	protected function sendStageEvent(string $eventName, array $item, $params = []): bool
	{
		$params ??= [];

		$tag = $this->getKanbanTag((string)($params['TYPE'] ?? ''), $params);
		$eventParams = $this->prepareStageEventParams($item, $eventName, $params);

		return $this->sendUserEvent($tag, $eventParams);
	}

	/**
	 * @param string $entityType
	 * @param array|null $params
	 * @return string
	 */
	protected function getKanbanTag(string $entityType, ?array $params = null): string
	{
		if (is_array($params) && array_key_exists('CATEGORY_ID', $params))
		{
			$factory = Container::getInstance()->getFactory(\CCrmOwnerType::ResolveID($entityType));
			if ($factory?->isCategoriesSupported())
			{
				$entityType .= '_' . (int)$params['CATEGORY_ID'];
			}
		}

		return static::getEventName(static::EVENT_KANBAN_UPDATED, $entityType);
	}

	public function getAdditionalPullTags(string $entityType, ?array $params = null): array
	{
		$factory = Container::getInstance()->getFactory(\CCrmOwnerType::ResolveID($entityType));
		if (!$factory?->isCategoriesSupported())
		{
			return [];
		}

		$categoryId = $params['CATEGORY_ID'] ?? -1;
		if ($categoryId !== -1)
		{
			return [];
		}

		$tags = [
			$this->getKanbanTag($entityType, ['CATEGORY_ID' => $categoryId]),
		];
		$entityTypeId = $factory->getEntityTypeId();
		foreach ($this->getCategoryIds($factory) as $id)
		{
			if ($this->canReadItemsInCategory($entityTypeId, $id))
			{
				$tags[] = $this->getKanbanTag($entityType, ['CATEGORY_ID' => $id]);
			}
		}

		return array_values(array_unique($tags));
	}

	/**
	 * @return int[]
	 */
	protected function getCategoryIds(Factory $factory): array
	{
		return array_map(
			static fn(Category $category): int => (int)$category->getId(),
			$factory->getCategories(),
		);
	}

	protected function canReadItemsInCategory(int $entityTypeId, int $categoryId): bool
	{
		return Container::getInstance()
			->getUserPermissions()
			->entityType()
			->canReadItemsInCategory($entityTypeId, $categoryId)
		;
	}

	public function subscribeOnAdditionalKanbanTags(string $entityType, ?array $params = null): array
	{
		$tags = $this->getAdditionalPullTags($entityType, $params);
		$mainTag = $this->getKanbanTag($entityType, $params);
		foreach ($tags as $tag)
		{
			if ($tag !== $mainTag)
			{
				$this->subscribeOnEvent($tag);
			}
		}

		return $tags;
	}

	/**
	 * @param string $eventName
	 * @param string $item
	 * @return string
	 */
	protected static function getEventName(string $eventName, $item = ''): string
	{
		if(!empty($item) && (is_string($item) || is_numeric($item)))
		{
			$eventName .= '_' . $item;
		}

		return $eventName;
	}

	protected static function getItemEventName(string $eventName, string $entityType, int $itemId): ?string
	{
		if (!empty($entityType) && $itemId > 0)
		{
			return $eventName . '_' . $entityType . '_' . $itemId;
		}

		return null;
	}

	/**
	 * @param $item
	 * @param string $eventName
	 * @param array $params
	 * @param array|null $userIds
	 * @return bool
	 */
	protected function sendKanbanEvent($item, string $eventName, array $params = [], ?array $userIds = null): bool
	{
		$userIds ??= $this->getSubscribedUserIdsWithItemPermissions($item, $eventName);

		if ($params['skipCurrentUser'])
		{
			$currentUser = CurrentUser::get()->getId();
			unset($userIds[$currentUser]);
		}
		unset($params['skipCurrentUser']);

		return $this->sendUserEvent($eventName, $params, $userIds);
	}

	/**
	 * @param $item
	 * @param string $eventName
	 * @param array $params
	 * @return array
	 */
	protected function prepareItemEventParams($item, string $eventName = '', array $params = []): array
	{
		return [
			'eventName' => $eventName,
			'item' => $item,
			'skipCurrentUser' => (!isset($params['SKIP_CURRENT_USER']) || $params['SKIP_CURRENT_USER'] === true),
			'eventId' => ($params['EVENT_ID'] ?? null),
			'ignoreDelay' => ($params['IGNORE_DELAY'] ?? false),
		];
	}

	/**
	 * @param $stage
	 * @param string $eventName
	 * @return array
	 */
	protected function prepareStageEventParams($stage, string $eventName = '', array $params = []): array
	{
		return [
			'eventName' => $eventName,
			'stage' => $stage,
			'TYPE' => (string)($params['TYPE'] ?? ''),
			'CATEGORY_ID' => $params['CATEGORY_ID'] ?? null,
			'eventId' => $params['EVENT_ID'] ?? null,
		];
	}

	/**
	 * @param $item
	 * @param string $eventName
	 * @return array
	 */
	protected function getSubscribedUserIdsWithItemPermissions($item, string $eventName): array
	{
		if(!$this->isEnabled())
		{
			return [];
		}
		$userIds = WatchTable::getUserIdsByTag($eventName);
		return $this->filterUserIdsWhoCanViewItem($item, $userIds, $eventName);
	}

	/**
	 * @param array $item
	 * @param array $userIds
	 * @param string $eventName
	 * @return array
	 */
	protected function filterUserIdsWhoCanViewItem(array $item, array $userIds, string $eventName): array
	{
		return $this->filterUserIdsWhoCanReadItem($this->getEntityTypeIdByEventName($eventName), $item, $userIds);
	}

	protected function getItemTagSubscribersWhoCanRead(array $item, string $tag, int $entityTypeId): array
	{
		return $this->filterUserIdsWhoCanReadItem($entityTypeId, $item, WatchTable::getUserIdsByTag($tag));
	}

	private function filterUserIdsWhoCanReadItem(int $entityTypeId, array $item, array $userIds): array
	{
		$result = [];

		if (\CCrmOwnerType::IsEntity($entityTypeId))
		{
			foreach($userIds as $userId)
			{
				$userId = (int)$userId;
				if($userId > 0)
				{
					if (Container::getInstance()->getUserPermissions($userId)->item()->canRead(
						$entityTypeId,
						$item['id']
					))
					{
						$result[$userId] = $userId;
					}
				}
			}
		}

		return $result;
	}

	private function getEntityTypeIdByEventName(string $eventName): int
	{
		$withoutPrefix = str_replace(self::EVENT_KANBAN_UPDATED . '_', '', $eventName);
		$nameParts = explode('_', $withoutPrefix);
		$index = count($nameParts);
		while ($index > 0)
		{
			$typeName = implode('_', $nameParts);
			$entityTypeId = \CCrmOwnerType::ResolveID($typeName);
			if (\CCrmOwnerType::IsDefined($entityTypeId))
			{
				return $entityTypeId;
			}

			unset($nameParts[--$index]);
		}

		return \CCrmOwnerType::Undefined;
	}

	/**
	 * @param string $entityType
	 * @param array|null $params
	 * @return string|null
	 */
	public function subscribeOnKanbanUpdate(string $entityType, ?array $params = null): ?string
	{
		return $this->subscribeOnEvent($this->getKanbanTag($entityType, $params));
	}

	public function subscribeOnItemUpdate(int $entityTypeId, int $itemId): ?string
	{
		$eventName = static::getItemEventName(
			static::EVENT_ITEM_UPDATED,
			\CCrmOwnerType::ResolveName($entityTypeId),
			$itemId
		);

		if ($eventName)
		{
			return $this->subscribeOnEvent($eventName);
		}

		return null;
	}

	public function subscribeOnCardView(string $configId): ?string
	{
		$view = ViewKey::fromConfigId($configId);
		if ($view === null)
		{
			return null;
		}

		return $this->subscribeOnEvent($view->getPullTag());
	}

	public function sendCardViewEvent(ViewKey $view, string $kind, ?int $targetUserId, ?string $eventId): bool
	{
		if (!$this->isEnabled())
		{
			return false;
		}

		$tag = $view->getPullTag();
		// CPullWatch keeps the watchers of a tag for the hit: a per-user mass assignment does not query them again
		$watcherIds = array_map('intval', WatchTable::getUserIdsByTag($tag));
		if ($targetUserId !== null)
		{
			$watcherIds = in_array($targetUserId, $watcherIds, true) ? [$targetUserId] : [];
		}

		if (empty($watcherIds))
		{
			return false;
		}

		return $this->sendUserEvent(
			$tag,
			[
				'eventName' => self::EVENT_CARD_VIEW_CHANGED,
				'view' => $view->toArray(),
				'kind' => $kind,
				'targetUserId' => $targetUserId,
				'eventId' => $eventId,
			],
			array_values($watcherIds),
		);
	}

	public function sendCrmInitiatedEvent(?array $channelShared = null): bool
	{
		if(!$this->isEnabled())
		{
			return false;
		}

		if (!is_array($channelShared))
		{
			$channelShared = \CPullChannel::GetChannelShared();
		}

		if (!$channelShared)
		{
			return false;
		}

		return $this->sendChannelEvent(
			$channelShared['CHANNEL_ID'],
			'was_inited',
			[
				'expiry' => 180,
			]
		);
	}

	/**
	 * @return array|false
	 */
	public function getChannelShared()
	{
		return \CPullChannel::GetChannelShared();
	}

	public function unSubscribeUserPullEvents(int $userId, int $entityTypeId, int $entityId): void
	{
		if (!$this->isEnabled())
		{
			return;
		}

		$timelineTagName = TimelineEntry::prepareEntityPushTag($entityTypeId, $entityId);
		\CPullWatch::Delete($userId, $timelineTagName);

		$itemUpdateTag = static::getItemEventName(
			static::EVENT_ITEM_UPDATED,
			\CCrmOwnerType::ResolveName($entityTypeId),
			$entityId
		);
		if ($itemUpdateTag)
		{
			\CPullWatch::Delete($userId, $itemUpdateTag);
		}
	}

	public static function isPullChannelActiveByTag(string $tag): bool
	{
		if (Loader::includeModule('pull'))
		{
			$query = \Bitrix\Pull\Model\WatchTable::query();
			$query
				->addSelect('ID')
				->where('TAG', $tag)
				->setLimit(1)
			;

			return !!$query->fetch();
		}

		return false;
	}

	protected function subscribeOnEvent(string $tag, bool $immediate = true): ?string
	{
		if($this->isEnabled && !empty($tag))
		{
			$addResult = \CPullWatch::Add(\CCrmPerms::getCurrentUserID(), $tag, $immediate);
			if($addResult)
			{
				return $tag;
			}
		}

		return null;
	}

	protected function sendUserEvent(string $tag, array $params = [], array $userIds = null): bool
	{
		if(!$this->isEnabled())
		{
			return false;
		}

		if(is_array($userIds))
		{
			if(!empty($userIds))
			{
				return Event::add($userIds, [
					'module_id' => static::MODULE_ID,
					'command' => $tag,
					'params' => $params,
				]);
			}
		}
		else
		{
			return \CPullWatch::AddToStack($tag, [
				'module_id' => static::MODULE_ID,
				'command' => $tag,
				'params' => $params,
			]);
		}

		return false;
	}

	protected function sendChannelEvent(string $channelId, string $tag, array $params = []): bool
	{
		if(!$this->isEnabled())
		{
			return false;
		}

		return \CPullStack::AddByChannel($channelId, [
			'module_id' => static::MODULE_ID,
			'command' => $tag,
			'expiry' => $params['expiry'] ?? 86400,
		]);
	}

	public static function onGetDependentModule(): array
	{
		return [
			'MODULE_ID' => static::MODULE_ID,
			'USE' => ['PUBLIC_SECTION'],
		];
	}
}
