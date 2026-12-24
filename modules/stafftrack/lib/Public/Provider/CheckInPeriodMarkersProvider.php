<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Application;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Geo\Geohash;
use Bitrix\StaffTrack\Internal\Integration\Timeman\WorkDayService;
use Bitrix\StaffTrack\Internal\Service\CheckIn\AggregatorEventMapper;
use Bitrix\StaffTrack\Internal\Service\CheckIn\CheckInDayRowsReader;
use Bitrix\StaffTrack\Internal\Service\CheckIn\PeriodPointStream;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\LocalPeriod;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarker;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarkerPage;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarkerPosition;
use Bitrix\StaffTrack\Public\Services\AddressCache;
use Bitrix\StaffTrack\Public\Services\AddressResolverService;
use Bitrix\StaffTrack\Public\Services\CheckInMarkerAggregator;

class CheckInPeriodMarkersProvider
{
	private const ZERO_COORDINATE = 1e-6;
	private const DAY_FORMAT = 'Y-m-d';
	// The bound of the time zone offset of a point, as in CheckInDayRowsReader::getWideDayBoundaries().
	private const MAX_TIMEZONE_OFFSET_SEC = 50400;
	private const REREAD_MARGIN_DAYS = 2;
	private const DAY_SEC = 86400;

	private readonly PeriodPointStream $stream;
	private readonly CheckInMarkerAggregator $aggregator;

	public function __construct(?PeriodPointStream $stream = null, ?CheckInMarkerAggregator $aggregator = null)
	{
		$this->stream = $stream ?? new PeriodPointStream();
		$this->aggregator = $aggregator ?? new CheckInMarkerAggregator();
	}

	/**
	 * Offset page of markers; a wrapper of getPage() kept for its callers.
	 *
	 * @param int[] $userIds
	 * @param list<string>|null $kinds
	 * @return list<PeriodMarker>
	 */
	public function getPageOfUsers(
		array $userIds,
		LocalPeriod $period,
		?array $kinds,
		int $limit,
		int $offset,
		int $viewerId = 0,
	): array
	{
		return $this->getPage($userIds, $period, $kinds, $limit, null, $offset, $viewerId)->markers;
	}

