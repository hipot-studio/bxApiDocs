<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository;

use Bitrix\Booking\Internals\Repository\ORM\CreatedBookingCountRepository;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\Date;

class CachedCreatedBookingCountRepository implements CreatedBookingCountRepositoryInterface
{
	public const TTL = 604800;

	private const CACHE_DIR = '/booking/annual_summary';
	private const CACHE_ID_PREFIX = 'created_bookings_v1_';

	public function __construct(
		private readonly CreatedBookingCountRepository $repository,
	)
	{
	}

	public function getCountOfNotDeletedCreatedInPeriod(Date $from, Date $to): int
	{
		$cacheId = $this->getCacheId($from, $to);
		$cache = $this->createCache();
		$cache->noOutput();

		if ($cache->initCache(self::TTL, $cacheId, self::CACHE_DIR))
		{
			$total = $cache->getVars();
			if ($this->isValidTotal($total))
			{
				return $total;
			}

			$cache->clean($cacheId, self::CACHE_DIR);
		}

		if (!$cache->startDataCache(self::TTL, $cacheId, self::CACHE_DIR))
		{
			$total = $cache->getVars();
			if ($this->isValidTotal($total))
			{
				return $total;
			}
		}

		try
		{
			$total = $this->repository->getCountOfNotDeletedCreatedInPeriod($from, $to);
		}
		catch (\Throwable $exception)
		{
			$cache->abortDataCache();

			throw $exception;
		}

		$cache->endDataCache($total);

		return $total;
	}

	public function clear(Date $from, Date $to): void
	{
		Cache::createInstance()->clean($this->getCacheId($from, $to), self::CACHE_DIR);
	}

	protected function createCache(): Cache
	{
		return Cache::createInstance();
	}

	private function isValidTotal(mixed $total): bool
	{
		return is_int($total) && $total >= 0;
	}

	private function getCacheId(Date $from, Date $to): string
	{
		return self::CACHE_ID_PREFIX . $from->format('Y-m-d') . '_' . $to->format('Y-m-d');
	}
}
