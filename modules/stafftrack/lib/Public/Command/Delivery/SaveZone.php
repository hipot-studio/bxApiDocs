<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Onboarding\ZoneAppearance;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;
use Bitrix\StaffTrack\Public\Provider\Delivery\ZoneProvider;

/**
 * Adds a delivery zone or replaces the fields and the drivers of a stored one.
 *
 * The payload is read the way ajax.runAction sends it: a form, where every number comes as text and an empty list
 * does not come at all.
 */
class SaveZone
{
	private const TITLE_MAX_LENGTH = 255;
	private const COLOR_PATTERN = '/^#[0-9a-f]{6}$/i';

	private readonly ZoneRepository $repository;
	private readonly ZoneGeometry $geometry;

	public function __construct(protected readonly int $userId)
	{
		$this->geometry = new ZoneGeometry();
		$this->repository = new ZoneRepository($this->geometry);
	}

	/**
	 * @param array $zone {id?, title, color: '#rrggbb', parts, driverIds?: int[]}; without an identifier the zone
	 *     is added, the drivers are intranet users in the order they were added
	 * @return Result data `zone` — the saved zone as {@see ZoneProvider::list()} gives it; errors
	 *     {@see DeliveryErrorCode::ZONE_INVALID}, {@see DeliveryErrorCode::ZONE_NOT_FOUND}, {@see DeliveryErrorCode::BUSY}
	 */
	public function execute(array $zone): Result
	{
		$result = new Result();

		$fields = $this->readFields($zone);
		if ($fields === null)
		{
			return $result->addError(new Error('The zone is invalid', DeliveryErrorCode::ZONE_INVALID));
		}

		$settings = new DistributionSettingsRepository();
		if (!$settings->lock())
		{
			return $result->addError(new Error('Route settings are being changed', DeliveryErrorCode::BUSY));
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$stored = $fields['id'] === null ? null : $this->repository->get($fields['id']);
			if ($fields['id'] !== null && $stored === null)
			{
				return $result->addError(new Error('The zone is not found', DeliveryErrorCode::ZONE_NOT_FOUND));
			}

			/** @var Connection $connection */
			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$zoneId = $this->repository->save(
					$fields['id'],
					[
						'title' => $fields['title'],
						'color' => $fields['color'],
						'parts' => $fields['parts'],
						'createdBy' => $this->userId,
					],
					$fields['driverIds'],
				);
				$connection->commitTransaction();
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				throw $exception;
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
			$settings->unlock();
		}

		if ($fields['id'] === null)
		{
			$this->touchZoneAppearance();
		}

		// The day lists the drivers of the zones who work on it: a driver taken or given changes every date
		if ($this->isDriverSetChanged($stored['driverIds'] ?? [], $fields['driverIds']))
		{
			RunChangeNotifier::getInstance()->addAllDates();
		}
		// The day tells the zones each stop lies in: a new or redrawn outline changes the view of every date
		elseif ($stored === null || $this->isOutlineChanged($stored['parts'], $fields['parts']))
		{
			RunChangeNotifier::getInstance()->addViewAllDates();
		}

		// Another user may delete the zone right after the write. What was written stays: no one reads the drivers
		// of a zone that is gone.
		$savedZone = $this->zoneProvider()->get($zoneId);
		if ($savedZone === null)
		{
			return $result->addError(new Error('The zone is not found', DeliveryErrorCode::ZONE_NOT_FOUND));
		}

		return $result->setData(['zone' => $savedZone]);
	}

	protected function isIntranetUser(int $userId): bool
	{
		return UserService::isIntranetUser($userId);
	}

	protected function zoneProvider(): ZoneProvider
	{
		return new ZoneProvider();
	}

	protected function zoneAppearance(): ZoneAppearance
	{
		return new ZoneAppearance();
	}

