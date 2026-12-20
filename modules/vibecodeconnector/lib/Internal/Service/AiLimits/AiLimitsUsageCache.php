<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\CompanyUsage;

/** Usage has no producer version; its marker and company context only fence local invalidations. */
class AiLimitsUsageCache
{
	public const DIR = AiLimitsCache::DIR . 'usage/';
	private const MARKER_TTL = 86400;

	public function __construct(
		private readonly AiLimitsCache $companyCache = new AiLimitsCache(),
		private readonly string $dir = self::DIR,
		private readonly ?DateTime $now = null,
	)
	{
	}

	public function capture(string $portal, string $windowId, array $company): array
	{
		$marker = $this->load('marker')['value'] ?? null;
		if ($marker === null && $this->lockPortal($portal))
		{
			try
			{
				$marker = $this->load('marker')['value'] ?? null;
				if ($marker === null)
				{
					$this->rotateMarker();
					$marker = $this->load('marker')['value'] ?? null;
				}
			}
			finally
			{
				$this->unlockPortal($portal);
			}
		}

		$capture = [
			'portal' => $portal,
			'windowId' => $windowId,
			'marker' => $marker,
			'companyToken' => $this->companyCache->portalRequestToken(),
			'company' => $company,
			'startedAt' => $this->timestamp(),
		];
		$capture['cacheable'] = $this->cacheable($capture);

		return $capture;
	}

	public function read(array $capture): ?CompanyUsage
	{
		$entry = $this->load($this->entryKey($capture));
		if (!$this->matches($entry, $capture))
		{
			return null;
		}

		$this->barrier('read');
		if (!$this->cacheable($capture) || !$this->isCurrent($capture))
		{
			return null;
		}

		return $this->restore($entry['usage'], $capture['windowId']);
	}

	public function storeIfCurrent(
		array $capture, CompanyUsage $usage, ?DateTime $receivedAt = null,
	): ?CompanyUsage
	{
		if (!$this->isCurrent($capture))
		{
			return null;
		}
		if ($usage->availability === 'unavailable' || !$this->cacheable($capture)
			|| !$this->lockPortal($capture['portal']))
		{
			return $this->isCurrent($capture) ? $usage : null;
		}
		try
		{
			if (!$this->isCurrent($capture) || !$this->cacheable($capture))
			{
				return null;
			}
			$receivedAt ??= $this->now();
			$received = (float)$receivedAt->format('U.u');
			$existing = $this->load($this->entryKey($capture));
			if ($this->matches($existing, $capture) && ($existing['receivedAt'] ?? 0) > $received)
			{
				return $this->isCurrent($capture) ? $this->restore($existing['usage'], $capture['windowId']) : null;
			}
			$resetAt = PlatformDate::parse($capture['company']['resetAt']);
			$expires = min($receivedAt->getTimestamp() + AiLimitsCache::TTL, $resetAt->getTimestamp());
			$this->barrier('store');
			if (!$this->isCurrent($capture))
			{
				return null;
			}
			$this->store($this->entryKey($capture), [
				'usage' => $usage->toArray(),
				'receivedAt' => $received,
				'expiresAt' => $expires,
				'marker' => $capture['marker'],
				'company' => $capture['company'],
			], max(1, $expires - $this->timestamp()));
			$this->barrier('stored');

			return $this->isCurrent($capture) && $this->cacheable($capture) ? $usage : null;
		}
		finally
		{
			$this->unlockPortal($capture['portal']);
		}
	}

	public function isCurrent(array $capture): bool
	{
		$version = $capture['company']['version'] ?? null;

		return $this->timestamp() - $capture['startedAt'] < 2 * AiLimitsCache::TTL
			&& (!is_int($version) || $this->companyCache->isVersionCurrent('portal', $version))
			&& (!$capture['cacheable'] || $this->cacheable($capture))
			&& $this->companyCache->isPortalRequestCurrent($capture['companyToken'])
			&& ($capture['marker'] ?? null) === ($this->load('marker')['value'] ?? null);
	}

	public function invalidate(): void
	{
		$locked = $this->lockPortal('', 2);
		try
		{
			// Rotate even after a timeout, so an in-flight writer cannot revive an old entry.
			$this->rotateMarker();
		}
		finally
		{
			if ($locked)
			{
				$this->unlockPortal('');
			}
		}
	}

	public function pause(string $portal, int $seconds): void
	{
		$key = $this->pauseKey($portal);
		$this->companyCache->pause($key, max($seconds, $this->companyCache->remainingPauseSeconds($key) ?? 0));
	}

	public function isPaused(string $portal): bool
	{
		return $this->companyCache->isPaused($this->pauseKey($portal));
	}

	private function cacheable(array $capture): bool
	{
		$company = $capture['company'];
		if (!is_string($capture['marker']) || ($company['availability'] ?? null) !== 'fresh'
			|| !is_int($company['version'] ?? null))
		{
			return false;
		}
		$resetAt = PlatformDate::parse($company['resetAt'] ?? null);
		if ($resetAt === null || PlatformDate::compare($resetAt, $this->now()) <= 0)
		{
			return false;
		}
		$snapshot = $this->companyCache->getSnapshot('portal');
		if ($snapshot['availability'] !== 'fresh' || $snapshot['version'] !== $company['version'])
		{
			return false;
		}
		foreach ($snapshot['payload']['windows'] ?? [] as $window)
		{
			if (($window['id'] ?? null) === $capture['windowId'])
			{
				$boundary = PlatformDate::parse($window['resetAt'] ?? null);

				return $boundary !== null && PlatformDate::compare($boundary, $resetAt) === 0;
			}
		}

		return false;
	}

	private function matches(?array $entry, array $capture): bool
	{
		return $entry !== null && ($entry['marker'] ?? null) === $capture['marker']
			&& ($entry['company'] ?? null) === $capture['company'] && is_array($entry['usage'] ?? null);
	}

	private function restore(array $data, string $windowId): CompanyUsage
	{
		return CompanyUsage::fromPlatformData($data, $windowId, $this->now());
	}

	private function rotateMarker(): void
	{
		$this->store('marker', [
			'value' => bin2hex(random_bytes(16)), 'expiresAt' => $this->timestamp() + self::MARKER_TTL,
		], self::MARKER_TTL);
	}

	private function entryKey(array $capture): string
	{
		return 'usage_' . hash('sha256', $capture['portal']) . '_' . $capture['windowId'];
	}

	private function pauseKey(string $portal): string
	{
		return 'usage_' . hash('sha256', $portal);
	}

	private function load(string $key): ?array
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache(self::MARKER_TTL, $key, $this->dir))
		{
			return null;
		}
		$data = $cache->getVars();

		return is_array($data) && is_int($data['expiresAt'] ?? null)
			&& $data['expiresAt'] > $this->timestamp() ? $data : null;
	}

	private function store(string $key, array $data, int $ttl): void
	{
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache($ttl, $key, $this->dir))
		{
			$cache->endDataCache($data);
		}
	}

	private function now(): DateTime
	{
		return $this->now !== null ? clone $this->now : new DateTime();
	}

	private function timestamp(): int
	{
		return $this->now()->getTimestamp();
	}

	protected function lockPortal(string $portal, int $timeout = 0): bool
	{
		return Application::getConnection()->lock('vibecodeconnector.usage.' . md5($this->dir), $timeout);
	}

	protected function unlockPortal(string $portal): void
	{
		Application::getConnection()->unlock('vibecodeconnector.usage.' . md5($this->dir));
	}

	protected function barrier(string $stage): void
	{
	}
}
