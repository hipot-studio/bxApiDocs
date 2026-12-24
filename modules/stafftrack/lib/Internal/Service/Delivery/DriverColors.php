<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

class DriverColors
{
	/**
	 * The colors a driver gets on its own: every color of the design library the logist chooses the routes from, in
	 * the order they are given. The first ten carry a readable white number and are told apart; each next color is the
	 * one farthest from the colors before it, so the first 24 differ by CIEDE2000 10 at least. The page keeps the same
	 * palette in the same order.
	 */
	public const PALETTE = [
		'#0069e6',
		'#9f6a00',
		'#00789e',
		'#853af5',
		'#058449',
		'#4e2092',
		'#7a5100',
		'#506900',
		'#004780',
		'#056438',
		'#f89ecb',
		'#bbde4d',
		'#58d7d5',
		'#f9be74',
		'#1bce7b',
		'#b288f1',
		'#913670',
		'#88c8f8',
		'#f046b7',
		'#7fa800',
		'#188ae6',
		'#11a9d9',
		'#cfb0fd',
		'#c48300',
		'#0aa05b',
		'#00c0d5',
		'#3d4f00',
		'#58a4ff',
		'#6625c6',
		'#95c500',
		'#006484',
		'#614000',
		'#ff67cc',
		'#4de39e',
	];

	/**
	 * The colors of the former palettes that drivers still keep, each with the color of a near hue the page shows for
	 * it, the ten colors of a former palette as ten colors told apart. A kept former color shows as its new color unless
	 * another driver of the date shows that one ({@see self::shownOn()}).
	 */
	public const LEGACY_COLORS = [
		'#1e6fe0' => '#0069e6',
		'#ca5000' => '#9f6a00',
		'#00838f' => '#00789e',
		'#7c4ddb' => '#853af5',
		'#2d873c' => '#058449',
		'#c2185b' => '#913670',
		'#8a5a2b' => '#7a5100',
		'#6b7f00' => '#506900',
		'#3f4fb8' => '#004780',
		'#9c3fb0' => '#4e2092',
		'#2fc6f6' => '#0069e6',
		'#9dcf00' => '#506900',
		'#ffa900' => '#9f6a00',
		'#7b61ff' => '#853af5',
		'#00b4ac' => '#00789e',
		'#1f6ab5' => '#004780',
		'#d36ccc' => '#ff67cc',
		'#8d6e63' => '#7a5100',
		'#3fa66b' => '#058449',
		'#5c6bc0' => '#4e2092',
	];

	// The drivers who had stops this many days before today, or before the date when it is past, hold their colors
	// when a new driver gets one
	private const RECENT_DAYS = 30;

	/**
	 * @param Date|null $today the current date, the one of the server if not given
	 */
	public function __construct(
		private readonly DriverRepository $drivers = new DriverRepository(),
		private readonly StopRepository $stops = new StopRepository(),
		private readonly ?Date $today = null,
	)
	{
	}

	/**
	 * A driver without a color gets, of the colors of the palette the date does not show, the one the fewest drivers
	 * of the last month have, the first one of equals: the first color none of them has while there is one. Once the
	 * date shows them all, it gets the color of its ID. A driver counts while it has stops a month before today or
	 * later (before the date, when the date is past), so the drivers who left give their colors back and a date far
	 * ahead still counts the drivers working now. So each driver keeps a color of its own on every date while the
	 * working drivers fit the palette, and past that the colors are shared as evenly as they can be.
	 *
	 * @param list<int|null> $driverIds
	 * @return bool whether a driver got a color: the driver shows it on every date
	 */
	public function keepFor(Date $date, array $driverIds): bool
	{
		$driverIds = array_values(array_unique(array_filter(
			$driverIds,
			static fn (?int $id): bool => $id !== null && $id > 0,
		)));
		if ($driverIds === [])
		{
			return false;
		}

		$colorless = array_values(array_diff($driverIds, array_keys($this->drivers->listColors($driverIds))));
		if ($colorless === [])
		{
			return false;
		}

		$dateDriverIds = array_keys($this->stops->countByDriverOn($date));
		$colors = $this->drivers->listColors(array_values(array_unique([...$dateDriverIds, ...$colorless])));

		$takenOnDate = [];
		foreach (self::shownOn($dateDriverIds, $colors) as $color)
		{
			$takenOnDate[strtolower($color)] = true;
		}

		$holders = [];
		$recentDriverIds = $this->stops->driverIdsFrom($this->recentFrom($date));
		foreach ($this->drivers->listColors($recentDriverIds) as $color)
		{
			$color = self::shownColor($color);
			$holders[$color] = ($holders[$color] ?? 0) + 1;
		}

		foreach ($colorless as $driverId)
		{
			$color = self::leastHeld($holders, $takenOnDate) ?? self::PALETTE[abs($driverId) % count(self::PALETTE)];
			$this->drivers->addColorIfAbsent($driverId, $color);
			$holders[$color] = ($holders[$color] ?? 0) + 1;
			$takenOnDate[$color] = true;
		}

		return true;
	}

