<?php

namespace Bitrix\AI\Limiter;

use Bitrix\AI\Context;
use Bitrix\AI\Limiter\Enums\SharedMonthlyPoolOutcome;
use Bitrix\AI\Limiter\Grant\MonthlyPoolGrantRepository;
use Bitrix\AI\Limiter\Period\Monthly;
use Bitrix\AI\Limiter\Policy\WestEditionResolver;
use Bitrix\AI\Limiter\Repository\MonthlyPoolRepository;
use Bitrix\AI\Model\UsageTable;
use Bitrix\AI\Public\Features\WestAiTariffPolicy;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Data\UpdateResult;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

class SharedMonthlyPoolService
{
	public const LOCK_NAME = 'shared_monthly_pool';
	/**
	 * Account of the pool charged for requests without a user, such as agents and background business
	 * processes. The pool limit is portal-wide, so the account holds no limit of its own.
	 */
	public const PORTAL_ACCOUNT_ID = 2147483647;

	private const LOCK_TIMEOUT = 5;
	private const LOGGER_ID = 'ai.limiter.shared_monthly_pool';

	private readonly Connection $connection;
	private readonly LoggerInterface $logger;
	private readonly Closure $grantRankProvider;

	/**
	 * The grant rank provider returns the rank of the edition for the grant rule of the West AI tariff
	 * policy, or null when the rule does not apply; by default the rank while the policy flag is on.
	 */
	public function __construct(
		?Connection $connection = null,
		?LoggerInterface $logger = null,
		?Closure $grantRankProvider = null,
	)
	{
		$this->connection = $connection ?? Application::getConnection();
		$this->logger = $logger ?? (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
		$this->grantRankProvider = $grantRankProvider
			?? static fn(): ?int => WestAiTariffPolicy::isActive() ? (new WestEditionResolver())->getRank() : null;
	}

	protected function getMode(): string
	{
		try
		{
			return (new SharedMonthlyPoolActivation($this->connection))->getMode();
		}
		catch (Throwable)
		{
			return 'closed';
		}
	}

	protected function getRepository(): MonthlyPoolRepository
	{
		return new MonthlyPoolRepository($this->connection);
	}

	protected function getGrantRepository(): MonthlyPoolGrantRepository
	{
		return new MonthlyPoolGrantRepository();
	}

	/**
	 * Returns the rank of the edition for the grant rule, or null when the rule does not apply.
	 * It reads no pool data and takes no lock.
	 */
	private function getGrantRank(): ?int
	{
		try
		{
			return ($this->grantRankProvider)();
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to resolve the edition rank of the monthly pool grant.', [
				'exception' => $exception,
			]);

			return null;
		}
	}

	/**
	 * Returns the usage of the period to compare with the limit: the grant of the period applies to the total
	 * when the edition has a rank. A changed grant is written only with $persist, under the pool lock.
	 */
	private function getGrantedUsage(string $period, ?int $rank, int $total, bool $persist): int
	{
		return $rank === null
			? $total
			: $this->getGrantRepository()->effectiveUsage($period, $rank, $total, $persist)
		;
	}

	public function reserveSharedMonthly(int $userId, int $cost, int $limit): ?SharedMonthlyReservation
	{
		$result = $this->reserveSharedMonthlyOutcome($userId, $cost, $limit);

		return $result instanceof SharedMonthlyReservation ? $result : null;
	}

	/**
	 * Reserves units and tells an exhausted pool apart from an accounting failure.
	 *
	 * @param int $userId User identifier.
	 * @param int $cost Units to reserve.
	 * @param int $limit Portal-wide monthly limit.
	 * @return SharedMonthlyReservation|SharedMonthlyPoolOutcome Reservation, or Exhausted / Unavailable.
	 */
	public function reserveSharedMonthlyOutcome(
		int $userId,
		int $cost,
		int $limit,
	): SharedMonthlyReservation|SharedMonthlyPoolOutcome
	{
		if ($userId <= 0 || $cost <= 0 || $limit < 0)
		{
			return SharedMonthlyPoolOutcome::Exhausted;
		}
		try
		{
			$mode = $this->getMode();
			if ($mode === 'legacy')
			{
				$outcome = $this->tryConsumeSharedMonthlyOutcome($userId, $cost, $limit);

				return $outcome === SharedMonthlyPoolOutcome::Allowed
					? SharedMonthlyReservation::legacy($userId, $cost)
					: $outcome
				;
			}
			if ($mode !== 'aggregate')
			{
				return SharedMonthlyPoolOutcome::Unavailable;
			}

			$period = $this->getCurrentPeriodCode($userId);

			return $this->getRepository()->reserve($userId, $period, $cost, $limit, $this->getGrantRank())
				?? SharedMonthlyPoolOutcome::Exhausted
			;
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to reserve the shared monthly AI pool.', ['exception' => $exception]);

			return SharedMonthlyPoolOutcome::Unavailable;
		}
	}

	public function findReservation(string $id, int $userId): ?SharedMonthlyReservation
	{
		try
		{
			return $this->getRepository()->findReservation($id, $userId);
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to find the shared monthly AI reservation.', ['exception' => $exception]);

			throw $exception;
		}
	}

	public function persistReservationRefund(string $id, int $userId, \Closure $persist): string
	{
		return $this->getRepository()->persistRefund($id, $userId, $persist);
	}

	public function releaseReservation(SharedMonthlyReservation $reservation): void
	{
		try
		{
			if ($reservation->isTracked())
			{
				// Receipt identity remains authoritative after policy or rollout changes.
				$this->getRepository()->release($reservation);
			}
			elseif ($this->getMode() === 'legacy')
			{
				$this->releaseSharedMonthly($reservation->getUserId(), $reservation->getCost());
			}
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to refund the shared monthly AI pool.', ['exception' => $exception]);
			if ($reservation->isTracked())
			{
				throw $exception;
			}
		}
	}

	public function readTotal(string $period): int
	{
		return match ($this->getMode())
		{
			'aggregate' => $this->getRepository()->readTotal($period),
			'legacy' => $this->getCurrentUsage($period),
			default => throw new \RuntimeException('The shared monthly AI pool is unavailable.'),
		};
	}

	public function canConsumeSharedMonthly(int $userId, int $cost, int $limit): bool
	{
		return $this->checkSharedMonthly($userId, $cost, $limit) === SharedMonthlyPoolOutcome::Allowed;
	}

	/**
	 * Checks the pool without reserving and tells an exhausted pool apart from an accounting failure.
	 *
	 * @param int $userId User identifier.
	 * @param int $cost Units to check.
	 * @param int $limit Portal-wide monthly limit.
	 * @return SharedMonthlyPoolOutcome
	 */
	public function checkSharedMonthly(int $userId, int $cost, int $limit): SharedMonthlyPoolOutcome
	{
		if ($userId <= 0 || $cost <= 0 || $limit < 0)
		{
			return SharedMonthlyPoolOutcome::Exhausted;
		}

		$masterOnly = false;

		try
		{
			$rank = $this->getGrantRank();
			$this->useMasterOnly(true);
			$masterOnly = true;
			$period = $this->getCurrentPeriodCode($userId);

			if ($rank !== null && $this->getMode() === 'aggregate')
			{
				return $this->getRepository()->checkWithGrant($period, $cost, $limit, $rank)
					? SharedMonthlyPoolOutcome::Allowed
					: SharedMonthlyPoolOutcome::Exhausted
				;
			}

			// readTotal() throws for the closed mode, so it is reported as an accounting failure.
			// The check reads the grant of the period without writing it.
			$usage = $this->getGrantedUsage($period, $rank, $this->readTotal($period), false);

			return $usage + $cost <= $limit
				? SharedMonthlyPoolOutcome::Allowed
				: SharedMonthlyPoolOutcome::Exhausted
			;
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to check the shared monthly AI pool.', [
				'userId' => $userId,
				'exception' => $exception,
			]);

			return SharedMonthlyPoolOutcome::Unavailable;
		}
		finally
		{
			if ($masterOnly)
			{
				$this->disableMasterOnly();
			}
		}
	}

	/**
	 * Reserves units in the portal-wide monthly pool.
	 *
	 * @param int $userId User identifier.
	 * @param int $cost Units to reserve.
	 * @param int $limit Portal-wide monthly limit.
	 * @return bool
	 */
	public function tryConsumeSharedMonthly(int $userId, int $cost, int $limit): bool
	{
		return $this->tryConsumeSharedMonthlyOutcome($userId, $cost, $limit) === SharedMonthlyPoolOutcome::Allowed;
	}

	/**
	 * Reserves units in the legacy pool and tells an exhausted pool apart from an accounting failure.
	 *
	 * @param int $userId User identifier.
	 * @param int $cost Units to reserve.
	 * @param int $limit Portal-wide monthly limit.
	 * @return SharedMonthlyPoolOutcome
	 */
	public function tryConsumeSharedMonthlyOutcome(int $userId, int $cost, int $limit): SharedMonthlyPoolOutcome
	{
		if ($userId <= 0 || $cost <= 0 || $limit < 0)
		{
			return SharedMonthlyPoolOutcome::Exhausted;
		}

		// The aggregate mode accounts only through reservations with a receipt identity.
		if ($this->getMode() !== 'legacy')
		{
			return SharedMonthlyPoolOutcome::Unavailable;
		}

		$locked = false;
		$outcome = SharedMonthlyPoolOutcome::Unavailable;
		$masterOnly = false;
		$rank = $this->getGrantRank();

		try
		{
			$this->useMasterOnly(true);
			$masterOnly = true;
			$locked = $this->connection->lock(self::LOCK_NAME, self::LOCK_TIMEOUT);
			if (!$locked)
			{
				$this->logger->warning('Unable to lock the shared monthly AI pool.');

				return SharedMonthlyPoolOutcome::Unavailable;
			}

			$period = $this->getCurrentPeriodCode($userId);
			// The grant of the period is written under the pool lock taken above, without a lock of its own.
			$currentUsage = $this->getGrantedUsage($period, $rank, $this->getCurrentUsage($period), true);
			if ($currentUsage + $cost > $limit)
			{
				$outcome = SharedMonthlyPoolOutcome::Exhausted;
			}
			else
			{
				$row = $this->getUserUsage($userId, $period);
				$result = $row === null
					? $this->addUsage($userId, $period, $cost)
					: $this->updateUsage((int)$row['ID'], (int)$row['USAGE_COUNT'] + $cost);

				if ($result->isSuccess())
				{
					$outcome = SharedMonthlyPoolOutcome::Allowed;
				}
				else
				{
					$this->logger->error('Unable to reserve the shared monthly AI pool.', [
						'userId' => $userId,
						'period' => $period,
						'errors' => $result->getErrorMessages(),
					]);
				}
			}
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to reserve the shared monthly AI pool.', [
				'userId' => $userId,
				'exception' => $exception,
			]);
		}
		finally
		{
			if ($locked)
			{
				$this->unlock();
			}
			if ($masterOnly)
			{
				$this->disableMasterOnly();
			}
		}

		return $outcome;
	}

	/**
	 * Releases units previously reserved in the portal-wide monthly pool.
	 *
	 * @param int $userId User identifier.
	 * @param int $cost Units to release.
	 * @return void
	 */
	public function releaseSharedMonthly(int $userId, int $cost): void
	{
		if ($userId <= 0 || $cost <= 0)
		{
			return;
		}

		if ($this->getMode() !== 'legacy')
		{
			return;
		}

		$locked = false;
		$masterOnly = false;

		try
		{
			$this->useMasterOnly(true);
			$masterOnly = true;
			$locked = $this->connection->lock(self::LOCK_NAME, self::LOCK_TIMEOUT);
			if (!$locked)
			{
				$this->logger->warning('Unable to lock the shared monthly AI pool for release.');

				return;
			}

			$period = $this->getCurrentPeriodCode($userId);
			$row = $this->getUserUsage($userId, $period);
			if ($row === null)
			{
				return;
			}

			$result = $this->updateUsage(
				(int)$row['ID'],
				max((int)$row['USAGE_COUNT'] - $cost, 0),
			);
			if (!$result->isSuccess())
			{
				$this->logger->error('Unable to release the shared monthly AI pool.', [
					'userId' => $userId,
					'period' => $period,
					'errors' => $result->getErrorMessages(),
				]);
			}
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to release the shared monthly AI pool.', [
				'userId' => $userId,
				'exception' => $exception,
			]);
		}
		finally
		{
			if ($locked)
			{
				$this->unlock();
			}
			if ($masterOnly)
			{
				$this->disableMasterOnly();
			}
		}
	}

	protected function getCurrentPeriodCode(int $userId): string
	{
		return (new Monthly(new Context('ai', 'shared_monthly_pool', $userId)))->getCode();
	}

	protected function getCurrentUsage(string $period): int
	{
		$row = UsageTable::query()
			->addSelect(Query::expr()->sum('USAGE_COUNT'), 'SUM')
			->where('USAGE_PERIOD', $period)
			->exec()
			->fetch()
		;

		return (int)($row['SUM'] ?? 0);
	}

	/**
	 * @return array{ID: int|string, USAGE_COUNT: int|string}|null
	 */
	protected function getUserUsage(int $userId, string $period): ?array
	{
		$row = UsageTable::query()
			->setSelect(['ID', 'USAGE_COUNT'])
			->where('USER_ID', $userId)
			->where('USAGE_PERIOD', $period)
			->setOrder(['ID' => 'ASC'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		return $row ?: null;
	}

	protected function addUsage(int $userId, string $period, int $cost): AddResult
	{
		return UsageTable::add([
			'USER_ID' => $userId,
			'USAGE_PERIOD' => $period,
			'USAGE_COUNT' => $cost,
		]);
	}

	protected function updateUsage(int $id, int $count): UpdateResult
	{
		return UsageTable::update($id, [
			'USAGE_COUNT' => $count,
			'DATE_MODIFY' => new DateTime(),
		]);
	}

	protected function useMasterOnly(bool $mode): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($mode);
	}

	private function disableMasterOnly(): void
	{
		try
		{
			$this->useMasterOnly(false);
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to disable master-only mode for the shared monthly AI pool.', [
				'exception' => $exception,
			]);
		}
	}

	private function unlock(): bool
	{
		try
		{
			if ($this->connection->unlock(self::LOCK_NAME))
			{
				return true;
			}

			$this->logger->error('Unable to unlock the shared monthly AI pool.');
		}
		catch (Throwable $exception)
		{
			$this->logger->error('Unable to unlock the shared monthly AI pool.', [
				'exception' => $exception,
			]);
		}

		return false;
	}
}