	/**
	 * Page of markers in the order employee -> time -> marker ID, after the position when it is given.
	 * The caller keeps $userIds ascending and the start of the position inside the reading window of the period.
	 *
	 * @param int[] $userIds
	 * @param list<string>|null $kinds
	 */
	public function getPage(
		array $userIds,
		LocalPeriod $period,
		?array $kinds,
		int $limit,
		?PeriodMarkerPosition $after = null,
		int $offset = 0,
		int $viewerId = 0,
	): PeriodMarkerPage
	{
		if ($limit <= 0 || $kinds === [])
		{
			return new PeriodMarkerPage([], null);
		}

		[$collected, $mayHaveMore] = $this->collectMarkers($userIds, $period, $kinds, $limit, $after, max(0, $offset));
		$markers = array_slice($collected, 0, $limit);
		$next = count($collected) > $limit || $mayHaveMore
			? PeriodMarkerPosition::fromMarker($markers[$limit - 1])
			: null;

		return new PeriodMarkerPage($this->fillAddresses($markers, $viewerId), $next);
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int> the users of the check-in rollout, in the given order
	 */
	protected function filterRolloutEnabled(array $userIds): array
	{
		$enabled = Feature::filterCheckInRolloutEnabled($userIds);

		return array_values(array_filter($userIds, static fn (int $userId): bool => $enabled[$userId] ?? false));
	}

	protected function now(): int
	{
		return time();
	}

	protected function findWorkDayClose(int $userId, int $windowStart, int $windowEnd): ?int
	{
		return WorkDayService::getDayOfWindow(
			$userId,
			$windowStart,
			$windowEnd,
			withBounds: false,
			withPauses: false,
		)['closedAtUnrestricted'];
	}

	protected function isGeoEncryptionAvailable(): bool
	{
		return Feature::isGeoEncryptionAvailable();
	}

	protected function findCachedAddress(float $latitude, float $longitude): ?string
	{
		return AddressCache::get(Geohash::encode($latitude, $longitude));
	}

	/**
	 * @param list<array{id: int, userId: int, latitude: float, longitude: float, time: int}> $points
	 */
	protected function queueAddresses(array $points, int $viewerId): void
	{
		$resolver = new AddressResolverService();
		if ($resolver->queueCheckIns($points, $viewerId))
		{
			Application::getInstance()->addBackgroundJob(static fn () => $resolver->resolveQueued());
		}
	}

	/**
	 * Collects the page and one marker more to tell whether another page follows. The marker more is looked for
	 * only among the rest of the markers of the employee who filled the page: other employees are not read for it,
	 * a query tells whether any of them may have points of the asked kinds. So a full page may be followed
	 * by an empty last one, but a look ahead never reads the routes of the rest of a department.
	 *
	 * @param int[] $userIds
	 * @param list<string>|null $kinds
	 * @return array{list<PeriodMarker>, bool} the markers, up to $limit + 1, and whether more may follow them
	 */
	private function collectMarkers(
		array $userIds,
		LocalPeriod $period,
		?array $kinds,
		int $limit,
		?PeriodMarkerPosition $after,
		int $offset,
	): array
	{
		if ($after !== null)
		{
			$userIds = array_filter($userIds, static fn (int $userId): bool => $userId >= $after->userId);
		}

		// Users outside the rollout leave before the stream: neither their folded days are decoded
		// nor their points tell whether another page follows.
		$userIds = $this->filterRolloutEnabled(array_values($userIds));
		$manualOnly = self::needsManualCheckIn($kinds);
		$skipped = 0;
		$collected = [];
		$candidates = $manualOnly
			? $this->stream->iterateUsersWithManualPoints($userIds, $period)
			: $this->stream->iterateUsersWithPoints($userIds, $period);
		foreach ($candidates as $userId)
		{
			$position = $after !== null && $after->userId === $userId ? $after : null;
			$userPeriod = $position === null ? $period : self::periodFromPosition($period, $position);
			foreach ($this->iterateUserMarkers($userId, $userPeriod) as $marker)
			{
				if ($kinds !== null && !in_array($marker->kind, $kinds, true))
				{
					continue;
				}

				if ($position !== null && PeriodMarkerPosition::fromMarker($marker)->compareTo($position) <= 0)
				{
					continue;
				}

				if ($skipped < $offset)
				{
					$skipped++;

					continue;
				}

				$collected[] = $marker;
				if (count($collected) > $limit)
				{
					return [$collected, true];
				}
			}

			if (count($collected) >= $limit)
			{
				$rest = array_slice($userIds, (int)array_search($userId, $userIds, true) + 1);

				return [$collected, $this->stream->mayHaveUsersWithPoints($rest, $period, $manualOnly)];
			}
		}

		return [$collected, false];
	}

	/**
	 * Manual and merged markers both come out of a manual check-in: an employee without one has none of them,
	 * so his route is not read.
	 *
	 * @param list<string>|null $kinds
	 */
	private static function needsManualCheckIn(?array $kinds): bool
	{
		return $kinds !== null
			&& $kinds !== []
			&& array_diff($kinds, [PeriodMarker::KIND_MANUAL, PeriodMarker::KIND_MERGED]) === [];
	}

	/**
	 * The period of the employee of the position starts two days before the earliest local day a point at the
	 * start of the position can fall on. A marker after the position never belongs to an earlier day, but its day
	 * is built from consecutive points of one local day: a point of an earlier day between them splits the day,
	 * and leaving it out would join them into other markers. Such a point follows a point of the day of the
	 * marker, so with offsets within 14 hours it lies at most 28 hours before that day starts.
	 */
	private static function periodFromPosition(LocalPeriod $period, PeriodMarkerPosition $position): LocalPeriod
	{
		$from = gmdate(
			self::DAY_FORMAT,
			$position->time - self::MAX_TIMEZONE_OFFSET_SEC - self::REREAD_MARGIN_DAYS * self::DAY_SEC,
		);
		$periodFrom = (string)$period->from->format(self::DAY_FORMAT);
		$periodTo = (string)$period->to->format(self::DAY_FORMAT);
		if ($from <= $periodFrom)
		{
			return $period;
		}

		return new LocalPeriod(new Date(min($from, $periodTo), self::DAY_FORMAT), $period->to);
	}

	/**
	 * @param list<PeriodMarker> $page
	 * @return list<PeriodMarker>
	 */
	private function fillAddresses(array $page, int $viewerId): array
	{
		if ($page === [] || !$this->isGeoEncryptionAvailable())
		{
			return $page;
		}

		$pending = [];
		$addressByCell = [];
		foreach ($page as $index => $marker)
		{
			if (!self::needsAddress($marker))
			{
				continue;
			}

			$cell = Geohash::encode((float)$marker->latitude, (float)$marker->longitude);
			$address = $addressByCell[$cell]
				??= (string)$this->findCachedAddress((float)$marker->latitude, (float)$marker->longitude);
			if ($address !== '')
			{
				$page[$index] = $marker->withAddress($address, false);

				continue;
			}

			$page[$index] = $marker->withAddress(null, true);
			$pending[] = [
				'id' => $marker->pointId,
				'userId' => $marker->userId,
				'latitude' => (float)$marker->latitude,
				'longitude' => (float)$marker->longitude,
				'time' => $marker->pointTime,
			];
		}

		if ($pending !== [])
		{
			$this->queueAddresses($pending, $viewerId);
		}

		return $page;
	}

	private static function needsAddress(PeriodMarker $marker): bool
	{
		if ($marker->address !== null || $marker->latitude === null || $marker->longitude === null)
		{
			return false;
		}

		return abs($marker->latitude) >= self::ZERO_COORDINATE || abs($marker->longitude) >= self::ZERO_COORDINATE;
	}

	/**
	 * @return \Generator<int, PeriodMarker>
	 */
	private function iterateUserMarkers(int $userId, LocalPeriod $period): \Generator
	{
		$dayRows = [];
		$dayDate = null;

		foreach ($this->stream->iterate($userId, $period) as $row)
		{
			if ($dayDate !== null && $row['LOCAL_DATE'] !== $dayDate)
			{
				yield from $this->buildDayMarkers($userId, $dayRows);
				$dayRows = [];
			}

			$dayDate = $row['LOCAL_DATE'];
			$dayRows[] = $row;
		}

		if ($dayDate !== null)
		{
			yield from $this->buildDayMarkers($userId, $dayRows);
		}
	}

	/**
	 * @param list<array> $rows
	 * @return list<PeriodMarker>
	 */
	private function buildDayMarkers(int $userId, array $rows): array
	{
		$userOffset = $this->resolveUserOffset($rows, $userId);
		$rowsById = [];
		foreach ($rows as $row)
		{
			$rowsById[$row['ID']] = $row;
		}

		$events = AggregatorEventMapper::fromRows($rows);
		[$windowStart, $windowEnd] = WorkDayService::getDayWindow(
			$rows[0]['DATE_CREATE']->getTimestamp(),
			$userOffset,
		);
		$dayClose = min($windowEnd - 1, $this->now());
		$markers = $this->aggregator->buildMarkers($events, $dayClose);

		$openStayStart = self::findOpenStayStart($markers, $dayClose);
		$endsWithWebStay = self::endsWithWebStay($markers);
		if ($openStayStart !== null || $endsWithWebStay)
		{
			$workDayClose = $this->findWorkDayClose($userId, $windowStart, $windowEnd);
			$closesOpenStay = $openStayStart !== null
				&& $workDayClose !== null
				&& $workDayClose >= $openStayStart
				&& $workDayClose < $dayClose
			;
			if ($closesOpenStay || ($endsWithWebStay && $workDayClose !== null))
			{
				$markers = $this->aggregator->buildMarkers(
					$events,
					$closesOpenStay ? $workDayClose : $dayClose,
					$workDayClose === null ? null : min($workDayClose, $dayClose),
				);
			}
		}

		$result = [];
		foreach ($markers as $marker)
		{
			$result[] = $this->toMarker($marker, $rowsById, $userId, $userOffset);
		}

		return $result;
	}

	/**
	 * @param array<int, array> $markers
	 */
	private static function endsWithWebStay(array $markers): bool
	{
		$last = null;
		foreach ($markers as $marker)
		{
			if ($last === null || (int)$marker['endTimestamp'] >= (int)$last['endTimestamp'])
			{
				$last = $marker;
			}
		}

		if ($last === null)
		{
			return false;
		}

		return match ($last['kind'])
		{
			CheckInMarkerAggregator::KIND_STAY => $last['sources'] === [CheckInSource::WEB->value],
			CheckInMarkerAggregator::KIND_MERGED => in_array(CheckInSource::WEB->value, $last['sources'], true),
			default => false,
		};
	}

	private static function findOpenStayStart(array $markers, int $dayClose): ?int
	{
		$start = null;
		foreach ($markers as $marker)
		{
			if ($marker['duration'] !== null && (int)$marker['endTimestamp'] === $dayClose)
			{
				$start = max($start ?? 0, (int)$marker['timestamp']);
			}
		}

		return $start;
	}

	/**
	 * @param array<int, array> $rowsById
	 */
	private function toMarker(array $marker, array $rowsById, int $userId, int $userOffset): PeriodMarker
	{
		$reference = $marker['kind'] === CheckInMarkerAggregator::KIND_MERGED && !empty($marker['auto'])
			? $marker['auto']
			: $marker['event'];
		$referenceRow = $rowsById[(int)($reference['id'] ?? 0)] ?? [];
		$start = (int)$marker['timestamp'];
		$duration = $marker['duration'] === null ? null : (int)$marker['duration'];
		$utcOffset = $userOffset + (int)date('Z', $start);
		$address = (string)($reference['address'] ?? '');
		if ($address === '')
		{
			$address = (string)($marker['event']['address'] ?? '');
		}

		return new PeriodMarker(
			id: (int)($marker['event']['id'] ?? 0),
			userId: $userId,
			kind: (string)$marker['kind'],
			time: DateTime::createFromTimestamp($start),
			endTime: $duration === null ? null : DateTime::createFromTimestamp((int)$marker['endTimestamp']),
			durationSec: $duration,
			observedDurationSec: $duration === null || $marker['observedDuration'] === null
				? null
				: (int)$marker['observedDuration'],
			utcOffsetSec: $utcOffset,
			localDate: gmdate('Y-m-d', $start + $utcOffset),
			sources: self::mapSources($marker),
			latitude: self::toCoordinate($reference['latitude'] ?? null),
			longitude: self::toCoordinate($reference['longitude'] ?? null),
			address: $address === '' ? null : $address,
			addressPending: false,
			geoRemoved: (bool)($referenceRow['GEO_REMOVED'] ?? false),
			pointId: (int)($reference['id'] ?? 0),
			pointTime: (int)($reference['timestamp'] ?? $start),
			description: self::mapDescription($marker),
		);
	}

	private static function mapDescription(array $marker): ?string
	{
		if ($marker['kind'] === CheckInMarkerAggregator::KIND_STAY)
		{
			return null;
		}

		$description = trim(Emoji::decode((string)($marker['event']['description'] ?? '')));

		return $description === '' ? null : $description;
	}

	/**
	 * @param list<array> $rows
	 */
	private function resolveUserOffset(array $rows, int $userId): int
	{
		foreach ($rows as $row)
		{
			if ($row['USER_TIMEZONE'] !== null)
			{
				return (int)$row['USER_TIMEZONE'];
			}
		}

		return CheckInDayRowsReader::resolveTimezoneOffset([], $userId);
	}

	/**
	 * @return list<string>
	 */
	private static function mapSources(array $marker): array
	{
		$sources = $marker['sources'] ?? [(int)($marker['event']['source'] ?? CheckInSource::MOBILE->value)];

		return array_values(array_unique(array_map(
			static fn (int $source): string => $source === CheckInSource::WEB->value
				? PeriodMarker::SOURCE_WEB
				: PeriodMarker::SOURCE_MOBILE,
			$sources,
		)));
	}

	private static function toCoordinate(mixed $value): ?float
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		return (float)$value;
	}
}