	/**
	 * The zone is saved already: a moment that is not kept only lets a wizard pending since before the zone open
	 * once every zone is deleted, so the save is not refused for it.
	 */
	private function touchZoneAppearance(): void
	{
		try
		{
			$this->zoneAppearance()->touch();
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'SaveZone: the moment the zone appeared is not kept: ' . $exception->getMessage(),
				'stafftrack',
			);
		}
	}

	/**
	 * @param list<int> $before
	 * @param list<int> $after
	 */
	private function isDriverSetChanged(array $before, array $after): bool
	{
		sort($before);
		sort($after);

		return $before !== $after;
	}

	/**
	 * The stored parts come back from JSON, where a whole coordinate loses its fraction: both are taken as floats.
	 *
	 * @param array $before the stored parts, saved by this command after validation
	 * @param list<list<array{float|int, float|int}>> $after
	 */
	private function isOutlineChanged(array $before, array $after): bool
	{
		$asFloats = static fn (array $parts): array => array_map(
			static fn (array $part): array => array_map(
				static fn (array $vertex): array => array_map('floatval', $vertex),
				$part,
			),
			$parts,
		);

		return $asFloats($before) !== $asFloats($after);
	}

	/**
	 * @return array{
	 *     id: int|null,
	 *     title: string,
	 *     color: string,
	 *     parts: list<list<array{float|int, float|int}>>,
	 *     driverIds: list<int>,
	 * }|null null when the zone is invalid
	 */
	private function readFields(array $zone): ?array
	{
		$id = null;
		if (!in_array($zone['id'] ?? null, [null, '', 0, '0'], true))
		{
			$id = $this->readPositiveInt($zone['id']);
			if ($id === null)
			{
				return null;
			}
		}

		$title = is_string($zone['title'] ?? null) ? trim($zone['title']) : '';
		if ($title === '' || mb_strlen($title) > self::TITLE_MAX_LENGTH)
		{
			return null;
		}

		$color = $zone['color'] ?? null;
		if (!is_string($color) || !preg_match(self::COLOR_PATTERN, $color))
		{
			return null;
		}

		$parts = $this->readParts($zone['parts'] ?? null);
		if (!is_array($parts) || !$this->geometry->validate($parts))
		{
			return null;
		}
		/** @var list<list<array{float|int, float|int}>> $parts */

		$driverIds = $this->readDriverIds($zone['driverIds'] ?? []);
		if ($driverIds === null)
		{
			return null;
		}

		return [
			'id' => $id,
			'title' => $title,
			'color' => $color,
			'parts' => $parts,
			'driverIds' => $driverIds,
		];
	}

	/**
	 * Coordinates sent as text become numbers; anything else is left for the validation to refuse.
	 */
	private function readParts(mixed $parts): mixed
	{
		if (!is_array($parts))
		{
			return $parts;
		}

		foreach ($parts as $partKey => $part)
		{
			if (!is_array($part))
			{
				continue;
			}

			foreach ($part as $vertexKey => $vertex)
			{
				if (!is_array($vertex))
				{
					continue;
				}

				foreach ($vertex as $coordinateKey => $coordinate)
				{
					if (is_string($coordinate) && is_numeric($coordinate))
					{
						$parts[$partKey][$vertexKey][$coordinateKey] = (float)$coordinate;
					}
				}
			}
		}

		return $parts;
	}

	/**
	 * @return list<int>|null unique intranet users in the given order, null when any of them is not one
	 */
	private function readDriverIds(mixed $driverIds): ?array
	{
		if (!is_array($driverIds))
		{
			return null;
		}

		$ids = [];
		foreach ($driverIds as $driverId)
		{
			$id = $this->readPositiveInt($driverId);
			if ($id === null || !$this->isIntranetUser($id))
			{
				return null;
			}

			$ids[] = $id;
		}

		return array_values(array_unique($ids));
	}

	private function readPositiveInt(mixed $value): ?int
	{
		// Not ctype_digit(): the extension is absent on portals. The /D refuses a trailing newline.
		if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1)
		{
			$value = (int)$value;
		}

		return is_int($value) && $value > 0 ? $value : null;
	}
}
