<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Intranet\AnnualSummary;

use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Integration\Intranet\BookingTool;
use Bitrix\Booking\Internals\Integration\Intranet\IntranetUserFilter;
use Bitrix\Booking\Internals\Repository\CreatedBookingCountRepositoryInterface;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\Summary;
use Bitrix\Intranet\Public\Provider\AnnualSummary\SummaryProviderInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\Type\Date;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

if (!Loader::includeModule('intranet'))
{
	return;
}

final class AnnualSummaryProvider implements SummaryProviderInterface
{
	public const ID = 'booking.annual_summary';
	public const METRIC_CREATED_BOOKINGS = 'booking.created_bookings';
	public const USER_ID_LIMIT = 500;
	public const LOGGER_ID = 'booking.annual_summary';

	private int $lastUserId = 0;

	public function __construct(
		private readonly Date $from,
		private readonly Date $to,
		private ?BookingTool $bookingTool = null,
		private ?CreatedBookingCountRepositoryInterface $createdBookingCountRepository = null,
		private ?LoggerInterface $logger = null,
		private ?IntranetUserFilter $intranetUserFilter = null,
	)
	{
	}

	public function getId(): string
	{
		return self::ID;
	}

	public function getLastUserId(): int
	{
		return $this->lastUserId;
	}

	public function getUserIdLimit(): int
	{
		return self::USER_ID_LIMIT;
	}

	/**
	 * @param int[] $userIds
	 */
	public function provide(array $userIds): EntityCollection
	{
		Collection::normalizeArrayValuesByInt($userIds, false);

		$this->lastUserId = $userIds === [] ? 0 : max($userIds);

		$collection = new EntityCollection();
		if ($userIds === [])
		{
			return $collection;
		}

		try
		{
			if ($this->getBookingTool()->isDisabled())
			{
				return $collection;
			}

			$total = $this->getCreatedBookingCountRepository()
				->getCountOfNotDeletedCreatedInPeriod($this->from, $this->to)
			;
			if ($total <= 0)
			{
				return $collection;
			}

			$recipientIds = $this->getIntranetUserFilter()->filter($userIds);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($userIds, $exception);

			return $collection;
		}

		foreach ($recipientIds as $userId)
		{
			$collection->add(new Summary($userId, self::METRIC_CREATED_BOOKINGS, $total));
		}

		return $collection;
	}

	/**
	 * @param list<int> $userIds
	 */
	private function logFailure(array $userIds, \Throwable $exception): void
	{
		try
		{
			$this->getLogger()->error('Booking: failed to provide the annual summary', [
				'firstUserId' => min($userIds),
				'lastUserId' => max($userIds),
				'from' => $this->from->format('Y-m-d'),
				'to' => $this->to->format('Y-m-d'),
				'exception' => $exception,
			]);
		}
		catch (\Throwable)
		{
		}
	}

	private function getBookingTool(): BookingTool
	{
		return $this->bookingTool ??= Container::getIntranetBookingTool();
	}

	private function getCreatedBookingCountRepository(): CreatedBookingCountRepositoryInterface
	{
		return $this->createdBookingCountRepository ??= ServiceLocator::getInstance()->get(
			CreatedBookingCountRepositoryInterface::class,
		);
	}

	private function getIntranetUserFilter(): IntranetUserFilter
	{
		return $this->intranetUserFilter ??= ServiceLocator::getInstance()->get(IntranetUserFilter::class);
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())
			->createById(self::LOGGER_ID, isCheckEnabledFromRegistry: false)
			?? new NullLogger()
		;
	}
}
