<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

/**
 * The working days of an office as the storage keeps them: a mask of ISO days, Monday is the lowest bit
 * and Sunday the seventh. No days are kept as NULL, never as zero.
 */
final class OfficeWorkDays
{
	private const MONDAY = 1;
	private const SUNDAY = 7;

	/**
	 * Returns the mask of the days, or null for no days.
	 *
	 * @param int[] $days ISO days already validated by the card.
	 */
	public static function toMask(array $days): ?int
	{
		$mask = 0;
		foreach ($days as $day)
		{
			$mask |= self::bitOf($day);
		}

		return $mask === 0 ? null : $mask;
	}

	/**
	 * Returns the ISO days of the mask ascending. Bits beyond Sunday are not days.
	 *
	 * @return int[]
	 */
	public static function toDays(?int $mask): array
	{
		if ($mask === null || $mask <= 0)
		{
			return [];
		}

		$days = [];
		for ($day = self::MONDAY; $day <= self::SUNDAY; $day++)
		{
			if (($mask & self::bitOf($day)) !== 0)
			{
				$days[] = $day;
			}
		}

		return $days;
	}

	private static function bitOf(int $day): int
	{
		return 1 << ($day - self::MONDAY);
	}
}
