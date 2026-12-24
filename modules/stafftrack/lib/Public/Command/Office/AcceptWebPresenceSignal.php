<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Dictionary\WebPresenceRejection;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Internal\Entity\StayEvent;
use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Repository\CheckInRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkMatcher;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\OfficeZoneMatch;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\ZoneMatch;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;
use Bitrix\StaffTrack\Internal\Service\Office\StoredOfficeAddress;
use Bitrix\StaffTrack\Internal\Service\Office\WebPresenceRejectionJournal;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Public\Command\CheckIn\AddBatch;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\StaffTrack\Public\Provider\WebPresenceStateProvider;
use Bitrix\StaffTrack\Public\Services\DailyStatsUpdater;

class AcceptWebPresenceSignal
{
	public const MOBILE_PRIORITY_SEC = 3600;
	public const MAX_ACCURACY = 10000.0;
	public const STAY_GAP_MAX_SEC =
		2 * WebPresenceStateProvider::SIGNAL_INTERVAL_SEC + WebPresenceStateProvider::MIN_SIGNAL_GAP_SEC
	;
	public const STAY_RADIUS_METERS = 50;
	public const DIVERGENCE_MARGIN_METERS = 100;

	private const MAX_ADDRESS_LENGTH = 255;
	private const BOUNDARY_LOOKUP_LIMIT = 500;

	private const CONSENT_GIVEN = 'Y';

	private PresenceService $presenceService;
	private CheckInRepository $checkInRepository;
	private OptionProvider $optionProvider;
	private WebPresenceRejectionJournal $journal;
	private OfficeNetworkMatcher $networkMatcher;

	public function __construct(
		private readonly int $userId,
		?PresenceService $presenceService = null,
		?CheckInRepository $checkInRepository = null,
		?OptionProvider $optionProvider = null,
		?WebPresenceRejectionJournal $journal = null,
		private ?AddBatch $addBatch = null,
	)
	{
		$this->presenceService = $presenceService ?? new PresenceService();
		$this->checkInRepository = $checkInRepository ?? new CheckInRepository();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
		$this->journal = $journal ?? new WebPresenceRejectionJournal();
		$this->networkMatcher = new OfficeNetworkMatcher();
	}

	public function execute(
		float $latitude,
		float $longitude,
		float $accuracy,
		?int $now = null,
		?string $clientAddress = null,
	): Result
	{
		$serverNow = $now ?? time();
		$userTimezone = (int)\CTimeZone::GetOffset($this->userId);

		$rejection = $this->readGates();
		if ($rejection === null)
		{
			$zone = $this->presenceService->getOfficeZone($this->userId);
			$rejection = $this->accept($zone, $latitude, $longitude, $accuracy, $serverNow, $userTimezone);

			if ($rejection === WebPresenceRejection::ACCURACY && $clientAddress !== null)
			{
				$byNetwork = $this->acceptByNetwork($zone, $clientAddress, $serverNow, $userTimezone);
				if ($byNetwork !== WebPresenceRejection::NETWORK_MISS && $byNetwork !== WebPresenceRejection::NOT_ALLOWED)
				{
					$rejection = $byNetwork;
				}
			}
		}

		return $this->finish($rejection);
	}

	public function executeByNetwork(string $clientAddress, ?int $now = null): Result
	{
		$serverNow = $now ?? time();
		$userTimezone = (int)\CTimeZone::GetOffset($this->userId);

		$rejection = $this->readGates() ?? $this->acceptByNetwork(
			$this->presenceService->getOfficeZone($this->userId),
			$clientAddress,
			$serverNow,
			$userTimezone,
		);

		return $this->finish($rejection);
	}

