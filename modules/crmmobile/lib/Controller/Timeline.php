<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Controller;

use Bitrix\Crm\Activity\TodoPingSettingsProvider;
use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\Timeline\Repository;
use Bitrix\Crm\Timeline\TimelineEntry;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\CrmMobile\Timeline\Controller;
use Bitrix\CrmMobile\Timeline\HistoryItemsQuery;
use Bitrix\CrmMobile\Timeline\Pagination;
use Bitrix\CrmMobile\Timeline\PinnedItemsQuery;
use Bitrix\CrmMobile\Timeline\ScheduledItemsQuery;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Mobile\Provider\UserRepository;

class Timeline extends Controller
{
	public function loadTimelineAction(
		Repository $repository,
		Item $entity,
		Factory $factory,
		Pagination $pagination,
		CurrentUser $currentUser
	): array
	{
		$scheduled = (new ScheduledItemsQuery($repository))->execute();
		$pinned = (new PinnedItemsQuery($repository))->execute();
		$history = (new HistoryItemsQuery($repository, $entity, $pagination))->execute();

		$pushTag = null;
		if (Loader::includeModule('pull'))
		{
			$pushTag = TimelineEntry::prepareEntityPushTag($entity->getEntityTypeId(), $entity->getId());
			\CPullWatch::Add($currentUser->getId(), $pushTag);
		}

		$typeId = $entity->getEntityTypeId();
		$categoryId = $factory->isCategoriesSupported() ? $entity->getCategoryId() : null;

		$reminders = (new TodoPingSettingsProvider($typeId, (int)$categoryId))->fetchForJsComponent();
		$usersIds = [...$this->getUserIds($scheduled), ...$this->getUserIds($history['items'])];

		return [
			'entity' => [
				'id' => $entity->getId(),
				'typeId' => $typeId,
				'categoryId' => $categoryId,
				'title' => $entity->getHeading(),
				'pushTag' => $pushTag,
				'detailPageUrl' => \CCrmOwnerType::GetDetailsUrl($typeId, $entity->getId()),
				'isEditable' => $this->isEntityEditable($entity),
				'documentGeneratorProvider' => $this->getDocumentGeneratorProvider($typeId),
				'reminders' => $reminders,
			],
			'scheduled' => $scheduled,
			'pinned' => $pinned,
			'history' => $history,
			'user' => \CCrmViewHelper::getUserInfo(),
			'users' => UserRepository::getByIds($usersIds),
		];
	}

	public function loadScheduledAction(Repository $repository): ?\Bitrix\Crm\Service\Timeline\Item
	{
		$supportedTypes = ['Activity:OpenLine'];
		$schedules = (new ScheduledItemsQuery($repository))->execute();
		$lastScheduled = null;

		foreach ($schedules as $scheduled)
		{
			if (
				$scheduled instanceof \Bitrix\Crm\Service\Timeline\Item\Configurable
				&& in_array($scheduled->getType(), $supportedTypes)
			)
			{
				$lastScheduled = $scheduled;
				break;
			}
		}

		return $lastScheduled;
	}

	/**
	 * @param int $activityId
	 * @param Item $entity Required to auto-check read permissions
	 * @return array|null
	 */
	public function loadActivityAction(int $activityId, Item $entity): ?array
	{
		$activity = \CCrmActivity::GetByID($activityId);
		$card = ['OWNER_TYPE_ID' => $entity->getEntityTypeId(), 'OWNER_ID' => $entity->getId()];
		$bindings = null;
		$isBound = is_array($activity) && $card === [
			'OWNER_TYPE_ID' => (int)($activity['OWNER_TYPE_ID'] ?? 0),
			'OWNER_ID' => (int)($activity['OWNER_ID'] ?? 0),
		];
		if (is_array($activity) && !$isBound)
		{
			$bindings = [];
			$bindingRows = ActivityBindingTable::query()
				->setSelect(['OWNER_TYPE_ID', 'OWNER_ID'])
				->where('ACTIVITY_ID', $activityId)
				->exec()
			;
			while ($binding = $bindingRows->fetch())
			{
				$bindings[] = $binding;
				$isBound = $isBound || $card === [
					'OWNER_TYPE_ID' => (int)$binding['OWNER_TYPE_ID'],
					'OWNER_ID' => (int)$binding['OWNER_ID'],
				];
			}
		}
		// The read permission is checked for the entity: an activity of another record is none of this card.
		if (!is_array($activity) || !$isBound)
		{
			$this->addError(new Error("Activity $activityId not found"));

			return null;
		}

		$activity = FormActivityConcealment::forHitReader((int)Container::getInstance()->getContext()->getUserId())
			->ofActivity(
				$activity,
				$bindings,
				[['ENTITY_TYPE_ID' => $card['OWNER_TYPE_ID'], 'ENTITY_ID' => $card['OWNER_ID']]],
			)
		;

		return [
			'activity' => $activity,
			'typeId' => (int)$activity['TYPE_ID'],
			'associatedEntityId' => isset($activity['ASSOCIATED_ENTITY_ID']) ? (int)$activity['ASSOCIATED_ENTITY_ID'] : 0,
		];
	}

	private function getUserIds(array $items): array
	{
		$usersIds = [];
		foreach ($items as $item)
		{
			$authorId = $item->getModel()->getAuthorId();
			if ($authorId > 0)
			{
				$usersIds[] = $authorId;
			}
		}

		return $usersIds;
	}

	private function getDocumentGeneratorProvider(int $entityTypeId): ?string
	{
		$manager = DocumentGeneratorManager::getInstance();
		if (!$manager->isEnabled())
		{
			return null;
		}

		$providersMap = $manager->getCrmOwnerTypeProvidersMap();

		return $providersMap[$entityTypeId] ?? null;
	}
}
