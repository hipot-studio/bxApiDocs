<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\Date;

/**
 * The totals of the steps ({@see DeliveryCounts::totals()}), each over the window of its step
 * ({@see \Bitrix\StaffTrack\Internal\Repository\Delivery\DeliveryCounterRepository::stepWindow()}), kept for the whole
 * portal by the day taken for today: they are one for every user of that day. A change of the deliveries cleans them
 * ({@see \Bitrix\StaffTrack\Public\Services\Delivery\DeliveriesMenuCounter::requestRefresh()}), the pass it requests
 * counts them anew ({@see \Bitrix\StaffTrack\Public\Services\Delivery\DeliveriesMenuCounter::refreshActive()}), and
 * the lifetime bounds the age of totals that a writer without the notice left behind.
 *
 * @phpstan-import-type StepCounts from DeliveryCounts
 */
class DeliveryCountsCache
{
	private const TTL = 600;
	private const DIR = '/stafftrack/delivery_counts';
	private const ENTRY_ID_PREFIX = 'totals_';
	private const DATE_FORMAT = 'Y-m-d';

	/**
	 * @return StepCounts
	 */
	public function totals(Date $today): array
	{
		return $this->load($today) ?? $this->refreshTotals($today);
	}

	/**
	 * Counts the totals of the day anew and keeps them over the ones kept before.
	 *
	 * @return StepCounts
	 */
	public function refreshTotals(Date $today): array
	{
		$totals = $this->counts()->totals($today);
		$this->store($today, $totals);

		return $totals;
	}

	/**
	 * Drops the totals of every day.
	 */
	public function clean(): void
	{
		$this->cache()->cleanDir(self::DIR);
	}

	protected function counts(): DeliveryCounts
	{
		return new DeliveryCounts();
	}

	protected function cache(): Cache
	{
		return Cache::createInstance();
	}

	/**
	 * @return StepCounts|null null when the day has no totals kept or they are not of the form written
	 */
	private function load(Date $today): ?array
	{
		$cache = $this->cache();
		if (!$cache->initCache(self::TTL, $this->entryId($today), self::DIR))
		{
			return null;
		}

		$totals = $cache->getVars();
		if (!is_array($totals))
		{
			return null;
		}

		$result = DeliveryCounts::ZERO;
		foreach (array_keys(DeliveryCounts::ZERO) as $step)
		{
			if (!is_int($totals[$step] ?? null))
			{
				return null;
			}
			$result[$step] = $totals[$step];
		}

		return $result;
	}

	/**
	 * @param StepCounts $totals
	 */
	private function store(Date $today, array $totals): void
	{
		$cache = $this->cache();
		$cache->noOutput();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::TTL, $this->entryId($today), self::DIR))
		{
			$cache->endDataCache($totals);
		}
	}

	private function entryId(Date $today): string
	{
		return self::ENTRY_ID_PREFIX . $today->format(self::DATE_FORMAT);
	}
}