	/**
	 * The first point of the day the automatic start has just begun (SC-004): written even where the priority of
	 * a fresh point of the phone would refuse a signal (AC-033), and left out of the journal of the web presence -
	 * nothing of a check before the day is journalled (AC-057). A fresh point of the phone elsewhere marks it as
	 * divergent, the way a signal is marked. The gates of the signal are the caller's: it has passed them and started
	 * the day itself.
	 */
	public function executeAutoStartPoint(
		float $latitude,
		float $longitude,
		float $accuracy,
		?int $now = null,
		?OfficeZoneMatch $match = null,
	): Result
	{
		if (!self::isValidPoint($latitude, $longitude, $accuracy))
		{
			return (new Result())->setData(['rejection' => WebPresenceRejection::INVALID_POINT]);
		}

		if ($this->userId <= 0 || ($match !== null && $match->match !== ZoneMatch::Inside))
		{
			return (new Result())->setData(['rejection' => WebPresenceRejection::NOT_ALLOWED]);
		}

		$assignedOffice = $this->presenceService->getOfficeZone($this->userId);
		$zone = $match === null ? $assignedOffice : $match->office;
		if ($zone === null)
		{
			return (new Result())->setData(['rejection' => WebPresenceRejection::NOT_ALLOWED]);
		}

		$serverNow = $now ?? time();
		$userTimezone = (int)\CTimeZone::GetOffset($this->userId);
		$phonePoint = $this->findFreshPhonePoint($serverNow, $userTimezone);

		$divergent = $phonePoint !== null && self::isDivergent($latitude, $longitude, $accuracy, $phonePoint);
		if ($match !== null)
		{
			$isCorroborated = $phonePoint !== null
				&& $phonePoint['isFresh']
				&& !$divergent
				&& $phonePoint['latitude'] !== null
				&& $phonePoint['longitude'] !== null
				&& Distance::inMeters(
					$phonePoint['latitude'],
					$phonePoint['longitude'],
					$zone['latitude'],
					$zone['longitude'],
				) <= (float)$zone['geoRadius']
			;
			$storedPlace = null;
			if ($assignedOffice !== null && $zone['id'] === $assignedOffice['id'])
			{
				$storedPlace = new StoredOfficeAddress(
					$assignedOffice['address'] ?? null,
					$assignedOffice['latitude'],
					$assignedOffice['longitude'],
				);
			}
			elseif ($isCorroborated)
			{
				$storedPlace = (new OfficeRepository())->findStoredAddress($zone['id']);
			}

			if (
				$storedPlace !== null
				&& $storedPlace->latitude === $zone['latitude']
				&& $storedPlace->longitude === $zone['longitude']
			)
			{
				$place = self::zonePlace($zone + ['address' => $storedPlace->address]);
			}
			else
			{
				$place = ['latitude' => $latitude, 'longitude' => $longitude, 'address' => null, 'officeId' => $zone['id']];
			}
			$stored = $this->openStay($place, $serverNow, $userTimezone, $divergent, $zone['id']);

			return (new Result())->setData(['rejection' => $stored ? null : WebPresenceRejection::STORAGE]);
		}

		$rejection = $this->writeStay(
			self::placeOf($latitude, $longitude, $zone + ['address' => null]),
			$serverNow,
			$userTimezone,
			$divergent,
		);

		return (new Result())->setData(['rejection' => $rejection]);
	}

	private function finish(?WebPresenceRejection $rejection): Result
	{
		if ($rejection !== null)
		{
			$this->journal->record($rejection, $this->userId);
		}

		return (new Result())->setData(['rejection' => $rejection]);
	}

	/**
	 * @param array{id: int, latitude: float, longitude: float, geoRadius: int, address: string}|null $zone
	 */
	private function accept(
		?array $zone,
		float $latitude,
		float $longitude,
		float $accuracy,
		int $serverNow,
		int $userTimezone,
	): ?WebPresenceRejection
	{
		if (!self::isValidPoint($latitude, $longitude, $accuracy))
		{
			return WebPresenceRejection::INVALID_POINT;
		}

		if ($accuracy > self::MAX_ACCURACY)
		{
			return WebPresenceRejection::ACCURACY;
		}

		if ($zone === null)
		{
			return WebPresenceRejection::NOT_ALLOWED;
		}

		if ($accuracy > (float)$zone['geoRadius'])
		{
			return WebPresenceRejection::ACCURACY;
		}

		$phonePoint = $this->findFreshPhonePoint($serverNow, $userTimezone);

		if ($phonePoint !== null && !self::isDivergent($latitude, $longitude, $accuracy, $phonePoint))
		{
			return WebPresenceRejection::MOBILE_FRESH;
		}

		return $this->store(
			self::placeOf($latitude, $longitude, $zone),
			$serverNow,
			$userTimezone,
			$phonePoint !== null,
			WebPresenceRejectionJournal::METHOD_GEO,
			(int)$zone['id'],
		);
	}

