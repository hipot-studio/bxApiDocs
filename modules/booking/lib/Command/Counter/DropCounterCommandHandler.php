<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Counter;

use Bitrix\Booking\Internals\Integration\Pull\PushService;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Service\CounterDictionary;
use Bitrix\Booking\Internals\Repository\CounterRepositoryInterface;

class DropCounterCommandHandler
{
	private CounterRepositoryInterface $counterRepository;
	private PushService $pushService;

	public function __construct()
	{
		$this->counterRepository = Container::getCounterRepository();
		$this->pushService = Container::getPushService();
	}

	public function __invoke(DropCounterCommand $command): void
	{
		match ($command->type)
		{
			CounterDictionary::BookingUnConfirmed,
			CounterDictionary::BookingDelayed,
			CounterDictionary::BookingNewYandexMaps => $this->handle($command),
			default => '',
		};
	}

	private function handle(DropCounterCommand $command): void
	{
		$affectedUserIds = $this->getAffectedUserIds($command);
		if (empty($affectedUserIds))
		{
			return;
		}

		$this->counterRepository->downMultiple(
			entityIds: [$command->entityId],
			types: [$command->type],
			userIds: $affectedUserIds,
		);

		foreach ($affectedUserIds as $userId)
		{
			if ($userId <= 0)
			{
				continue;
			}

			$total = $this->counterRepository->get($userId, CounterDictionary::Total);
			\CUserCounter::Set(
				$userId,
				CounterDictionary::LeftMenu->value,
				$total,
				'**',
			);
		}

		$this->pushService->sendEvent(
			CountersUpdatedPushEventFactory::create($command->entityId, $affectedUserIds)
		);
	}

	private function getAffectedUserIds(DropCounterCommand $command): array
	{
		if ($command->userId)
		{
			return [$command->userId];
		}

		$result = [];

		$affectedUserIds = $this->counterRepository->getUserIdsByCounterType(
			entityIds: [$command->entityId],
			types: [$command->type],
		);
		foreach ($affectedUserIds as $affectedUserId)
		{
			$result[] = $affectedUserId;
		}

		return $result;
	}
}
