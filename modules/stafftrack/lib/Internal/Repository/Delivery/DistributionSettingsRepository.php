<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Web\Json;

/**
 * The settings of the distributions of the runs: the working day of the drivers and the time at a stop, one for the
 * portal, and the goal each user distributed with last. Settings of the business, not feature flags.
 *
 * @phpstan-type DistributionParams array{dayFrom: int, dayTo: int, serviceMinutes: int}
 * @phpstan-type RouteParams array{dayFrom: int, dayTo: int, serviceMinutes: int, reserve: int}
 * @phpstan-type TravelMode self::MODE_CAR|self::MODE_FOOT|self::MODE_BIKE
 * @phpstan-type ExecutorOverride array{mode?: TravelMode, serviceMinutes?: int}
 */
class DistributionSettingsRepository
{
	/** 9:00, in minutes from midnight. */
	public const DEFAULT_DAY_FROM = 540;
	/** 18:00, in minutes from midnight. */
	public const DEFAULT_DAY_TO = 1080;
	public const DEFAULT_SERVICE_MINUTES = 15;
	public const DEFAULT_GOAL = 'even';
	/** The reserve for the road, percent of the time of the way. */
	public const DEFAULT_RESERVE = 30;
	public const MIN_RESERVE = 0;
	public const MAX_RESERVE = 100;
	public const RESERVE_STEP = 5;
	public const MODE_CAR = 'car';
	public const MODE_FOOT = 'foot';
	public const MODE_BIKE = 'bike';
	public const TRAVEL_MODES = [self::MODE_CAR, self::MODE_FOOT, self::MODE_BIKE];

	public const MINUTES_IN_DAY = 1440;
	public const MIN_SERVICE_MINUTES = 1;
	public const MAX_SERVICE_MINUTES = 240;

	private const MODULE_ID = 'stafftrack';
	private const PARAMS_OPTION_NAME = 'deliveries_distribution_params';
	private const GOAL_OPTION_CATEGORY = 'stafftrack';
	private const GOAL_OPTION_NAME = 'deliveries_distribution_goal';
	private const LOCK_CONNECTION_NAME = 'stafftrack_delivery_route_settings_lock';
	private const LOCK_NAME = 'stafftrack.delivery.route.settings';

	/**
	 * Without the reserve: the answers of the distribution keep the shape they have without the routing.
	 *
	 * @return DistributionParams the defaults while the option is not set or is broken
	 */
	public function params(): array
	{
		$params = $this->routeParams();
		unset($params['reserve']);

		return $params;
	}

	/**
	 * @return RouteParams the defaults while the option is not set or is broken; the reserve is
	 *     {@see self::DEFAULT_RESERVE} while it is absent or not {@see self::isReserve()}
	 */
	public function routeParams(): array
	{
		return $this->readRouteParams($this->stored());
	}

	/** @return RouteParams */
	private function readRouteParams(mixed $params): array
	{
		if (
			!is_array($params)
			|| !is_int($params['dayFrom'] ?? null)
			|| !is_int($params['dayTo'] ?? null)
			|| !is_int($params['serviceMinutes'] ?? null)
			|| !self::isWorkDay($params['dayFrom'], $params['dayTo'])
			|| !self::isServiceMinutes($params['serviceMinutes'])
		)
		{
			return [
				'dayFrom' => self::DEFAULT_DAY_FROM,
				'dayTo' => self::DEFAULT_DAY_TO,
				'serviceMinutes' => self::DEFAULT_SERVICE_MINUTES,
				'reserve' => self::DEFAULT_RESERVE,
			];
		}

		return [
			'dayFrom' => $params['dayFrom'],
			'dayTo' => $params['dayTo'],
			'serviceMinutes' => $params['serviceMinutes'],
			'reserve' => is_int($params['reserve'] ?? null) && self::isReserve($params['reserve'])
				? $params['reserve']
				: self::DEFAULT_RESERVE,
		];
	}

	/**
	 * @return array{mode: TravelMode, executors: array<int, ExecutorOverride>}
	 */
	public function executorSettings(): array
	{
		return $this->readExecutorSettings($this->stored());
	}

	/** @return array{params: RouteParams, mode: TravelMode, executors: array<int, ExecutorOverride>, version: string} */
	public function executorSettingsSnapshot(): array
	{
		return $this->snapshot($this->settingsStamp());
	}

	/** @return array{params: RouteParams, mode: TravelMode, executors: array<int, ExecutorOverride>, version: string} */
	public function cachedExecutorSettingsSnapshot(): array
	{
		return $this->snapshot($this->cachedValue());
	}

	/** @return array{params: RouteParams, mode: TravelMode, executors: array<int, ExecutorOverride>, version: string} */
	private function snapshot(string $value): array
	{
		$stored = $this->decode($value);

		return $this->readExecutorSettings($stored) + [
			'params' => $this->readRouteParams($stored),
			'version' => hash('sha256', $value),
		];
	}

	/**
	 * @param TravelMode $mode
	 * @param array<int, ExecutorOverride> $changes An empty override restores the general settings.
	 */
	public function saveExecutorSettings(
		int $serviceMinutes,
		int $reserve,
		string $mode,
		array $changes,
		?string $expectedVersion = null,
	): bool
	{
		return $this->update(function (mixed $stored) use ($serviceMinutes, $reserve, $mode, $changes): array {
			$params = $this->readRouteParams($stored);
			$executors = $this->readExecutorSettings($stored)['executors'];
			foreach ($changes as $driverId => $override)
			{
				if ($override === [])
				{
					unset($executors[$driverId]);
				}
				else
				{
					$executors[$driverId] = $override;
				}
			}

			return [
				'dayFrom' => $params['dayFrom'],
				'dayTo' => $params['dayTo'],
				'serviceMinutes' => $serviceMinutes,
				'reserve' => $reserve,
				'mode' => $mode,
				'executors' => $executors,
			];
		}, $expectedVersion);
	}

