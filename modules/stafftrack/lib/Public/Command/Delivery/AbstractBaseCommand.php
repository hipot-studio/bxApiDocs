<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\BaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BaseMode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Public\Provider\Delivery\BaseProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingModeProvider;

/**
 * What the commands that write a base share: the reading of its fields, the check of the place against the roads
 * and the transaction.
 *
 * @phpstan-type BaseFields array{
 *     title?: string,
 *     address?: ?string,
 *     latitude?: float,
 *     longitude?: float,
 *     mode?: BaseMode,
 * }
 */
abstract class AbstractBaseCommand
{
	private const TITLE_MAX_LENGTH = 255;
	private const ADDRESS_MAX_LENGTH = 1000;
	private const ROAD_CHECK_DEADLINE_SECONDS = 3;
	/** The place is refused when the nearest road is farther than this. */
	private const MAX_SNAP_METERS = 500;

	public function __construct(protected readonly int $userId)
	{
	}

	protected function routingMode(): RoutingMode
	{
		return (new RoutingModeProvider())->mode();
	}

	protected function gateway(): RoutingGateway
	{
		return new RoutingGateway();
	}

	protected function baseRepository(): BaseRepository
	{
		return new BaseRepository();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function provider(): BaseProvider
	{
		return new BaseProvider($this->userId);
	}

	protected function invalid(): Result
	{
		return (new Result())->addError(new Error('The base is invalid', DeliveryErrorCode::BASE_INVALID));
	}

	protected function busy(): Result
	{
		return (new Result())->addError(new Error('Route settings are being changed', DeliveryErrorCode::BUSY));
	}

	/**
	 * The plan of every date depends on the bases.
	 */
	protected function notifyAllDates(): void
	{
		RunChangeNotifier::getInstance()->addAllDates();
	}

	/**
	 * @template T
	 * @param callable(): T $write
	 * @return T|null
	 */
	protected function writeUnderLock(callable $write): mixed
	{
		$settings = new DistributionSettingsRepository();
		if (!$settings->lock())
		{
			return null;
		}

		try
		{
			return $this->inTransaction($write);
		}
		finally
		{
			$settings->unlock();
		}
	}

	/**
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 */
	private function inTransaction(callable $write): mixed
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$value = $write();
			$connection->commitTransaction();

			return $value;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * The fields that came, each checked; null when any of them is wrong. A key that did not come is not in the answer.
	 *
	 * @return BaseFields|null
	 */
	protected function parseFields(array $base): ?array
	{
		$fields = [];

		if (array_key_exists('title', $base))
		{
			$title = is_string($base['title']) ? trim($base['title']) : '';
			if ($title === '' || mb_strlen($title) > self::TITLE_MAX_LENGTH)
			{
				return null;
			}
			$fields['title'] = $title;
		}

		if (array_key_exists('address', $base))
		{
			$address = $base['address'];
			if ($address !== null && !is_string($address))
			{
				return null;
			}
			$address = $address === null ? '' : trim($address);
			if (mb_strlen($address) > self::ADDRESS_MAX_LENGTH)
			{
				return null;
			}
			$fields['address'] = $address === '' ? null : $address;
		}

		foreach (['latitude' => 90, 'longitude' => 180] as $key => $limit)
		{
			if (!array_key_exists($key, $base))
			{
				continue;
			}

			if (!is_numeric($base[$key]) || !is_finite((float)$base[$key]) || abs((float)$base[$key]) > $limit)
			{
				return null;
			}
			$fields[$key] = (float)$base[$key];
		}

		if (array_key_exists('mode', $base))
		{
			$mode = is_string($base['mode']) ? BaseMode::tryFrom($base['mode']) : null;
			if ($mode === null)
			{
				return null;
			}
			$fields['mode'] = $mode;
		}

		return $fields;
	}

	/**
	 * @return list<int>|null the identifiers that came, none when the key is absent; null when they are not
	 *     a list of identifiers
	 */
	protected function parseZoneIds(array $base): ?array
	{
		$given = $base['zoneIds'] ?? [];
		if (!is_array($given))
		{
			return null;
		}

		$ids = [];
		foreach ($given as $id)
		{
			if (!is_numeric($id) || (int)$id <= 0 || (int)$id != $id)
			{
				return null;
			}
			$ids[] = (int)$id;
		}

		return array_values(array_unique($ids));
	}

	/**
	 * @param list<int> $zoneIds
	 */
	protected function zonesExist(array $zoneIds): bool
	{
		if ($zoneIds === [])
		{
			return true;
		}

		$stored = array_map(static fn (array $zone): int => $zone['id'], $this->zoneRepository()->listAll());

		return array_diff($zoneIds, $stored) === [];
	}

	/**
	 * By straight lines there is no road to be far from: the caller asks only by roads.
	 */
	protected function checkRoad(float $latitude, float $longitude): Result
	{
		$place = [$latitude, $longitude];
		$mode = (new DistributionSettingsRepository())->executorSettings()['mode'];
		$matrix = $this->gateway()->forMode($mode)->matrix([$place], [$place], self::ROAD_CHECK_DEADLINE_SECONDS);
		if (!$matrix->isSuccess())
		{
			return $matrix;
		}

		$snap = $matrix->getData()['block']->sourceSnaps[0] ?? null;
		if ($snap === null || $snap > self::MAX_SNAP_METERS)
		{
			return (new Result())->addError(
				new Error('The place is far from a road', DeliveryErrorCode::BASE_FAR_FROM_ROAD),
			);
		}

		return new Result();
	}
}