	/**
	 * @param array{id: int, latitude: float, longitude: float, address: string, networks: list<string>}|null $zone
	 */
	private function acceptByNetwork(
		?array $zone,
		string $clientAddress,
		int $serverNow,
		int $userTimezone,
	): ?WebPresenceRejection
	{
		if ($zone === null)
		{
			return WebPresenceRejection::NOT_ALLOWED;
		}

		$officeId = (int)$zone['id'];
		if ($this->networkMatcher->findMatch($clientAddress, $zone['networks']) === null)
		{
			$this->journal->recordNetworkMiss($this->networkMatcher->isPrivate($clientAddress), $this->userId, $officeId);

			return WebPresenceRejection::NETWORK_MISS;
		}

		if ($this->findFreshPhonePoint($serverNow, $userTimezone) !== null)
		{
			return WebPresenceRejection::MOBILE_FRESH;
		}

		return $this->store(
			self::zonePlace($zone),
			$serverNow,
			$userTimezone,
			false,
			WebPresenceRejectionJournal::METHOD_NETWORK,
			$officeId,
		);
	}

	/**
	 * @param array{latitude: float, longitude: float, address: ?string, officeId: ?int} $place
	 */
	private function store(
		array $place,
		int $serverNow,
		int $userTimezone,
		bool $divergent,
		string $method,
		int $officeId,
	): ?WebPresenceRejection
	{
		$rejection = $this->writeStay($place, $serverNow, $userTimezone, $divergent);

		if ($rejection === null)
		{
			$this->journal->recordAccepted($method, $this->userId, $officeId);
		}

		return $rejection;
	}

	private function readGates(): ?WebPresenceRejection
	{
		if ($this->userId <= 0 || !$this->presenceService->isWebSignalAllowed($this->userId))
		{
			return WebPresenceRejection::NOT_ALLOWED;
		}

		if (!$this->hasConsent())
		{
			return WebPresenceRejection::NO_CONSENT;
		}

		if (!$this->presenceService->isWorkDayRunning($this->userId))
		{
			return WebPresenceRejection::OUTSIDE_WORK_DAY;
		}

		return null;
	}

	private static function isDivergent(float $latitude, float $longitude, float $accuracy, array $phonePoint): bool
	{
		if ($phonePoint['latitude'] === null || $phonePoint['longitude'] === null)
		{
			return false;
		}

		$distance = Distance::inMeters($latitude, $longitude, $phonePoint['latitude'], $phonePoint['longitude']);

		return $distance > $accuracy + self::DIVERGENCE_MARGIN_METERS;
	}

	/**
	 * @param array{id: int, latitude: float, longitude: float, geoRadius: int, address: ?string} $zone
	 * @return array{latitude: float, longitude: float, address: ?string, officeId: ?int}
	 */
	private static function placeOf(float $latitude, float $longitude, array $zone): array
	{
		$distance = Distance::inMeters($latitude, $longitude, $zone['latitude'], $zone['longitude']);

		if ($distance > (float)$zone['geoRadius'])
		{
			return ['latitude' => $latitude, 'longitude' => $longitude, 'address' => null, 'officeId' => null];
		}

		return self::zonePlace($zone);
	}

	/**
	 * @param array{id: int, latitude: float, longitude: float, address: ?string} $zone
	 * @return array{latitude: float, longitude: float, address: ?string, officeId: int}
	 */
	private static function zonePlace(array $zone): array
	{
		$address = $zone['address'];

		return [
			'latitude' => $zone['latitude'],
			'longitude' => $zone['longitude'],
			'address' => $address !== null && $address !== '' && mb_strlen($address) <= self::MAX_ADDRESS_LENGTH ? $address : null,
			'officeId' => $zone['id'],
		];
	}

	private function hasConsent(): bool
	{
		$value = $this->optionProvider->getOption($this->userId, Option::WEB_PRESENCE_CONSENT)?->getValue();

		return $value === self::CONSENT_GIVEN;
	}

