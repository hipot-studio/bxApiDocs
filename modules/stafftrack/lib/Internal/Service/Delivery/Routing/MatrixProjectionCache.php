<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\MatrixRepository;

/**
 * A versioned matrix is shared between worker invocations. Only the blocks with departure points of the
 * selected route are loaded. Access to the road network is stored separately because it uses all points.
 *
 * @phpstan-import-type DecodedMatrix from MatrixRepository
 */
final class MatrixProjectionCache
{
	private const TTL = 120;
	private const ROWS_PER_BLOCK = 8;
	private const SLOT_COUNT = 16;
	private const CACHE_DIR = '/stafftrack/delivery/matrix-projection';

	private readonly string $key;
	private readonly string $slot;

	public function __construct(Date $date, string $mode)
	{
		$this->key = $date->format('Y-m-d') . ':' . $mode;
		$this->slot = (string)(hexdec(substr(md5($this->key), 0, 2)) % self::SLOT_COUNT);
	}

	/**
	 * @param array<string, true> $selected
	 * @return DecodedMatrix|null
	 */
	public function read(string $version, array $selected): ?array
	{
		$fingerprint = $this->key . ':' . $version;
		$meta = $this->get($this->slot, $fingerprint);
		if ($meta === null)
		{
			return null;
		}

		$blocks = [];
		foreach (array_intersect_key($meta['keys'], $selected) as $index)
		{
			$blocks[intdiv($index, self::ROWS_PER_BLOCK)] = true;
		}

		$seconds = $meters = [];
		foreach (array_keys($blocks) as $index)
		{
			$block = $this->get($this->slot . ':' . $index, $fingerprint);
			if ($block === null)
			{
				return null;
			}

			$seconds += $block['seconds'];
			$meters += $block['meters'];
		}

		return [...$meta, 'seconds' => $seconds, 'meters' => $meters];
	}

	/** @param DecodedMatrix $data */
	public function write(string $version, array $data): void
	{
		if (count($data['keys']) > MatrixService::MAX_PLACES)
		{
			return;
		}

		$fingerprint = $this->key . ':' . $version;
		$seconds = array_chunk($data['seconds'], self::ROWS_PER_BLOCK, true);
		$meters = array_chunk($data['meters'], self::ROWS_PER_BLOCK, true);
		foreach ($seconds as $index => $rows)
		{
			$this->put($this->slot . ':' . $index, $fingerprint, ['seconds' => $rows, 'meters' => $meters[$index]]);
		}

		$this->put($this->slot, $fingerprint, [
			'keys' => $data['keys'],
			'places' => $data['places'],
			'ways' => $data['ways'] ?? [],
		]);
	}

	private function get(string $slot, string $fingerprint): ?array
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache(self::TTL, $slot, self::CACHE_DIR))
		{
			return null;
		}

		$entry = $cache->getVars();

		return ($entry['fingerprint'] ?? null) === $fingerprint ? $entry['payload'] : null;
	}

	private function put(string $slot, string $fingerprint, array $payload): void
	{
		$cache = Cache::createInstance();
		$cache->noOutput();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::TTL, $slot, self::CACHE_DIR))
		{
			$cache->endDataCache(['fingerprint' => $fingerprint, 'payload' => $payload]);
		}
	}
}
