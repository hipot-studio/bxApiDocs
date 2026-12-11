<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository\ORM;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Exception\Resource\CreateResourceException;
use Bitrix\Booking\Internals\Exception\Resource\UpdateResourceException;
use Bitrix\Booking\Internals\Model\ResourceDataTable;
use Bitrix\Booking\Internals\Model\ResourceNotificationSettingsTable;
use Bitrix\Booking\Internals\Model\ResourceTable;
use Bitrix\Booking\Internals\Repository\ORM\Mapper\ResourceDataMapper;
use Bitrix\Booking\Internals\Repository\ORM\Mapper\ResourceMapper;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Internals\Service\ResourceSkuService;
use Bitrix\Booking\Provider\Params\FilterInterface;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSelect;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\ORM\Query\QueryHelper;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

class ResourceRepository implements ResourceRepositoryInterface
{
	public function __construct(
		private readonly ResourceMapper $mapper,
		private readonly ResourceDataMapper $resourceDataMapper,
		private readonly ResourceSkuService $resourceSkuService,
	)
	{
	}

	public function getQuery(FilterInterface|null $filter = null): Query
	{
		$query = ResourceTable::query();

		if ($filter !== null)
		{
			$filter->prepareQuery($query);
			$query->where($filter->prepareFilter());
		}

		return $query;
	}

	public function getList(
		int|null $limit = null,
		int|null $offset = null,
		FilterInterface $filter = null,
		array|null $sort = null,
		array|null $select = null,
		int|null $userId = null,
	): Entity\Resource\ResourceCollection
	{
		$query = ResourceTable::query()
			->setSelect(array_merge(
				['*'], $select ?: []
			))
		;

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		if ($offset !== null)
		{
			$query->setOffset($offset);
		}

		if ($filter === null)
		{
			$filter = new ResourceFilter();
		}

		$filter->prepareQuery($query);
		$query->where($filter->prepareFilter());

		if ($sort !== null)
		{
			$query->setOrder($sort);
		}

		$ormResources = QueryHelper::decompose($query);
		$resources = [];
		foreach ($ormResources as $ormResource)
		{
			$resources[] = $this->mapper->convertFromOrm($ormResource);
		}

		return new Entity\Resource\ResourceCollection(...$resources);
	}

	public function getResourceTypeCount(array $typeIds): array
	{
		if (empty($typeIds))
		{
			return [];
		}

		$result = array_fill_keys($typeIds, 0);

		$rowsList = ResourceTable::query()
			->whereIn('TYPE_ID', $typeIds)
			// the counter means the resources still at work: a removed one only carries the mark
			->where('DATA.IS_DELETED', '=', false)
			->setSelect(['TYPE_ID', 'COUNT'])
			->setGroup(['TYPE_ID'])
			->registerRuntimeField(
				'COUNT',
				new ExpressionField('COUNT', 'COUNT(*)')
			)
			->fetchAll()
		;

		foreach ($rowsList as $row)
		{
			$result[(int)$row['TYPE_ID']] = (int)$row['COUNT'];
		}

		return $result;
	}

	/**
	 * @return int[]
	 */
	public function changeType(int $fromTypeId, int $toTypeId): array
	{
		$resourceIds = $this->getResourceIdsOfType($fromTypeId);

		if (empty($resourceIds))
		{
			return [];
		}

		// the update goes by the source type and not by the identifiers above, so a resource born
		// between the two queries moves as well - it only gets no event of its own
		ResourceTable::updateByFilter(
			['=TYPE_ID' => $fromTypeId],
			['TYPE_ID' => $toTypeId],
		);

		return $resourceIds;
	}

	/**
	 * Every resource of the type, the hidden ones included: the transfer takes the type whole.
	 *
	 * @return int[]
	 */
	protected function getResourceIdsOfType(int $typeId): array
	{
		$rows = ResourceTable::query()
			->setSelect(['ID'])
			->where('TYPE_ID', '=', $typeId)
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}

