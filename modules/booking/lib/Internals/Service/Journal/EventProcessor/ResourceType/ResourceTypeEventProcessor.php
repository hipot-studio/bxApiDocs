<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Journal\EventProcessor\ResourceType;

use Bitrix\Booking\Command\ResourceType\AddResourceTypeCommand;
use Bitrix\Booking\Command\ResourceType\RemoveResourceTypeCommand;
use Bitrix\Booking\Command\ResourceType\UpdateResourceTypeCommand;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Service\Journal\EventProcessor\AbstractEventProcessor;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSelect;

class ResourceTypeEventProcessor extends AbstractEventProcessor
{
	/**
	 * How many resources of a transfer are read back in one request: an `IN()` of the whole
	 * transfer would grow with the type it moved.
	 */
	private const RESOURCES_PORTION = 100;

	public function processOne(JournalEvent $event): void
	{
		match ($event->type)
		{
			JournalType::ResourceTypeAdded => $this->processResourceTypeAddedEvent($event),
			JournalType::ResourceTypeUpdated => $this->processResourceTypeUpdatedEvent($event),
			JournalType::ResourceTypeDeleted => $this->processResourceTypeDeletedEvent($event),
			JournalType::ResourceTypeResourcesMoved => $this->processResourceTypeResourcesMovedEvent($event),
			default => '',
		};
	}

	public function processResourceTypeAddedEvent(JournalEvent $event): void
	{
		$command = AddResourceTypeCommand::mapFromArray($event->data);

		$this->sendBitrixEvent(
			type: 'onResourceTypeAdd',
			parameters: ['resourceType' => $command->resourceType],
		);
	}

	public function processResourceTypeUpdatedEvent(JournalEvent $event): void
	{
		$command = UpdateResourceTypeCommand::mapFromArray($event->data);

		$this->sendBitrixEvent(
			type: 'onResourceTypeUpdate',
			parameters: ['resourceType' => $command->resourceType],
		);
	}

	public function processResourceTypeDeletedEvent(JournalEvent $event): void
	{
		$command = RemoveResourceTypeCommand::mapFromArray($event->data);

		$this->sendBitrixEvent(
			type: 'onResourceTypeDelete',
			parameters: ['resourceTypeId' => $command->id],
		);
	}

	/**
	 * The removal put the whole transfer into one journal row, so the event per resource is sent
	 * here, after the answer has already gone out. A resource removed in between simply gets none.
	 *
	 * The whole resource is read in one request per portion: without the select the mapper pulls
	 * `TYPE`, `SETTINGS`, `ENTITIES`, `SKUS` and `DATA` one object at a time, and a transfer of
	 * hundreds of resources turns into thousands of requests.
	 */
	public function processResourceTypeResourcesMovedEvent(JournalEvent $event): void
	{
		$resourceIds = array_map('intval', $event->data['resourceIds'] ?? []);

		if (empty($resourceIds))
		{
			return;
		}

		foreach (array_chunk($resourceIds, self::RESOURCES_PORTION) as $resourceIdsPortion)
		{
			$resources = Container::getResourceRepository()->getList(
				filter: new ResourceFilter(['ID' => $resourceIdsPortion]),
				select: (new ResourceSelect())->prepareSelect(),
			);

			foreach ($resources as $resource)
			{
				$this->sendBitrixEvent(
					type: 'onResourceUpdate',
					parameters: ['resource' => $resource],
				);
			}
		}
	}
}
