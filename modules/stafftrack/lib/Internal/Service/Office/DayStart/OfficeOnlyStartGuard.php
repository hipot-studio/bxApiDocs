<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\DayStart;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\Service\NodeSettingsService;
use Bitrix\StaffTrack\Internal\Integration\Intranet\DayAbsenceReader;
use Bitrix\StaffTrack\Internal\Integration\Timeman\TimeZoneService;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;

/**
 * The ban of a manual start of the work day outside the offices of the portal (SC-008). Work time tracking asks it
 * before a new day or shift is written; the answer cancels the start with the text for the employee or lets it go
 * on, marked with the status of its place when the place is not known to be in an office.
 *
 * The ban holds where the setting is on in a department of the employee, the employee is assigned to an office and
 * has no absence on the day. An absence that could not be read does not block (AC-050), and the automatic start is
 * never banned: it starts only in the zone of the own office anyway (AC-055).
 *
 * A located point whose circle of accuracy touches no office zone blocks the start. If a client supports retry,
 * a missing place asks it to repeat the start with a location. Otherwise a missing or uncertain place lets the
 * day start with the appropriate status.
 */
class OfficeOnlyStartGuard
{
	public const MESSAGE_OUTSIDE = 'STAFFTRACK_OFFICE_ONLY_START_OUTSIDE';
	private const MESSAGE_LOCATION_REQUIRED = 'STAFFTRACK_OFFICE_ONLY_START_LOCATION_REQUIRED';

	public const LOCATION_STATUS_UNKNOWN = 'unknown';
	public const LOCATION_STATUS_DENIED = 'denied';

	/** The statuses of a place the client sends with a start. */
	private const PLACE_LOCATED = 'located';
	private const PLACE_DENIED = 'denied';
	private const PLACE_UNAVAILABLE = 'unavailable';

	/**
	 * Where the text of a cancel comes from while the language of the employee has no translation of it: work time
	 * tracking lets a start without a text go on. Russian is the source language and always has the phrase.
	 */
	private const MESSAGE_FALLBACK_LANGUAGES = ['en', 'ru'];

	public function __construct(
		private readonly ?DayStartAdmission $admission = null,
		private readonly ?PresenceService $presenceService = null,
		private readonly ?OfficeZoneMatcher $zoneMatcher = null,
		private readonly ?DayAbsenceReader $absenceReader = null,
		private readonly ?DayStartAnalytics $analytics = null,
	)
	{
	}

	/**
	 * Whether a manual start of the employee is weighed against the offices at the moment. The cheap conditions go
	 * first: on a portal without the feature a start pays no query of the settings, the offices or the absences.
	 */
	public function isEffective(int $userId, ?int $now = null): bool
	{
		if ($userId <= 0 || !$this->getAdmission()->isPortalAdmitted())
		{
			return false;
		}

		if (!$this->isOfficeOnlyStartEnabled($userId) || $this->getPresenceService()->getOfficeZone($userId) === null)
		{
			return false;
		}

		$day = $this->getLocalDay($userId, $now ?? time());

		return $this->getAbsenceReader()->hasAbsence($userId, $day) === false;
	}

	/**
	 * @param array{status?: mixed, latitude?: mixed, longitude?: mixed, accuracy?: mixed}|null $location the place
	 *     the client sent with the start, null when it sent none
	 * @return array{blocked: bool, message: ?string, locationStatus: ?string, errorId?: string}
	 */
	public function evaluate(
		int $userId,
		bool $isAutoStart,
		?array $location,
		?int $now = null,
		bool $supportsStartLocationRetry = false,
	): array
	{
		if ($isAutoStart || !$this->isEffective($userId, $now))
		{
			return self::letThrough(null);
		}

		$place = $location['status'] ?? null;
		$point = $location !== null && $place === self::PLACE_LOCATED ? self::pointOf($location) : null;
		if ($point === null)
		{
			if ($supportsStartLocationRetry && $place !== self::PLACE_DENIED && $place !== self::PLACE_UNAVAILABLE)
			{
				return [
					'blocked' => true,
					'message' => self::readMessage(self::MESSAGE_LOCATION_REQUIRED),
					'locationStatus' => null,
					'errorId' => 'START_LOCATION_REQUIRED',
				];
			}

			return $this->letThroughWithStatus(
				$place === self::PLACE_DENIED ? self::LOCATION_STATUS_DENIED : self::LOCATION_STATUS_UNKNOWN,
			);
		}

		$match = $this->getZoneMatcher()->matchAnyOffice($point['latitude'], $point['longitude'], $point['accuracy']);

		return match ($match)
		{
			ZoneMatch::Outside => $this->block(),
			ZoneMatch::Uncertain => $this->letThroughWithStatus(self::LOCATION_STATUS_UNKNOWN),
			ZoneMatch::Inside => self::letThrough(null),
			// The offices were removed while the start was being decided: there is nothing left to ban by
			ZoneMatch::NoOffice => self::letThrough(null),
		};
	}

