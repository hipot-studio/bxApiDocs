<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Limiter;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Enum\LimitPeriod;
use Bitrix\AiAssistant\Core\Repository\QueryLimitRepository;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\Main\DI\ServiceLocator;

class QueryLimiter
{
	protected QueryLimitRepository $queryLimitRepository;
	protected QueryLimitManager $queryLimitManager;
	protected BaasQueryService $baasQueryService;
	protected AiLimitPolicyService $aiLimitPolicyService;

	/**
	 * @var LimitPeriod[] List of limit periods to check for queries.
	 */
	public array $queryLimitsForCheck = [LimitPeriod::Day];

	public function __construct(
		QueryLimitRepository $queryLimitRepository,
		QueryLimitManager $queryLimitManager,
		BaasQueryService $baasQueryService,
		?AiLimitPolicyService $aiLimitPolicyService = null,
	)
	{
		$this->queryLimitRepository = $queryLimitRepository;
		$this->queryLimitManager = $queryLimitManager;
		$this->baasQueryService = $baasQueryService;
		$this->aiLimitPolicyService = $aiLimitPolicyService ?? new AiLimitPolicyService();
	}

	public function isBaasHasActivePackage()
	{
		return $this->baasQueryService->isAvailable()
			&& $this->baasQueryService->isBaasHasActivePackage();
	}

	public function canMakeQuery(int $userId): bool
	{
		return $this->evaluateQueryPermission($userId) === null;
	}

	public function evaluateQueryPermission(int $userId): ?string
	{
		$period = $this->getExceededPeriod($userId);
		if ($period !== null)
		{
			$this->getAnalyticsService()->sendMartaQueryLimitEvent($period, $userId);
		}

		return $period;
	}

	/** Checks the current quota without consuming requests or publishing analytics. */
	public function isQueryAvailable(int $userId): bool
	{
		return $userId > 0
			&& $this->getExceededPeriod($userId) === null
			&& $this->aiLimitPolicyService->canConsumeSharedMonthly($userId, 1) !== false;
	}

	private function getExceededPeriod(int $userId): ?string
	{
		$policyMode = $this->aiLimitPolicyService->getMode();
		if (
			$policyMode === AiLimitPolicyService::MODE_UNLIMITED
			|| $policyMode === AiLimitPolicyService::MODE_MONTHLY_POOL
		)
		{
			return null;
		}

		if ($policyMode === AiLimitPolicyService::MODE_DAILY_ONLY)
		{
			$limit = $this->aiLimitPolicyService->getAgentDailyLimit();
			if ($limit !== null)
			{
				$currentCount = $this->queryLimitRepository->getQueryCountForPeriod(LimitPeriod::Day, $userId);
				if ($currentCount >= $limit)
				{
					return LimitPeriod::Day->value;
				}

				return null;
			}
		}

		if (
			$this->isSubscriptionModeAvailable()
			&& $this->baasQueryService->isAvailable()
			&& $this->baasQueryService->isBaasHasActivePackage()
		)
		{
			if (!$this->baasQueryService->canConsume(1))
			{
				return 'baas';
			}

			return null;
		}

		foreach ($this->queryLimitsForCheck as $period)
		{
			if (!$this->canMakeQueryForPeriod($period, $userId))
			{
				return $period->value;
			}
		}

		return null;
	}

	public function canMakeQueryForPeriod(LimitPeriod $period, int $userId): bool
	{
		$currentCount = $this->queryLimitRepository->getQueryCountForPeriod($period, $userId);
		$limit = $this->queryLimitManager->getQueryLimitForPeriod($period);

		return $currentCount < $limit;
	}

	public function isBaasAvailable(): bool
	{
		return $this->baasQueryService->isAvailable();
	}

	public function isMarketAvailable(): bool
	{
		return $this->baasQueryService->isMarketAvailable();
	}

	/**
	 * @throws \Exception
	 */
	public function recordQuery(int $userId): bool
	{
		$policyMode = $this->aiLimitPolicyService->getMode();
		$isNewPolicyMode = in_array(
			$policyMode,
			[
				AiLimitPolicyService::MODE_UNLIMITED,
				AiLimitPolicyService::MODE_MONTHLY_POOL,
				AiLimitPolicyService::MODE_DAILY_ONLY,
			],
			true,
		);
		if (
			!$isNewPolicyMode
			&& $this->isSubscriptionModeAvailable()
			&& $this->baasQueryService->isBaasHasActivePackage()
		)
		{
			return $this->baasQueryService->consume(1);
		}

		foreach ($this->queryLimitsForCheck as $period)
		{
			$this->queryLimitRepository->recordQuery($userId, $period);
		}

		return true;
	}

	public function getAnalyticsService(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}

	protected function isSubscriptionModeAvailable(): bool
	{
		return !PortalDetails::isBox()
			&& Feature::getInstance()->isBitrixGptV2Available();
	}
}
