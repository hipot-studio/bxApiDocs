<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

/**
 * The goal "fewer cars": the routes of {@see OnTimeGoal} with as few drivers on the line as the stops allow. The
 * drivers come in one by one: the candidates with stops on the date are in from the start, the others come in by the
 * order of the drivers. A stop goes in time to a driver already in, by the first step of "on time". When none of them
 * has it in time, the next driver comes in only if he has it in time ("the others are late"); being late never saves
 * a car. When nobody has it in time even with a new driver, the stop goes late to a driver already in, by the second
 * step of "on time"; when it fits the day of none of them, the next driver comes in and takes it late. The candidates
 * of the scope left without stops are free.
 *
 * @phpstan-import-type Choice from OnTimeGoal
 */
class FewerCarsGoal extends OnTimeGoal
{
	public const REASON_FEWER_CARS = 'fewer_cars';
	public const REASON_OTHERS_LATE = 'others_late';

	protected function choose(array $stop, array $driverIds, bool &$shiftOverflow): ?array
	{
		$included = [];
		$others = [];
		foreach ($driverIds as $driverId)
		{
			if ($this->hasStops($driverId))
			{
				$included[] = $driverId;
			}
			else
			{
				$others[] = $driverId;
			}
		}

		$place = $this->bestPlace($stop, $included, false, $shiftOverflow);
		if ($place !== null)
		{
			return ['place' => $place, 'reasonCode' => self::REASON_FEWER_CARS];
		}

		foreach ($others as $driverId)
		{
			$place = $this->bestPlace($stop, [$driverId], false, $shiftOverflow);
			if ($place !== null)
			{
				return [
					'place' => $place,
					'reasonCode' => $included === [] ? self::REASON_FEWER_CARS : self::REASON_OTHERS_LATE,
				];
			}
		}

		$place = $this->bestPlace($stop, $included, true, $shiftOverflow);
		if ($place !== null)
		{
			return ['place' => $place, 'reasonCode' => self::REASON_LATE];
		}

		foreach ($others as $driverId)
		{
			$place = $this->bestPlace($stop, [$driverId], true, $shiftOverflow);
			if ($place !== null)
			{
				return ['place' => $place, 'reasonCode' => self::REASON_LATE];
			}
		}

		return null;
	}

	protected function freeOf(array $candidateDriverIds): array
	{
		return array_values(
			array_filter($candidateDriverIds, fn (int $driverId): bool => !$this->hasStops($driverId)),
		);
	}
}
