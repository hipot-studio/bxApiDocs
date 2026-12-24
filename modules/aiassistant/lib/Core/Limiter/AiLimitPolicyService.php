<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Limiter;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

class AiLimitPolicyService
{
	public const MODE_TRANSITION = 'transition';
	public const MODE_UNLIMITED = 'unlimited';
	public const MODE_MONTHLY_POOL = 'monthly_pool';
	public const MODE_DAILY_ONLY = 'daily_only';

	private const AI_FACADE_CLASS = 'Bitrix\\AI\\Facade\\Bitrix24';
	private const SHARED_MONTHLY_POOL_SERVICE_CLASS = 'Bitrix\\AI\\Limiter\\SharedMonthlyPoolService';
	private const LOGGER_ID = 'aiassistant.limiter.ai_limit_policy';

	private readonly LoggerInterface $logger;
	private bool $policyResolved = false;
	private ?string $mode = null;
	private ?int $agentDailyLimit = null;
	private ?int $monthlyPoolLimit = null;
	private ?object $sharedMonthlyPoolService = null;

	public function __construct(?LoggerInterface $logger = null)
	{
		$this->logger = $logger ?? $this->createLogger();
	}

	/**
	 * Returns the compatible active policy mode, or null for the legacy path.
	 *
	 * @return string|null
	 */
	public function getMode(): ?string
	{
		if (!$this->policyResolved)
		{
			$this->resolvePolicy();
		}

		return $this->mode;
	}

	/**
	 * Returns the agent daily limit resolved together with the policy.
	 *
	 * @return int|null
	 */
	public function getAgentDailyLimit(): ?int
	{
		$this->getMode();

		return $this->agentDailyLimit;
	}

	/**
	 * Returns the shared monthly pool limit resolved together with the policy.
	 *
	 * @return int|null
	 */
	public function getMonthlyPoolLimit(): ?int
	{
		$this->getMode();

		return $this->monthlyPoolLimit;
	}

	/** Null preserves the legacy path when no monthly policy is active. */
	public function canConsumeSharedMonthly(int $userId, int $cost): ?bool
	{
		if ($this->getMode() !== self::MODE_MONTHLY_POOL || $this->monthlyPoolLimit === null)
		{
			return null;
		}

		try
		{
			$result = $this->getSharedMonthlyPoolService()?->canConsumeSharedMonthly(
				$userId,
				$cost,
				$this->monthlyPoolLimit,
			);

			return is_bool($result) ? $result : false;
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to check the shared monthly AI pool.', [
				'userId' => $userId,
				'exception' => $exception,
			]);

			return false;
		}
	}

	/**
	 * Reserves units in the shared monthly pool.
	 *
	 * @param int $userId User identifier.
	 * @param int $cost Units to reserve.
	 * @return bool|null False means exhausted or unavailable after activation; null means legacy mode.
	 */
	public function tryConsumeSharedMonthly(int $userId, int $cost): ?bool
	{
		if ($this->getMode() !== self::MODE_MONTHLY_POOL || $this->monthlyPoolLimit === null)
		{
			return null;
		}

		try
		{
			$result = $this->getSharedMonthlyPoolService()?->tryConsumeSharedMonthly(
				$userId,
				$cost,
				$this->monthlyPoolLimit,
			);

			return is_bool($result) ? $result : false;
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to consume the shared monthly AI pool.', [
				'userId' => $userId,
				'exception' => $exception,
			]);

			return false;
		}
	}

	/**
	 * Releases units previously reserved in the shared monthly pool.
	 *
	 * @param int $userId User identifier.
	 * @param int $cost Units to release.
	 * @return void
	 */
	public function releaseSharedMonthly(int $userId, int $cost): void
	{
		try
		{
			$this->getSharedMonthlyPoolService()?->releaseSharedMonthly($userId, $cost);
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to release the shared monthly AI pool.', [
				'userId' => $userId,
				'exception' => $exception,
			]);
		}
	}

	protected function includeAiModule(): bool
	{
		return Loader::includeModule('ai');
	}

	protected function hasSharedMonthlyPoolService(): bool
	{
		return ServiceLocator::getInstance()->has(self::SHARED_MONTHLY_POOL_SERVICE_CLASS);
	}

	protected function readPolicyMode(): mixed
	{
		return (self::AI_FACADE_CLASS)::getLimitPolicyMode();
	}

	protected function isNewLimitPolicyActive(): bool
	{
		return (self::AI_FACADE_CLASS)::isNewLimitPolicyActive();
	}

	protected function readAgentDailyLimit(): mixed
	{
		return (self::AI_FACADE_CLASS)::getAgentDailyLimit();
	}

	protected function readMonthlyPoolLimit(): mixed
	{
		return (self::AI_FACADE_CLASS)::getMonthlyPoolLimit();
	}

	protected function loadSharedMonthlyPoolService(): object
	{
		return ServiceLocator::getInstance()->get(self::SHARED_MONTHLY_POOL_SERVICE_CLASS);
	}

	private function resolvePolicy(): void
	{
		$this->policyResolved = true;

		try
		{
			if (!$this->isPolicyApiAvailable() || !$this->isNewLimitPolicyActive())
			{
				return;
			}

			$mode = $this->readPolicyMode();
			$modeValue = is_object($mode) && isset($mode->value) && is_string($mode->value)
				? $mode->value
				: null;
			if ($modeValue === null || !in_array($modeValue, $this->getSupportedModes(), true))
			{
				return;
			}

			if ($modeValue === self::MODE_DAILY_ONLY)
			{
				$agentDailyLimit = $this->readAgentDailyLimit();
				if (!is_int($agentDailyLimit) || $agentDailyLimit < 0)
				{
					$this->logger->warning(
						'AI daily limit policy has no valid agent limit; the legacy agent limiter will be used.',
					);

					return;
				}

				$this->agentDailyLimit = $agentDailyLimit;
			}
			elseif ($modeValue === self::MODE_MONTHLY_POOL)
			{
				$monthlyPoolLimit = $this->readMonthlyPoolLimit();
				if (!is_int($monthlyPoolLimit) || $monthlyPoolLimit < 0)
				{
					return;
				}

				$this->monthlyPoolLimit = $monthlyPoolLimit;
			}

			$this->mode = $modeValue;
		}
		catch (Throwable)
		{
			$this->mode = null;
			$this->agentDailyLimit = null;
			$this->monthlyPoolLimit = null;
		}
	}

	private function isPolicyApiAvailable(): bool
	{
		return $this->includeAiModule() && $this->hasSharedMonthlyPoolService();
	}

	private function getSharedMonthlyPoolService(): ?object
	{
		if ($this->getMode() !== self::MODE_MONTHLY_POOL)
		{
			return null;
		}

		return $this->sharedMonthlyPoolService ??= $this->loadSharedMonthlyPoolService();
	}

	/**
	 * @return list<string>
	 */
	private function getSupportedModes(): array
	{
		return [
			self::MODE_TRANSITION,
			self::MODE_UNLIMITED,
			self::MODE_MONTHLY_POOL,
			self::MODE_DAILY_ONLY,
		];
	}

	private function createLogger(): LoggerInterface
	{
		try
		{
			return (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
		}
		catch (Throwable)
		{
			return new NullLogger();
		}
	}
}