	/**
	 * A point of the browser worth weighing against a zone: finite, on the globe, not the null island, with a positive
	 * accuracy.
	 */
	public static function isValidPoint(float $latitude, float $longitude, float $accuracy): bool
	{
		if (!is_finite($latitude) || !is_finite($longitude) || !is_finite($accuracy))
		{
			return false;
		}

		return abs($latitude) <= 90.0
			&& abs($longitude) <= 180.0
			&& ($latitude !== 0.0 || $longitude !== 0.0)
			&& $accuracy > 0.0
		;
	}

	/**
	 * @return array{latitude: ?float, longitude: ?float, isFresh: bool}|null
	 */
	private function findFreshPhonePoint(int $serverNow, int $userTimezone): ?array
	{
		$localDate = DailyStatsUpdater::localDateOf($serverNow, $userTimezone);
		$dayStart = DateTime::createFromTimestamp($localDate->getTimestamp() - $userTimezone);

		$phonePoint = $this->checkInRepository->findLastCheckInOfSourceSince(
			$this->userId,
			CheckInSource::MOBILE,
			$dayStart,
		);

		$isFresh = $phonePoint !== null
			&& $phonePoint['DATE_CREATE']->getTimestamp() >= $serverNow - self::MOBILE_PRIORITY_SEC
		;

		if (!$isFresh)
		{
			$stats = $this->checkInRepository->getDailyStatsByUsers([$this->userId], $localDate)[0] ?? null;

			if (!($stats['HAS_OPEN_ENTER'] ?? false))
			{
				return null;
			}
		}

		$hasPlace = $phonePoint !== null && ($phonePoint['LATITUDE'] !== 0.0 || $phonePoint['LONGITUDE'] !== 0.0);

		return [
			'latitude' => $hasPlace ? $phonePoint['LATITUDE'] : null,
			'longitude' => $hasPlace ? $phonePoint['LONGITUDE'] : null,
			'isFresh' => $isFresh,
		];
	}

	/**
	 * @param array{latitude: float, longitude: float, address: ?string, officeId: ?int} $place
	 */
	private function writeStay(
		array $place,
		int $serverNow,
		int $userTimezone,
		bool $divergent,
	): ?WebPresenceRejection
	{
		try
		{
			$lastWebPoint = $this->checkInRepository->findLastCheckInOfSourceSince(
				$this->userId,
				CheckInSource::WEB,
				DateTime::createFromTimestamp($serverNow - self::STAY_GAP_MAX_SEC),
			);

			$lastWebMoment = $lastWebPoint === null ? null : $lastWebPoint['DATE_CREATE']->getTimestamp();
			if ($lastWebMoment !== null && $lastWebMoment > $serverNow - WebPresenceStateProvider::MIN_SIGNAL_GAP_SEC)
			{
				return WebPresenceRejection::RATE_LIMIT;
			}

			$continues = $lastWebPoint !== null
				&& $this->continuesStay($lastWebPoint, $place, $serverNow, $userTimezone, $divergent)
			;

			$stored = $continues
				? $this->extendStay($lastWebPoint['ID'], $serverNow)
				: $this->openStay($place, $serverNow, $userTimezone, $divergent)
			;

			$stored = $stored && ($divergent || $this->confirmPresence($place, $serverNow, $userTimezone));
		}
		catch (\Throwable)
		{
			$stored = false;
		}

		return $stored ? null : WebPresenceRejection::STORAGE;
	}

	/**
	 * @param array{
	 *     ID: int,
	 *     DESCRIPTION: string,
	 *     DATE_CREATE: DateTime,
	 *     LATITUDE: float,
	 *     LONGITUDE: float,
	 *     USER_TIMEZONE: int,
	 *     DIVERGENT: bool,
	 *     OFFICE_ID: ?int,
	 * } $lastWebPoint
	 * @param array{latitude: float, longitude: float, address: ?string, officeId: ?int} $place
	 */
	private function continuesStay(
		array $lastWebPoint,
		array $place,
		int $serverNow,
		int $userTimezone,
		bool $divergent,
	): bool
	{
		if (
			$lastWebPoint['DESCRIPTION'] !== StayEvent::LEAVE->value
			|| ($lastWebPoint['OFFICE_ID'] !== null && $lastWebPoint['OFFICE_ID'] !== $place['officeId'])
		)
		{
			return false;
		}

		$leaveMoment = $lastWebPoint['DATE_CREATE']->getTimestamp();
		$leaveDate = DailyStatsUpdater::localDateOf($leaveMoment, $lastWebPoint['USER_TIMEZONE']);
		$nowDate = DailyStatsUpdater::localDateOf($serverNow, $userTimezone);

		if ($leaveDate->format('Y-m-d') !== $nowDate->format('Y-m-d'))
		{
			return false;
		}

		$distance = Distance::inMeters(
			$lastWebPoint['LATITUDE'],
			$lastWebPoint['LONGITUDE'],
			$place['latitude'],
			$place['longitude'],
		);

		return $distance <= self::STAY_RADIUS_METERS
			&& $lastWebPoint['DIVERGENT'] === $divergent
			&& !$this->hasBoundarySince($leaveMoment, $place, $serverNow, $divergent)
		;
	}