	/** @return array{mode: TravelMode, executors: array<int, ExecutorOverride>} */
	private function readExecutorSettings(mixed $stored): array
	{
		$executors = [];
		$overrides = is_array($stored) && is_array($stored['executors'] ?? null) ? $stored['executors'] : [];
		foreach ($overrides as $id => $entry)
		{
			if (!is_int($id) || $id <= 0 || !is_array($entry))
			{
				continue;
			}

			$override = [];
			if (self::isMode($entry['mode'] ?? null))
			{
				$override['mode'] = $entry['mode'];
			}
			$minutes = $entry['serviceMinutes'] ?? null;
			if (is_int($minutes) && self::isServiceMinutes($minutes))
			{
				$override['serviceMinutes'] = $minutes;
			}
			if ($override !== [])
			{
				$executors[$id] = $override;
			}
		}

		$mode = is_array($stored) ? ($stored['mode'] ?? null) : null;

		return [
			'mode' => self::isMode($mode) ? $mode : self::MODE_CAR,
			'executors' => $executors,
		];
	}

	/**
	 * Keeps the reserve the option holds.
	 *
	 * @param DistributionParams $params
	 */
	public function saveParams(array $params): bool
	{
		return $this->update(function (mixed $stored) use ($params): array {
			$reserve = is_array($stored) ? ($stored['reserve'] ?? null) : null;
			$additional = is_int($reserve) && self::isReserve($reserve) ? ['reserve' => $reserve] : [];

			return $params + $additional + $this->readExecutorSettings($stored);
		});
	}

	/**
	 * @param RouteParams $params
	 */
	public function saveRouteParams(array $params): bool
	{
		return $this->update(fn (mixed $stored): array => $params + $this->readExecutorSettings($stored));
	}

	/**
	 * @return string {@see self::DEFAULT_GOAL} until the user distributes for the first time
	 */
	public function lastGoal(int $userId): string
	{
		if ($userId <= 0)
		{
			return self::DEFAULT_GOAL;
		}

		$goal = \CUserOptions::GetOption(self::GOAL_OPTION_CATEGORY, self::GOAL_OPTION_NAME, null, $userId);

		return is_string($goal) && $goal !== '' ? $goal : self::DEFAULT_GOAL;
	}

	public function saveLastGoal(int $userId, string $goal): void
	{
		if ($userId <= 0)
		{
			return;
		}

		\CUserOptions::SetOption(self::GOAL_OPTION_CATEGORY, self::GOAL_OPTION_NAME, $goal, false, $userId);
	}

	/**
	 * The day starts at $dayFrom and ends at $dayTo within one day, in minutes from midnight.
	 */
	public static function isWorkDay(int $dayFrom, int $dayTo): bool
	{
		return $dayFrom >= 0 && $dayFrom < $dayTo && $dayTo <= self::MINUTES_IN_DAY;
	}

	public static function isServiceMinutes(int $minutes): bool
	{
		return $minutes >= self::MIN_SERVICE_MINUTES && $minutes <= self::MAX_SERVICE_MINUTES;
	}

	public static function isReserve(int $reserve): bool
	{
		return $reserve >= self::MIN_RESERVE && $reserve <= self::MAX_RESERVE && $reserve % self::RESERVE_STEP === 0;
	}

	/** @phpstan-assert-if-true TravelMode $mode */
	public static function isMode(mixed $mode): bool
	{
		return in_array($mode, self::TRAVEL_MODES, true);
	}

	public function lock(): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->lockConnection()->lock(self::LOCK_NAME, 1);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function unlock(): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$this->lockConnection()->unlock(self::LOCK_NAME);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** The persistent value, bypassing the request-local option cache. */
	public function settingsStamp(): string
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = $this->lockConnection();
			$helper = $connection->getSqlHelper();
			$row = $connection->query(
				"SELECT VALUE FROM b_option WHERE MODULE_ID = '" . $helper->forSql(self::MODULE_ID)
				. "' AND NAME = '" . $helper->forSql(self::PARAMS_OPTION_NAME) . "'",
			)->fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return (string)($row['VALUE'] ?? '');
	}

	/** @param \Closure(mixed): array<string, mixed> $changes */
	private function update(\Closure $changes, ?string $expectedVersion = null): bool
	{
		if (!$this->lock())
		{
			return false;
		}

		try
		{
			$value = $this->settingsStamp();
			if ($expectedVersion !== null && hash('sha256', $value) !== $expectedVersion)
			{
				return false;
			}

			$params = $changes($this->decode($value));
			Option::set(self::MODULE_ID, self::PARAMS_OPTION_NAME, Json::encode($params));
		}
		finally
		{
			$this->unlock();
		}

		return true;
	}

	private function lockConnection(): Connection
	{
		$pool = Application::getInstance()->getConnectionPool();

		// MySQL 5.6 keeps only one named lock per connection. Route operations may hold the run lock.
		/** @var Connection $connection */
		$connection = $pool->getConnection(self::LOCK_CONNECTION_NAME)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::LOCK_CONNECTION_NAME);

		return $connection;
	}

	private function stored(): mixed
	{
		return $this->decode($this->cachedValue());
	}

	private function cachedValue(): string
	{
		return Option::getRealValue(self::MODULE_ID, self::PARAMS_OPTION_NAME, '') ?? '';
	}

	private function decode(string $value): mixed
	{
		try
		{
			return Json::decode($value);
		}
		catch (ArgumentException)
		{
			return null;
		}
	}
}
