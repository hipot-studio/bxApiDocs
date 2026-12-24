<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * @phpstan-import-type SheetStop from StopRepository
 */
class SheetNumbers
{
	/**
	 * @param list<SheetStop> $runStops
	 * @return array<int, int>
	 */
	public function numbers(array $runStops): array
	{
		$groups = [];
		foreach ($runStops as $stop)
		{
			if ($stop['driverId'] !== null)
			{
				$groups[$stop['driverId']][] = $stop;
			}
		}

		$listOrder = new ListOrder();
		$numbers = [];
		foreach ($groups as $groupStops)
		{
			foreach ($listOrder->sort($groupStops, true) as $index => $stop)
			{
				$numbers[$stop['id']] = $index + 1;
			}
		}

		return $numbers;
	}

	/**
	 * @param list<SheetStop> $runStops
	 * @return list<int>
	 */
	public function changedDriverIds(array $runStops): array
	{
		$numberedDriverIds = [];
		foreach ($runStops as $stop)
		{
			if ($stop['driverId'] !== null && $stop['issueId'] !== null && $stop['issuedNumber'] !== null)
			{
				$numberedDriverIds[$stop['driverId']] = true;
			}
		}
		if ($numberedDriverIds === [])
		{
			return [];
		}

		$numberedStops = array_values(array_filter(
			$runStops,
			static fn(array $stop): bool => $stop['driverId'] !== null && isset($numberedDriverIds[$stop['driverId']]),
		));
		$numbers = $this->numbers($numberedStops);
		$driverIds = [];
		foreach ($numberedStops as $stop)
		{
			if ($stop['driverId'] !== null && $this->isMoved($stop, $numbers[$stop['id']]))
			{
				$driverIds[$stop['driverId']] = $stop['driverId'];
			}
		}
		sort($driverIds);

		return $driverIds;
	}

	/**
	 * @param list<SheetStop> $runStops
	 * @return array<int, int>
	 */
	public function missingIssuedNumbers(array $runStops): array
	{
		$numbers = $this->numbers($runStops);
		$missing = [];
		foreach ($runStops as $stop)
		{
			if (isset($numbers[$stop['id']]) && $stop['issueId'] !== null && $stop['issuedNumber'] === null)
			{
				$missing[$stop['id']] = $numbers[$stop['id']];
			}
		}

		return $missing;
	}

	/**
	 * @param list<SheetStop> $runStops
	 * @param list<int> $newStopIds
	 * @return array<int, array{number: int, mark: string|null}>
	 */
	public function sheetAfterIssue(array $runStops, array $newStopIds): array
	{
		$newStopIds = array_fill_keys($newStopIds, true);
		$stopsById = [];
		$issuedDriverIds = [];
		foreach ($runStops as $stop)
		{
			$stopsById[$stop['id']] = $stop;
			if ($stop['driverId'] !== null && $stop['issueId'] !== null && !isset($newStopIds[$stop['id']]))
			{
				$issuedDriverIds[$stop['driverId']] = true;
			}
		}

		$sheet = [];
		foreach ($this->numbers($runStops) as $stopId => $number)
		{
			$stop = $stopsById[$stopId];
			$isNew = isset($newStopIds[$stopId]);
			if (!$isNew && $stop['issueId'] === null)
			{
				continue;
			}

			$mark = null;
			if ($isNew && isset($issuedDriverIds[$stop['driverId']]))
			{
				$mark = StopRepository::SHEET_MARK_NEW;
			}
			elseif ($this->isMoved($stop, $number))
			{
				$mark = StopRepository::SHEET_MARK_MOVED;
			}

			$sheet[$stopId] = ['number' => $number, 'mark' => $mark];
		}

		return $sheet;
	}

	/**
	 * @param SheetStop $stop
	 */
	private function isMoved(array $stop, int $number): bool
	{
		return $stop['issueId'] !== null && $stop['issuedNumber'] !== null && $stop['issuedNumber'] !== $number;
	}
}