	/**
	 * @param array{latitude: float, longitude: float} $place
	 */
	private function hasBoundarySince(int $leaveMoment, array $place, int $serverNow, bool $divergent): bool
	{
		$checkIns = $this->checkInRepository->getCheckInsBetween(
			$this->userId,
			DateTime::createFromTimestamp($leaveMoment),
			DateTime::createFromTimestamp($serverNow),
			self::BOUNDARY_LOOKUP_LIMIT,
		);

		foreach ($checkIns as $checkIn)
		{
			if ($checkIn['ENTITY_TYPE'] === CheckInType::MANUAL->value)
			{
				return true;
			}

			if ($divergent || ($checkIn['LATITUDE'] === 0.0 && $checkIn['LONGITUDE'] === 0.0))
			{
				continue;
			}

			$distance = Distance::inMeters(
				$checkIn['LATITUDE'],
				$checkIn['LONGITUDE'],
				$place['latitude'],
				$place['longitude'],
			);

			if ($distance > self::STAY_RADIUS_METERS + self::DIVERGENCE_MARGIN_METERS)
			{
				return true;
			}
		}

		$workDayStart = $this->presenceService->findWorkDayStart($this->userId);

		return $workDayStart !== null && $workDayStart > $leaveMoment;
	}

	private function extendStay(int $leaveId, int $serverNow): bool
	{
		return $this->checkInRepository->updateDateCreateById($leaveId, DateTime::createFromTimestamp($serverNow));
	}

	/**
	 * @param array{latitude: float, longitude: float, address: ?string} $place
	 */
	private function confirmPresence(array $place, int $serverNow, int $userTimezone): bool
	{
		$point = $this->buildPoint($place, $serverNow, $userTimezone, null, false);

		return $this->presenceService->applyPoints($this->userId, [$point], $serverNow);
	}

	/**
	 * @param array{latitude: float, longitude: float, address: ?string} $place
	 */
	private function openStay(
		array $place,
		int $serverNow,
		int $userTimezone,
		bool $divergent,
		?int $officeId = null,
	): bool
	{
		$this->addBatch ??= new AddBatch();

		$result = $this->addBatch->executeBatch([
			$this->buildPoint($place, $serverNow - 1, $userTimezone, StayEvent::ENTER, $divergent)
				->setOfficeId($officeId),
			$this->buildPoint($place, $serverNow, $userTimezone, StayEvent::LEAVE, $divergent)
				->setOfficeId($officeId),
		]);

		if ($officeId === null)
		{
			return $result->isSuccess() && empty($result->getData()['rejected'] ?? []);
		}

		if ($result->isSuccess())
		{
			foreach ($result->getData()['checkIns'] ?? [] as $checkIn)
			{
				if ($checkIn['description'] === StayEvent::ENTER->value && $checkIn['id'] > 0)
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array{latitude: float, longitude: float, address: ?string} $place
	 */
	private function buildPoint(
		array $place,
		int $moment,
		int $userTimezone,
		?StayEvent $event,
		bool $divergent,
	): CheckInDto
	{
		$point = CheckInDto::createFromArray([
			'userId' => $this->userId,
			'entityType' => CheckInType::AUTOMATIC->value,
			'latitude' => $place['latitude'],
			'longitude' => $place['longitude'],
			'address' => $place['address'],
			'dateCreate' => $moment,
			'userTimezone' => $userTimezone,
			'description' => $event?->value,
		]);

		return $point->setSource(CheckInSource::WEB->value)->setDivergent($divergent);
	}
}
