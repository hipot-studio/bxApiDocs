<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\Date;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Integration\Intranet\AbsenceBatchService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverDayOffRepository;

/**
 * The drivers a distribution leaves out on a date: the absent and the fired. An absence whose type has a badge -
 * a vacation, a sick leave, a time off - takes the driver out for the whole date, even when it takes a part of it;
 * a schedule that did not answer for a driver leaves him at work. A user that is not active or is gone is fired.
 * A driver the logist marked as not working on the date is unavailable as well, with the absence `not_working`: a real
 * absence of the same date is shown as it is.
 *
 * The manual choice of a driver reads the same: it leaves out the fired and shows the absence of the absent. The day
 * of the runs shows the absence of the drivers of its groups.
 *
 * On a stand the fixture of absences, JSON `{"YYYY-MM-DD": {"<userId>": "absent"|"present"|"untrusted"}}`, answers
 * for the schedule about the drivers it lists on a date; it goes away together with the fixture of activities.
 *
 * @phpstan-type AbsenceKind array{trusted: bool, absence: ?array{kind: string, dateTo: string}}
 */
class DriverAvailability
{
	public const MODULE_ID = 'stafftrack';
	public const FIXTURE_OPTION_NAME = 'deliveries_absences_fixture';
	public const FIXTURE_ABSENT = 'absent';
	public const FIXTURE_PRESENT = 'present';
	public const FIXTURE_UNTRUSTED = 'untrusted';
	public const KIND_NOT_WORKING = 'not_working';

	/** The employees one call of the schedule of absences takes at most. */
	private const PORTION = 300;
	private const DATE_FORMAT = 'Y-m-d';

	private ?DriverDayOffRepository $dayOffs = null;

	public function __construct(?DriverDayOffRepository $dayOffs = null)
	{
		$this->dayOffs = $dayOffs;
	}

	/**
	 * Returns the drivers unavailable on the date.
	 *
	 * @param list<int> $driverIds
	 * @return array<int, true>
	 */
	public function unavailableOn(array $driverIds, Date $date): array
	{
		$availability = $this->availabilityOn($driverIds, $date);

		return array_fill_keys(array_keys($availability['absences']), true) + $availability['firedIds'];
	}

	/**
	 * Returns why drivers are unavailable on the date: the absence with a badge of each absent one and the fired.
	 *
	 * @param list<int> $driverIds
	 * @return array{
	 *     absences: array<int, array{kind: string, dateTo: string}>,
	 *     firedIds: array<int, true>,
	 * } dateTo is the last day of the absence, 'Y-m-d'
	 */
	public function availabilityOn(array $driverIds, Date $date): array
	{
		$driverIds = self::validIds($driverIds);
		if ($driverIds === [])
		{
			return ['absences' => [], 'firedIds' => []];
		}

		$absences = $this->absencesOf($driverIds, $date);

		$firedIds = [];
		$activeIds = array_flip($this->activeUserIds($driverIds));
		foreach ($driverIds as $driverId)
		{
			if (!isset($activeIds[$driverId]))
			{
				$firedIds[$driverId] = true;
			}
		}

		return ['absences' => $absences, 'firedIds' => $firedIds];
	}

	/**
	 * Returns the absence with a badge of each driver absent on the date, as {@see self::availabilityOn()} gives it,
	 * without asking who is fired.
	 *
	 * @param list<int> $driverIds
	 * @return array<int, array{kind: string, dateTo: string}> dateTo is the last day of the absence, 'Y-m-d'
	 */
	public function absencesOn(array $driverIds, Date $date): array
	{
		$driverIds = self::validIds($driverIds);

		return $driverIds === [] ? [] : $this->absencesOf($driverIds, $date);
	}

	/**
	 * @param list<int> $userIds no more than {@see self::PORTION}
	 * @param string $localDate 'Y-m-d'
	 * @return array<int, AbsenceKind>
	 */
	protected function absenceKinds(array $userIds, string $localDate): array
	{
		return (new AbsenceBatchService())->getAbsenceKinds($userIds, $localDate);
	}

	/**
	 * @param list<int> $driverIds
	 * @return array<int, true> the drivers marked as not working on the date
	 */
	protected function dayOffDriverIds(array $driverIds, Date $date): array
	{
		$this->dayOffs ??= new DriverDayOffRepository();

		return $this->dayOffs->listOn($date, $driverIds);
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	protected function activeUserIds(array $userIds): array
	{
		$rows = UserTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $userIds)
			->where('ACTIVE', 'Y')
			->fetchAll()
		;

		return array_values(array_map(static fn (array $row): int => (int)$row['ID'], $rows));
	}

	/**
	 * @param list<int> $driverIds
	 * @return list<int> unique positive identifiers
	 */
	private static function validIds(array $driverIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $driverIds),
			static fn (int $id): bool => $id > 0,
		)));
	}

	/**
	 * @param list<int> $driverIds unique positive identifiers
	 * @return array<int, array{kind: string, dateTo: string}>
	 */
	private function absencesOf(array $driverIds, Date $date): array
	{
		$localDate = $date->format(self::DATE_FORMAT);
		$kinds = $this->fixtureKinds($driverIds, $localDate);
		foreach (array_chunk(array_values(array_diff($driverIds, array_keys($kinds))), self::PORTION) as $portion)
		{
			$kinds += $this->absenceKinds($portion, $localDate);
		}

		$absences = [];
		foreach ($kinds as $driverId => $kind)
		{
			if ($kind['trusted'] && $kind['absence'] !== null)
			{
				$absences[(int)$driverId] = $kind['absence'];
			}
		}

		foreach (array_keys($this->dayOffDriverIds($driverIds, $date)) as $driverId)
		{
			$absences[$driverId] ??= ['kind' => self::KIND_NOT_WORKING, 'dateTo' => $localDate];
		}

		return $absences;
	}

	/**
	 * The answers the fixture of absences gives for the drivers it lists on the date.
	 *
	 * @param list<int> $driverIds
	 * @param string $localDate 'Y-m-d'
	 * @return array<int, AbsenceKind>
	 */
	private function fixtureKinds(array $driverIds, string $localDate): array
	{
		$json = Option::get(self::MODULE_ID, self::FIXTURE_OPTION_NAME, '');
		if ($json === '')
		{
			return [];
		}

		try
		{
			$fixture = Json::decode($json);
		}
		catch (ArgumentException)
		{
			return [];
		}

		$onDate = is_array($fixture) ? ($fixture[$localDate] ?? null) : null;
		if (!is_array($onDate))
		{
			return [];
		}

		$kinds = [];
		foreach ($driverIds as $driverId)
		{
			$kind = match ($onDate[$driverId] ?? null)
			{
				self::FIXTURE_ABSENT => [
					'trusted' => true,
					'absence' => ['kind' => self::FIXTURE_ABSENT, 'dateTo' => $localDate],
				],
				self::FIXTURE_PRESENT => ['trusted' => true, 'absence' => null],
				self::FIXTURE_UNTRUSTED => ['trusted' => false, 'absence' => null],
				default => null,
			};
			if ($kind !== null)
			{
				$kinds[$driverId] = $kind;
			}
		}

		return $kinds;
	}
}
