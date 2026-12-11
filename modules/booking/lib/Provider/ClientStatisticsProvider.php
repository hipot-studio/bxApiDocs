<?php

declare(strict_types=1);

namespace Bitrix\Booking\Provider;

use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Model\Enum\EntityType;
use Bitrix\Booking\Internals\Repository\BookingClientRepositoryInterface;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Repository\WaitListItemRepositoryInterface;
use Bitrix\Booking\Internals\Service\ModuleOptions;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\Client\ClientFilter;
use Bitrix\Booking\Provider\Params\WaitListItem\WaitListItemFilter;
use Bitrix\Main\Type\DateTime;
use CTimeZone;
use DateTimeImmutable;

class ClientStatisticsProvider
{
	private BookingRepositoryInterface $bookingRepository;
	private WaitListItemRepositoryInterface $waitListItemRepository;
	private BookingClientRepositoryInterface $clientRepository;
	private bool $isTotalClientsEnabled;

	public function __construct(
		BookingRepositoryInterface|null $bookingRepository = null,
		WaitListItemRepositoryInterface|null $waitListItemRepository = null,
		BookingClientRepositoryInterface|null $clientRepository = null,
		bool|null $isTotalClientsEnabled = null,
	)
	{
		$this->bookingRepository = $bookingRepository ?? Container::getBookingRepository();
		$this->waitListItemRepository = $waitListItemRepository ?? Container::getWaitListItemRepository();
		$this->clientRepository = $clientRepository ?? Container::getBookingClientRepository();
		$this->isTotalClientsEnabled = $isTotalClientsEnabled ?? ModuleOptions::isTotalClientsInCountersEnabled();
	}

	public function getTotalClients(): int
	{
		return $this->clientRepository->getTotalClients();
	}

	/**
	 * The same count for the counters response, where it is optional: the switch is off by default, so
	 * the scan is not performed at all instead of being performed and dropped.
	 */
	public function getTotalClientsForCounters(): int|null
	{
		if (!$this->isTotalClientsEnabled)
		{
			return null;
		}

		return $this->clientRepository->getTotalClients();
	}

	/**
	 * $userId is decorative: neither query depends on it. Kept to leave the callers untouched.
	 */
	public function getTotalClientsToday(int $userId): int
	{
		$filter = [];

		$bookingIds = $this->getTodayBookingIds();
		if ($bookingIds)
		{
			$filter[EntityType::Booking->value] = $bookingIds;
		}

		$waitListItemIds = $this->getTodayWaitListItemIds();
		if ($waitListItemIds)
		{
			$filter[EntityType::WaitList->value] = $waitListItemIds;
		}

		return $this->clientRepository->getTotalNewClientsToday(
			new ClientFilter([
				'ENTITY_TYPE_IDS' => $filter,
			]),
		);
	}

	/**
	 * @return int[]
	 */
	private function getTodayBookingIds(): array
	{
		$rows = $this->bookingRepository
			->getQuery(new BookingFilter([
				'INCLUDE_DELETED' => true,
				'CREATED_WITHIN' => $this->getTodayCreatedWithin(),
			]))
			->setSelect(['ID'])
			->fetchAll()
		;

		return $this->extractIds($rows);
	}

	/**
	 * @return int[]
	 */
	private function getTodayWaitListItemIds(): array
	{
		$rows = $this->waitListItemRepository
			->getQuery(new WaitListItemFilter([
				'INCLUDE_DELETED' => true,
				'CREATED_WITHIN' => $this->getTodayCreatedWithin(),
			]))
			->setSelect(['ID'])
			->fetchAll()
		;

		return $this->extractIds($rows);
	}

	/**
	 * @return array{FROM: DateTime, TO: DateTime}
	 */
	private function getTodayCreatedWithin(): array
	{
		return [
			'FROM' => DateTime::createFromTimestamp(
				$this->getTodayStartDate()->getTimestamp() - CTimeZone::GetOffset()
			),
			'TO' => DateTime::createFromTimestamp(
				$this->getTodayEndDate()->getTimestamp() - CTimeZone::GetOffset()
			),
		];
	}

	/**
	 * @param array<int, array{ID: int|string}> $rows
	 * @return int[]
	 */
	private function extractIds(array $rows): array
	{
		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	private function getTodayStartDate(): DateTimeImmutable
	{
		return (new DateTimeImmutable('today'))->setTime(0, 0);
	}

	private function getTodayEndDate(): DateTimeImmutable
	{
		return (new DateTimeImmutable('tomorrow'))->setTime(0, 0);
	}
}
