<?php

declare(strict_types=1);

namespace Bitrix\Booking\Provider;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Integration\Catalog\SkuDataLoader;
use Bitrix\Booking\Internals\Integration\Crm\DataLoader\ProductRowDataLoader;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\FilterInterface;
use DateTimeImmutable;

class MoneyStatisticsProvider
{
	private BookingRepositoryInterface $bookingRepository;
	private SkuDataLoader $skuDataLoader;
	private ProductRowDataLoader $productRowDataLoader;

	public function __construct(
		BookingRepositoryInterface|null $bookingRepository = null,
		SkuDataLoader|null $skuDataLoader = null,
		ProductRowDataLoader|null $productRowDataLoader = null,
	)
	{
		$this->bookingRepository = $bookingRepository ?? Container::getBookingRepository();
		$this->skuDataLoader = $skuDataLoader ?? Container::getSkuDataLoader();
		$this->productRowDataLoader = $productRowDataLoader ?? Container::getProductRowDataLoader();
	}

	/**
	 * $userId is decorative: the repository does not use it and the catalog access gate looks at the
	 * current user. Kept to leave the callers untouched.
	 */
	public function get(int $userId): array
	{
		$todayStart = (new DateTimeImmutable('today'))->setTime(0, 0, 0);
		$todayEnd = (new DateTimeImmutable('today'))->setTime(23, 59, 59);

		$firstDateOfThisMonth = (new DateTimeImmutable('first day of this month'))->setTime(0, 0, 0);
		$lastDateOfThisMonth = (new DateTimeImmutable('last day of this month'))->setTime(23, 59, 59);

		return [
			'today' => $this->getMoneyStatistics($this->createPeriodFilter($todayStart, $todayEnd)),
			'month' => $this->getMoneyStatistics(
				$this->createPeriodFilter($firstDateOfThisMonth, $lastDateOfThisMonth),
			),
		];
	}

	private function createPeriodFilter(DateTimeImmutable $from, DateTimeImmutable $to): BookingFilter
	{
		return new BookingFilter([
			'WITHIN' => [
				'DATE_FROM' => $from->getTimestamp() - \CTimeZone::GetOffset(),
				'DATE_TO' => $to->getTimestamp() - \CTimeZone::GetOffset(),
			],
			'VISIT_STATUS' => [
				Entity\Booking\BookingVisitStatus::Visited->value,
				Entity\Booking\BookingVisitStatus::Unknown->value,
			],
		]);
	}

	private function getMoneyStatistics(FilterInterface $filter): array
	{
		$usageRows = $this->bookingRepository->getSkuUsage($filter);
		if (empty($usageRows))
		{
			return [];
		}

		$catalogData = $this->skuDataLoader->getPricesBySkuIds($this->extractSkuIds($usageRows));
		$productRowPrices = $this->productRowDataLoader->getPricesByProductRowIds(
			$this->extractProductRowIds($usageRows),
		);
		$crmBaseCurrencyId = empty($productRowPrices)
			? null
			: $this->productRowDataLoader->getBaseCurrencyId()
		;

		$result = [];
		foreach ($usageRows as $usageRow)
		{
			[$price, $currencyId] = $this->resolvePrice(
				$usageRow,
				$catalogData,
				$productRowPrices,
				$crmBaseCurrencyId,
			);

			if (!isset($result[$currencyId]))
			{
				$result[$currencyId] = [
					'opportunity' => 0,
					'currencyId' => $currencyId,
				];
			}

			$result[$currencyId]['opportunity'] += ($price ?? 0) * $usageRow['count'];
		}

		return array_values(
			array_map(static fn (array $item): array => [
				'currencyId' => $item['currencyId'],
				'opportunity' => $item['opportunity'],
			], $result)
		);
	}

	/**
	 * Price and currency of a single sku usage row: the catalog price of the service, and the
	 * deal product row price on top of it where such a row is bound to the service.
	 *
	 * @param array{skuId: int, productRowId: int|null, count: int} $usageRow
	 * @param array<int, array{price: float|null, currencyId: string|null}> $catalogData
	 * @param array<int, float> $productRowPrices
	 * @return array{0: float|null, 1: string|null}
	 */
	private function resolvePrice(
		array $usageRow,
		array $catalogData,
		array $productRowPrices,
		string|null $crmBaseCurrencyId,
	): array
	{
		$price = $catalogData[$usageRow['skuId']]['price'] ?? null;
		$currencyId = $catalogData[$usageRow['skuId']]['currencyId'] ?? null;

		$productRowId = $usageRow['productRowId'];
		if ($productRowId && isset($productRowPrices[$productRowId]))
		{
			$price = $productRowPrices[$productRowId];
			if (!$currencyId)
			{
				$currencyId = $crmBaseCurrencyId;
			}
		}

		return [$price, $currencyId];
	}

	/**
	 * @param array<int, array{skuId: int, productRowId: int|null, count: int}> $usageRows
	 * @return int[]
	 */
	private function extractSkuIds(array $usageRows): array
	{
		return array_map(static fn (array $usageRow): int => $usageRow['skuId'], $usageRows);
	}

	/**
	 * @param array<int, array{skuId: int, productRowId: int|null, count: int}> $usageRows
	 * @return int[]
	 */
	private function extractProductRowIds(array $usageRows): array
	{
		$productRowIds = [];
		foreach ($usageRows as $usageRow)
		{
			if ($usageRow['productRowId'])
			{
				$productRowIds[] = $usageRow['productRowId'];
			}
		}

		return $productRowIds;
	}
}
