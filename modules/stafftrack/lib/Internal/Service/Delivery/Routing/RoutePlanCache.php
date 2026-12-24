<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Data\Cache;

/**
 * Keeps the last calculated plan for a driver. The providers apply access checks to the current stops after reading it.
 *
 * @phpstan-type ReusablePlan array{plan: DriverPlan, from: ?int, to: ?int}
 */
final class RoutePlanCache
{
	private const DIR = '/stafftrack/delivery_route_plan';
	private const TTL = 120;

	public function get(string $id, string $version, ?int $notBefore): ?DriverPlan
	{
		$cache = Cache::createInstance();
		$cache->noOutput();
		if (!$cache->initCache(self::TTL, $id, self::DIR))
		{
			return null;
		}

		$entry = $cache->getVars();
		if (
			!is_array($entry)
			|| ($entry['version'] ?? null) !== $version
			|| !is_array($entry['plan'] ?? null)
			|| !is_int($entry['expires'] ?? null)
			|| $entry['expires'] <= time()
		)
		{
			return null;
		}

		$from = $entry['from'] ?? null;
		$to = $entry['to'] ?? null;
		$isCurrent = $notBefore === null
			? $from === null && $to === null
			: is_int($from) && is_int($to) && $notBefore >= $from && $notBefore <= $to
		;
		if (!$isCurrent)
		{
			return null;
		}

		$plan = $entry['plan'];
		if (!is_array($plan['stops'] ?? null) || !is_array($plan['bases'] ?? null))
		{
			return null;
		}

		try
		{
			$plan['stops'] = array_map(static fn (array $stop): StopPlan => new StopPlan(...$stop), $plan['stops']);
			$plan['bases'] = array_map(static fn (array $base): BasePlan => new BasePlan(...$base), $plan['bases']);

			return new DriverPlan(...$plan);
		}
		catch (\Error)
		{
			return null;
		}
	}

	/** @param ReusablePlan $entry */
	public function put(string $id, string $version, array $entry): void
	{
		$cache = Cache::createInstance();
		$cache->noOutput();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::TTL, $id, self::DIR))
		{
			$plan = get_object_vars($entry['plan']);
			$plan['stops'] = array_map(get_object_vars(...), $entry['plan']->stops);
			$plan['bases'] = array_map(get_object_vars(...), $entry['plan']->bases);
			$cache->endDataCache([
				'version' => $version,
				'expires' => time() + self::TTL,
				'from' => $entry['from'],
				'to' => $entry['to'],
				'plan' => $plan,
			]);
		}
	}
}
