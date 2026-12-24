<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Limiter;

use Bitrix\Main\Data\Cache;

class RateLimiter
{
	protected const MAX_REQUEST = 10;
	protected const TIME_WINDOW = 60;
	private string $cacheDir = '/aiassistant/ratelimit/';

	public function canMakeQuery(string $portalUri): bool
	{
		$key = 'rate_limit_' . md5($portalUri);
		$this->cacheDir = '/aiassistant/ratelimit/' . substr(md5($portalUri),2,2) . '/';
		$now = time();

		$rateData = $this->getRateLimitData($key);

		$windowStart = $now - self::TIME_WINDOW;
		$rateData = array_filter($rateData, static fn($ts) => $ts > $windowStart);

		if (count($rateData) >= self::MAX_REQUEST)
		{
			return false;
		}

		$rateData[] = $now;
		$this->setRateLimitData($key, $rateData);

		return true;
	}

	private function getRateLimitData(string $key): array
	{
		$cache = Cache::createInstance();
		if ($cache->initCache(self::TIME_WINDOW, $key, $this->cacheDir))
		{
			return (array)$cache->getVars();
		}

		return [];
	}

	private function setRateLimitData(string $key, array $data): void
	{
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::TIME_WINDOW, $key, $this->cacheDir))
		{
			$cache->endDataCache($data);
		}
	}
}