	/**
	 * The colors the drivers of a date show. A color of the palette or of the logist's own shows as it is, even when
	 * another driver of the date has it: the logist may have chosen it so. A color of the former palettes shows as its
	 * new color, unless a driver of the date already shows that one; of the drivers who share it, the one who got its
	 * color first keeps it. The drivers who give way show the first colors of the palette the date does not show, after
	 * every other driver has taken its own, so giving way moves no driver but the ones who share a color. A driver
	 * without a color is left out.
	 *
	 * @param list<int> $driverIds the drivers of the date, in any order, with repeats
	 * @param array<int, string> $colors driver id => stored color, in the order the drivers got their colors
	 * @return array<int, string> driver id => shown color
	 */
	public static function shownOn(array $driverIds, array $colors): array
	{
		$colors = array_intersect_key($colors, array_flip($driverIds));

		$shown = [];
		$taken = [];
		foreach ($colors as $driverId => $color)
		{
			if (!isset(self::LEGACY_COLORS[strtolower($color)]))
			{
				$shown[$driverId] = $color;
				$taken[strtolower($color)] = true;
			}
		}

		$givingWay = [];
		foreach ($colors as $driverId => $color)
		{
			$newColor = self::LEGACY_COLORS[strtolower($color)] ?? null;
			if ($newColor === null)
			{
				continue;
			}

			if (isset($taken[$newColor]))
			{
				$givingWay[$driverId] = $newColor;
				continue;
			}
			$shown[$driverId] = $newColor;
			$taken[$newColor] = true;
		}

		foreach ($givingWay as $driverId => $newColor)
		{
			$color = self::firstFree($taken) ?? $newColor;
			$shown[$driverId] = $color;
			$taken[$color] = true;
		}

		return $shown;
	}

	private function recentFrom(Date $date): Date
	{
		$today = $this->today ?? new Date();
		$anchor = $date->format('Y-m-d') < $today->format('Y-m-d') ? $date : $today;

		return (clone $anchor)->add('-' . self::RECENT_DAYS . ' days');
	}

	/**
	 * @param array<string, int> $holders shown color => drivers who have it
	 * @param array<string, true> $takenOnDate
	 */
	private static function leastHeld(array $holders, array $takenOnDate): ?string
	{
		$least = null;
		foreach (self::PALETTE as $color)
		{
			if (!isset($takenOnDate[$color]) && ($least === null || ($holders[$color] ?? 0) < ($holders[$least] ?? 0)))
			{
				$least = $color;
			}
		}

		return $least;
	}

	/**
	 * @param array<string, true> $taken
	 */
	private static function firstFree(array $taken): ?string
	{
		foreach (self::PALETTE as $color)
		{
			if (!isset($taken[$color]))
			{
				return $color;
			}
		}

		return null;
	}

	/**
	 * The color the page shows for a stored one when no other driver of the date shows it: a color of the former
	 * palette shows as its new color.
	 */
	private static function shownColor(string $stored): string
	{
		$color = strtolower($stored);

		return self::LEGACY_COLORS[$color] ?? $color;
	}
}
