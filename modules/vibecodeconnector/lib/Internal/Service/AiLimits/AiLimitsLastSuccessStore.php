<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\DateTime;

/** Isolated history; callers serialize winner updates with the scope lock. */
final class AiLimitsLastSuccessStore
{
	public const TTL = 86400;

	public function __construct(private readonly string $dir = AiLimitsCache::DIR)
	{
	}

	public function read(string $scopeKey): ?array
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache(self::TTL, 'history_' . $scopeKey, $this->dir))
		{
			return null;
		}
		$entry = $cache->getVars();
		$now = (new DateTime())->getTimestamp();
		$actualAt = PlatformDate::parse($entry['actualAt'] ?? null);
		if (!is_array($entry) || ($entry['expiresAt'] ?? 0) <= $now
			|| $actualAt === null || $actualAt->getTimestamp() + self::TTL <= $now)
		{
			return null;
		}
		unset($entry['expiresAt']);

		return $entry;
	}

	public function write(string $scopeKey, array $entry, DateTime $source): void
	{
		$expiresAt = $source->getTimestamp() + self::TTL;
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::TTL, 'history_' . $scopeKey, $this->dir))
		{
			$cache->endDataCache($entry + ['expiresAt' => $expiresAt]);
		}
	}
}