	public function getTotal(ConditionTree|null $filter = null, int|null $userId = null): int
	{
		$query = ResourceTable::query()
			->setSelect(['COUNT'])
			->registerRuntimeField('COUNT', new ExpressionField('COUNT', 'COUNT(*)'));

		if ($filter !== null)
		{
			$query->where($filter);
		}

		return (int)$query->fetch()['COUNT'];
	}

	public function getById(int $id, int|null $userId = null): Entity\Resource\Resource|null
	{
		/** @var Entity\Resource\Resource $result */
		$result = $this->getList(
			limit: 1,
			filter: new ResourceFilter(['ID' => $id]),
			select: (new ResourceSelect())->prepareSelect(),
		)->getFirstCollectionItem();

		return $result;
	}

	/**
	 * A shared lock: bookings of one resource still go side by side, only a close waits.
	 */
	public function lockUnavailability(array $resourceIds): void
	{
		$ids = array_filter(array_unique(array_map('intval', $resourceIds)));
		if ($ids === [])
		{
			return;
		}

		$connection = Application::getConnection();

		// MySQL and MariaDB spell the shared lock LOCK IN SHARE MODE; PostgreSQL takes FOR SHARE
		$sharedLock = $connection->getType() === 'mysql' ? 'LOCK IN SHARE MODE' : 'FOR SHARE';

		// the ORM query builder has no locking read of its own
		$connection->query(
			(new SqlExpression(
				'SELECT ?# FROM ?# WHERE ?# IN (?@) ' . $sharedLock,
				'RESOURCE_ID',
				ResourceDataTable::getTableName(),
				'RESOURCE_ID',
				$ids,
			))->compile()
		);
	}

	public function save(Entity\Resource\Resource $resource): int
	{
		return $resource->getId()
			? $this->update($resource)
			: $this->insert($resource)
		;
	}

	/**
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public function remove(int $resourceId): void
	{
		$currentDate = new DateTime();

		ResourceDataTable::updateByFilter(
			['RESOURCE_ID' => $resourceId],
			[
				'UPDATED_AT' => $currentDate,
				'DELETED_AT' => $currentDate,
				'IS_DELETED' => 'Y',
			],
		);
	}

	public function withSkus(ResourceCollection $collection): self
	{
		$skuCollections = array_map(
			static fn(Resource $resource) => $resource->getSkuCollection(),
			$collection->getCollectionItems(),
		);

		$this->resourceSkuService->loadForCollection(...$skuCollections);

		return $this;
	}

	public function withSkusYandex(ResourceCollection $collection): self
	{
		$skuCollections = array_map(
			static fn(Resource $resource) => $resource->getSkuYandexCollection(),
			$collection->getCollectionItems(),
		);

		$this->resourceSkuService->loadForCollection(...$skuCollections);

		return $this;
	}

	/**
	 * @throws CreateResourceException
	 */
	private function insert(Entity\Resource\Resource $resource): int
	{
		$ormResource = $this->mapper->convertToOrm($resource);
		$resourceSaveResult = $ormResource->save();
		if (!$resourceSaveResult->isSuccess())
		{
			throw new CreateResourceException($resourceSaveResult->getErrors()[0]->getMessage());
		}

		$resource->setId($resourceSaveResult->getId());

		if (!$resource->isExternal())
		{
			$dataSaveResult = $this->resourceDataMapper->convertToOrm($resource)->save();
			if (!$dataSaveResult->isSuccess())
			{
				throw new CreateResourceException($dataSaveResult->getErrors()[0]->getMessage());
			}
		}

		$notificationSettingsSaveResult = ResourceNotificationSettingsTable
			::createObject()
			->setResourceId($resource->getId())
			->setIsInfoOn($resource->isInfoNotificationOn())
			->setTemplateTypeInfo($resource->getTemplateTypeInfo())
			->setInfoDelay($resource->getInfoNotificationDelay())
			->setIsCancellationOn($resource->isCancellationNotificationOn())
			->setCancellationDelay($resource->getCancellationNotificationDelay())
			->setIsConfirmationOn($resource->isConfirmationNotificationOn())
			->setTemplateTypeConfirmation($resource->getTemplateTypeConfirmation())
			->setConfirmationDelay($resource->getConfirmationNotificationDelay())
			->setConfirmationRepetitions($resource->getConfirmationNotificationRepetitions())
			->setConfirmationRepetitionsInterval($resource->getConfirmationNotificationRepetitionsInterval())
			->setConfirmationCounterDelay($resource->getConfirmationCounterDelay())
			->setIsReminderOn($resource->isReminderNotificationOn())
			->setTemplateTypeReminder($resource->getTemplateTypeReminder())
			->setReminderDelay($resource->getReminderNotificationDelay())
			->setIsFeedbackOn($resource->isFeedbackNotificationOn())
			->setTemplateTypeFeedback($resource->getTemplateTypeFeedback())
			->setIsDelayedOn($resource->isDelayedNotificationOn())
			->setTemplateTypeDelayed($resource->getTemplateTypeDelayed())
			->setDelayedDelay($resource->getDelayedNotificationDelay())
			->setDelayedCounterDelay($resource->getDelayedCounterDelay())
			->setSenderCode($resource->getSenderCode())
			->save()
		;
		if (!$notificationSettingsSaveResult->isSuccess())
		{
			throw new CreateResourceException($notificationSettingsSaveResult->getErrors()[0]->getMessage());
		}

		return $resourceSaveResult->getId();
	}