	/**
	 * The setting is read through the adapter of the structure, which is final; the seam is the method itself.
	 */
	protected function isOfficeOnlyStartEnabled(int $userId): bool
	{
		return (new NodeSettingsService())->isOfficeOnlyStartEnabled($userId);
	}

	/**
	 * The date of the employee at the moment, in the zone work time tracking keeps his day in: an absence is a
	 * calendar date. Without work time tracking the date of the server is taken.
	 */
	private function getLocalDay(int $userId, int $now): Date
	{
		$offset = ServiceLocator::getInstance()
			->get(TimeZoneService::class)
			->getEmployeeOffsetFromServer($userId, $now)
		;

		return new Date(date('Y-m-d', $now + ($offset ?? 0)), 'Y-m-d');
	}

	/**
	 * @return array{blocked: bool, message: ?string, locationStatus: ?string}
	 */
	private function block(): array
	{
		$this->getAnalytics()->sendOfficeOnlyBlocked();

		return [
			'blocked' => true,
			'message' => self::readMessage(self::MESSAGE_OUTSIDE),
			'locationStatus' => null,
		];
	}

	private static function readMessage(string $key): ?string
	{
		foreach ([null, ...self::MESSAGE_FALLBACK_LANGUAGES] as $language)
		{
			$message = Loc::getMessage($key, null, $language);
			if ($message !== null && trim($message) !== '')
			{
				return $message;
			}
		}

		return null;
	}

	/**
	 * @return array{blocked: bool, message: ?string, locationStatus: ?string}
	 */
	private function letThroughWithStatus(string $status): array
	{
		$this->getAnalytics()->sendOfficeOnlyStatus($status);

		return self::letThrough($status);
	}

	/**
	 * @return array{blocked: bool, message: ?string, locationStatus: ?string}
	 */
	private static function letThrough(?string $status): array
	{
		return [
			'blocked' => false,
			'message' => null,
			'locationStatus' => $status,
		];
	}

	/**
	 * A located place without a numeric point is treated as a missing place.
	 *
	 * @param array<mixed> $location
	 * @return array{latitude: float, longitude: float, accuracy: ?float}|null
	 */
	private static function pointOf(array $location): ?array
	{
		$latitude = $location['latitude'] ?? null;
		$longitude = $location['longitude'] ?? null;
		$accuracy = $location['accuracy'] ?? null;

		if (!is_numeric($latitude) || !is_numeric($longitude) || ($accuracy !== null && !is_numeric($accuracy)))
		{
			return null;
		}

		return [
			'latitude' => (float)$latitude,
			'longitude' => (float)$longitude,
			'accuracy' => $accuracy === null ? null : (float)$accuracy,
		];
	}

	private function getAdmission(): DayStartAdmission
	{
		return $this->admission ?? new DayStartAdmission();
	}

	private function getPresenceService(): PresenceService
	{
		return $this->presenceService ?? new PresenceService();
	}

	private function getZoneMatcher(): OfficeZoneMatcher
	{
		return $this->zoneMatcher ?? new OfficeZoneMatcher();
	}

	private function getAbsenceReader(): DayAbsenceReader
	{
		return $this->absenceReader ?? new DayAbsenceReader();
	}

	private function getAnalytics(): DayStartAnalytics
	{
		return $this->analytics ?? new DayStartAnalytics();
	}
}
