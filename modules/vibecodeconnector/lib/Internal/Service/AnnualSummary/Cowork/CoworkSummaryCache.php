<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork;

use Bitrix\Main\Data\ManagedCache;

final class CoworkSummaryCache
{
	public const TTL = 3600;

	private const DIRECTORY = 'vibecodeconnector_cowork_summary';
	private const KEY_PREFIX = 'vibecodeconnector_cowork_success_';

	private readonly \Closure $createManagedCache;
	private readonly \Closure $now;

	public function __construct(?\Closure $createManagedCache = null, ?\Closure $now = null)
	{
		$this->createManagedCache = $createManagedCache ?? static fn (): ManagedCache => new ManagedCache();
		$this->now = $now ?? static fn (): int => time();
	}

	public function get(int $year, array $userIds): ?array
	{
		$value = ($this->createManagedCache)()->getImmediate(self::TTL, $this->key($year), self::DIRECTORY);
		if (!$this->isValidStoredValue($value) || ($this->now)() - $value['storedAt'] >= self::TTL)
		{
			return null;
		}

		$countersByUser = [];
		foreach ($value['users'] as $userId => $triple)
		{
			$counters = $this->tripleToCounters($triple);
			if ($counters === null)
			{
				return null;
			}

			$countersByUser[$userId] = $counters;
		}

		$rows = [];
		foreach ($userIds as $userId)
		{
			if (array_key_exists($userId, $countersByUser))
			{
				$rows[$userId] = $countersByUser[$userId];
			}
		}

		return $rows;
	}

	public function set(int $year, array $users): void
	{
		$triples = [];
		foreach ($users as $userId => $counters)
		{
			$triples[$userId] = [$counters['activeDays'], $counters['activeMinutes'], $counters['aiRequests']];
		}

		$key = $this->key($year);
		$cache = ($this->createManagedCache)();
		$cache->read(self::TTL, $key, self::DIRECTORY);
		$cache->setImmediate($key, ['storedAt' => ($this->now)(), 'users' => $triples]);
	}

	private function isValidStoredValue(mixed $value): bool
	{
		if (!is_array($value) || !isset($value['storedAt'], $value['users']))
		{
			return false;
		}

		return is_int($value['storedAt']) && is_array($value['users']);
	}

	private function tripleToCounters(mixed $triple): ?array
	{
		if (!is_array($triple) || !array_is_list($triple) || count($triple) !== 3)
		{
			return null;
		}

		[$activeDays, $activeMinutes, $aiRequests] = $triple;
		if (!is_int($activeDays) || !is_int($activeMinutes) || !is_int($aiRequests))
		{
			return null;
		}

		return [
			'activeDays' => $activeDays,
			'activeMinutes' => $activeMinutes,
			'aiRequests' => $aiRequests,
		];
	}

	private function key(int $year): string
	{
		return self::KEY_PREFIX . $year;
	}
}
