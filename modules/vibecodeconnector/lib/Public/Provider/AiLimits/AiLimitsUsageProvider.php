<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider\AiLimits;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalMemberId;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsRateLimit;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsClient;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsReader;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsUsageCache;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\CompanyUsage;
use Bitrix\Vibecodeconnector\Public\Service\AiLimits\AiLimitsAccessService;

class AiLimitsUsageProvider
{
	public function __construct(
		private readonly AiLimitsAccessService $access = new AiLimitsAccessService(),
		private ?AiLimitsViewProvider $viewProvider = null,
		private ?AiLimitsReader $reader = null,
		private ?AiLimitsClient $client = null,
		private readonly AiLimitsUsageCache $cache = new AiLimitsUsageCache(),
		private readonly PortalMemberId $memberId = new PortalMemberId(),
		private readonly ?DateTime $now = null,
	)
	{
	}

	/** Authorize the current employee before reading the same window projection as the company page. */
	public function authorizeWindow(string $id): array
	{
		$access = $this->access->authorizeCompany();
		if (!in_array($id, ['day', 'week', 'month'], true))
		{
			throw new \InvalidArgumentException('Invalid company usage window.');
		}
		$viewProvider = $this->viewProvider ??= new AiLimitsViewProvider(
			$this->reader ??= ServiceLocator::getInstance()->get(AiLimitsReader::class),
		);
		$view = $viewProvider->forCompany($access['actorId']);
		if ($view->availability === 'unavailable')
		{
			return [];
		}
		foreach ($view->windows as $window)
		{
			if (($window['id'] ?? null) === $id && ($window['status'] ?? null) !== 'unavailable'
				&& ($window['usedPercent'] ?? null) !== null)
			{
				return [
					'windowId' => $id,
					'availability' => $view->availability,
					'version' => $view->version,
					'resetAt' => $window['resetAt'] ?? null,
				];
			}
		}

		return [];
	}

	public function forCompany(string $id, bool $refresh = false): CompanyUsage
	{
		$company = $this->authorizeWindow($id);
		if ($company === [])
		{
			return CompanyUsage::unavailable($id);
		}
		$capture = null;
		$refreshAttempted = false;
		try
		{
			$portal = $this->memberId->get();
			if ($portal === null || trim($portal) === '')
			{
				return CompanyUsage::unavailable($id);
			}
			$capture = $this->cache->capture($portal, $id, $company);
			$cached = $refresh ? null : $this->cache->read($capture);
			if ($cached !== null)
			{
				return $this->cache->isCurrent($capture) ? $cached : CompanyUsage::unavailable($id);
			}
			if ($this->cache->isPaused($portal))
			{
				return $this->fallback($id, $capture);
			}
			if (!$this->cache->isCurrent($capture))
			{
				return CompanyUsage::unavailable($id);
			}
			$client = $this->client ??= new AiLimitsClient((new BaseEndpointProvider())->getBaseUrl());
			$refreshAttempted = $refresh;
			$result = $client->fetchUsage($portal, $id);
			$receivedAt = $this->now();
			if (!$this->cache->isCurrent($capture))
			{
				$usage = CompanyUsage::unavailable($id);

				return $refreshAttempted && !$result->isSuccess() ? $usage->withRefreshStatus('error') : $usage;
			}
			if (!$result->isSuccess())
			{
				foreach ($result->getErrors() as $error)
				{
					if ($error->getCode() === 'RATE_LIMITED')
					{
						$this->cache->pause($portal, AiLimitsRateLimit::retryAfterSeconds($error->getCustomData()));
					}
				}

				return $this->fallback($id, $capture, $refreshAttempted);
			}
			$usage = CompanyUsage::fromPlatformData($result->getData(), $id, $receivedAt);
			if ($usage->availability === 'unavailable')
			{
				return $this->fallback($id, $capture, $refreshAttempted);
			}

			$accepted = $this->cache->storeIfCurrent($capture, $usage, $receivedAt) ?? CompanyUsage::unavailable($id);

			return $refreshAttempted && $accepted === $usage ? $accepted->withRefreshStatus('success') : $accepted;
		}
		catch (\Throwable)
		{
			return $this->fallback($id, $capture, $refreshAttempted);
		}
	}

	private function fallback(string $id, ?array $capture, bool $refreshFailed = false): CompanyUsage
	{
		$usage = null;
		try
		{
			$usage = $capture === null ? null : $this->cache->read($capture);
		}
		catch (\Throwable)
		{
		}
		$usage ??= CompanyUsage::unavailable($id);

		return $refreshFailed ? $usage->withRefreshStatus('error') : $usage;
	}

	private function now(): DateTime
	{
		return $this->now !== null ? clone $this->now : new DateTime();
	}
}
