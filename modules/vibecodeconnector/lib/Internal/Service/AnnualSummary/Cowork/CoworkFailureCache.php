<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork;

use Bitrix\Main\Data\ManagedCache;

final class CoworkFailureCache
{
	public const FAILURE_LIFETIME = 300;
	public const NO_DATA_LIFETIME = 3600;
	public const STORAGE_TTL = 3600;

	private const DIRECTORY = 'vibecodeconnector_cowork_summary';
	private const KEY_PREFIX = 'vibecodeconnector_cowork_failure_';

	private readonly \Closure $createManagedCache;
	private readonly \Closure $now;

	public function __construct(?\Closure $createManagedCache = null, ?\Closure $now = null)
	{
		$this->createManagedCache = $createManagedCache ?? static fn (): ManagedCache => new ManagedCache();
		$this->now = $now ?? static fn (): int => time();
	}

	public function isAlive(int $year): bool
	{
		$value = ($this->createManagedCache)()->getImmediate(self::STORAGE_TTL, $this->key($year), self::DIRECTORY);
		if (!$this->isValidRecord($value))
		{
			return false;
		}

		return ($this->now)() - $value['failedAt'] < $value['lifetime'];
	}

	public function write(int $year, int $lifetime = self::FAILURE_LIFETIME): void
	{
		$key = $this->key($year);
		$cache = ($this->createManagedCache)();
		$cache->read(self::STORAGE_TTL, $key, self::DIRECTORY);
		$cache->setImmediate($key, ['failedAt' => ($this->now)(), 'lifetime' => $lifetime]);
	}

	private function isValidRecord(mixed $value): bool
	{
		if (!is_array($value) || !is_int($value['failedAt'] ?? null))
		{
			return false;
		}

		return in_array($value['lifetime'] ?? null, [self::FAILURE_LIFETIME, self::NO_DATA_LIFETIME], true);
	}

	private function key(int $year): string
	{
		return self::KEY_PREFIX . $year;
	}
}