	private function update(Entity\Resource\Resource $resource): int
	{
		$ormResource = $this->mapper->convertToOrm($resource);
		$resourceSaveResult = $ormResource->save();
		if (!$resourceSaveResult->isSuccess())
		{
			throw new CreateResourceException($resourceSaveResult->getErrors()[0]->getMessage());
		}

		$dataSaveResult = $this->resourceDataMapper->convertToOrm($resource)->setUpdatedAt(new DateTime())->save();
		if (!$dataSaveResult->isSuccess())
		{
			throw new UpdateResourceException($dataSaveResult->getErrors()[0]->getMessage());
		}

		$notificationSettings = $ormResource->fillNotificationSettings();
		if (!$notificationSettings)
		{
			$notificationSettings = ResourceNotificationSettingsTable::createObject();
			$notificationSettings->setResourceId($resource->getId());
		}

		$notificationSettingsSaveResult = $notificationSettings
			->setIsInfoOn($resource->isInfoNotificationOn())
			->setTemplateTypeInfo($resource->getTemplateTypeInfo())
			->setInfoDelay($resource->getInfoNotificationDelay())
			->setIsCancellationOn($resource->isCancellationNotificationOn())
			->setCancellationDelay($resource->getCancellationNotificationDelay())
			->setIsConfirmationOn($resource->isConfirmationNotificationOn())
			->setTemplateTypeConfirmation($resource->getTemplateTypeConfirmation())
			->setConfirmationDelay($resource->getConfirmationNotificationDelay())
			->setConfirmationRepetitions($resource->getConfirmationNotificationRepetitions())
			->setConfirmationRepetitionsInterval($resource->getConfirmationNotificationRepetitionsInterval())
			->setConfirmationCounterDelay($resource->getConfirmationCounterDelay())
			->setIsReminderOn($resource->isReminderNotificationOn())
			->setTemplateTypeReminder($resource->getTemplateTypeReminder())
			->setReminderDelay($resource->getReminderNotificationDelay())
			->setIsFeedbackOn($resource->isFeedbackNotificationOn())
			->setTemplateTypeFeedback($resource->getTemplateTypeFeedback())
			->setIsDelayedOn($resource->isDelayedNotificationOn())
			->setTemplateTypeDelayed($resource->getTemplateTypeDelayed())
			->setDelayedDelay($resource->getDelayedNotificationDelay())
			->setDelayedCounterDelay($resource->getDelayedCounterDelay())
			->setSenderCode($resource->getSenderCode())
			->save()
		;
		if (!$notificationSettingsSaveResult->isSuccess())
		{
			throw new UpdateResourceException($notificationSettingsSaveResult->getErrors()[0]->getMessage());
		}

		return $resource->getId();
	}
}
