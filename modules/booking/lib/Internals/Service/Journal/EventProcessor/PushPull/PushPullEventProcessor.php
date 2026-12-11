<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Journal\EventProcessor\PushPull;

use Bitrix\Booking\Internals\Integration\Pull\PushEvent;
use Bitrix\Booking\Internals\Integration\Pull\PushService;
use Bitrix\Booking\Internals\Service\Journal\EventProcessor\AbstractEventProcessor;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalType;

class PushPullEventProcessor extends AbstractEventProcessor
{
	private PushService $pushService;

	public function __construct(PushService|null $pushService = null)
	{
		$this->pushService = $pushService ?? new PushService();
	}

	public function processOne(JournalEvent $event): void
	{
		$commandType = $this->getCommandForEventType($event->type);

		if ($commandType !== null)
		{
			$this->pushService->sendEvent(
				new PushEvent(
					command: $commandType->value,
					tag: $commandType->getTag(),
					params: $this->getParams($event),
					entityId: $event->entityId,
				)
			);
		}
	}

	private function getCommandForEventType(JournalType $type): ?PushPullCommandType
	{
		return match ($type)
		{
			JournalType::BookingAdded => PushPullCommandType::BookingAdded,
			JournalType::BookingUpdated,
			JournalType::BookingConfirmed,
			JournalType::BookingUnconfirmed => PushPullCommandType::BookingUpdated,
			JournalType::BookingClientsUpdated => PushPullCommandType::BookingClientUpdated,
			JournalType::BookingDeleted, JournalType::BookingCanceled => PushPullCommandType::BookingDeleted,
			JournalType::ResourceAdded => PushPullCommandType::ResourceAdded,
			JournalType::ResourceUpdated => PushPullCommandType::ResourceUpdated,
			JournalType::ResourceDeleted => PushPullCommandType::ResourceDeleted,
			JournalType::ResourceTypeAdded => PushPullCommandType::ResourceTypeAdded,
			JournalType::ResourceTypeUpdated => PushPullCommandType::ResourceTypeUpdated,
			JournalType::ResourceTypeDeleted => PushPullCommandType::ResourceTypeDeleted,
			// the moved resources reach the interface as their own update events, not as a command
			JournalType::ResourceTypeResourcesMoved => null,
			JournalType::WaitListItemAdded => PushPullCommandType::WaitListItemAdded,
			JournalType::WaitListItemUpdated => PushPullCommandType::WaitListItemUpdated,
			JournalType::WaitListItemDeleted => PushPullCommandType::WaitListItemDeleted,
			JournalType::WaitListItemClientUpdated => PushPullCommandType::WaitListItemClientUpdated,
			default => null,
		};
	}

	private function getParams(JournalEvent $event): array
	{
		if ($event->type !== JournalType::ResourceTypeDeleted)
		{
			return $event->data;
		}

		// the transfer keys arrived with this release, so a row written before it carries none:
		// a missing target type reads as null, while the list of moved resources stays a list
		return [
			'id' => $event->data['id'] ?? null,
			'movedToTypeId' => $event->data['movedToTypeId'] ?? null,
			'movedToType' => $event->data['movedToType'] ?? null,
			'resourceIds' => $event->data['resourceIds'] ?? [],
		];
	}
}
