<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\CheckIn;

use Bitrix\StaffTrack\Public\Provider\CheckInFocus;
use Bitrix\StaffTrack\Public\Services\CheckInMarkerAggregator;

final class RouteWebPayload
{
	private const COORDINATE_KEYS = ['lat', 'lon'];

	private const TRACK_KEYS = [
		'id',
		'lat',
		'lon',
		'time',
		'gapBefore',
		'address',
		'gapBeforeSec',
		'pausedBeforeSec',
	];

	private const MARKER_KEYS = [
		'id',
		'kind',
		'lat',
		'lon',
		'address',
		'time',
		'duration',
		'observedDuration',
		'description',
		'files',
		'auto',
		'dateCreate',
		'sources',
		'divergent',
	];

	private const POINT_SCOPE = 'point';

	private const DAY_KEYS = [
		'isDayClosed',
		'serverNow',
		'isDayLive',
		'dayStartTimestamp',
		'dayCloseTimestamp',
		'headGapSec',
		'headPausedSec',
		'tailPausedSec',
		'tailPauseOpen',
		'durationsSuppressed',
	];

	/**
	 * @param array<string, mixed> $day
	 * @param array{id?: mixed, name?: mixed, workPosition?: mixed, avatar?: mixed} $employee
	 * @param array{checkInId: int, markerId: int|null, isToday: bool}|null $focus
	 * @return array<string, mixed>
	 */
	public static function format(
		array $day,
		array $employee,
		string $pullTag,
		?array $focus = null,
		bool $isToday = true,
	): array
	{
		$payload = [
			'employee' => self::formatEmployee($employee),
			'pullTag' => $pullTag,
			'track' => self::formatPoints($day['track'] ?? [], self::TRACK_KEYS),
			'markers' => self::formatPoints($day['markers'] ?? [], self::MARKER_KEYS),
			'isToday' => $isToday,
		];

		foreach (self::DAY_KEYS as $key)
		{
			if (array_key_exists($key, $day))
			{
				$payload[$key] = $day[$key];
			}
		}

		if ($focus !== null)
		{
			$payload['focus'] = $focus;
		}

		return $payload;
	}

	/**
	 * @param array{id?: mixed, name?: mixed, workPosition?: mixed, avatar?: mixed} $employee
	 * @param list<array<string, mixed>> $files
	 * @return array<string, mixed>
	 */
	public static function formatPoint(array $employee, array $files, CheckInFocus $checkIn): array
	{
		return [
			'employee' => self::formatEmployee($employee),
			'pullTag' => '',
			'track' => [],
			'markers' => [
				[
					'id' => $checkIn->checkInId,
					'kind' => CheckInMarkerAggregator::KIND_MANUAL,
					'lat' => $checkIn->lat,
					'lon' => $checkIn->lon,
					'address' => $checkIn->address,
					'time' => $checkIn->timestamp,
					'dateCreate' => $checkIn->dateCreate,
					'description' => $checkIn->description,
					'files' => $files,
				],
			],
			'focus' => [
				'checkInId' => $checkIn->checkInId,
				'markerId' => $checkIn->checkInId,
				'isToday' => $checkIn->isToday,
			],
			'scope' => self::POINT_SCOPE,
			'isToday' => $checkIn->isToday,
		];
	}

	/**
	 * @param array{id?: mixed, name?: mixed, workPosition?: mixed, avatar?: mixed} $employee
	 * @return array{id: int, name: string, workPosition: string, avatar: ?string}
	 */
	private static function formatEmployee(array $employee): array
	{
		$avatar = (string)($employee['avatar'] ?? '');

		return [
			'id' => (int)($employee['id'] ?? 0),
			'name' => (string)($employee['name'] ?? ''),
			'workPosition' => (string)($employee['workPosition'] ?? ''),
			'avatar' => $avatar === '' ? null : $avatar,
		];
	}

	/**
	 * @param array<int, array<string, mixed>> $points
	 * @param string[] $allowedKeys
	 * @return array<int, array<string, mixed>>
	 */
	private static function formatPoints(array $points, array $allowedKeys): array
	{
		return array_map(
			static fn(array $point): array => self::filterPointKeys($point, $allowedKeys),
			array_values($points),
		);
	}

	/**
	 * @param array<string, mixed> $point
	 * @param string[] $allowedKeys
	 * @return array<string, mixed>
	 */
	private static function filterPointKeys(array $point, array $allowedKeys): array
	{
		$formatted = [];
		foreach ($allowedKeys as $key)
		{
			if (array_key_exists($key, $point))
			{
				$formatted[$key] = $point[$key];
			}
		}

		foreach (self::COORDINATE_KEYS as $key)
		{
			if (isset($formatted[$key]))
			{
				$formatted[$key] = (float)$formatted[$key];
			}
		}

		return $formatted;
	}
}
