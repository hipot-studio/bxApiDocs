<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\RunTooLong;

use Bitrix\Main\Localization\Loc;

/**
 * The short text of the duration of a run, e.g. «1 ч 20 мин»: days, hours and minutes, at most the two highest
 * units that are not zero, rounded down to minutes. Written in the current language of Loc.
 */
final class RunDurationFormatter
{
	/** phrase => seconds in the unit, from the highest unit */
	private const UNITS = [
		'BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_DURATION_DAYS' => 86400,
		'BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_DURATION_HOURS' => 3600,
		'BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_DURATION_MINUTES' => 60,
	];
	private const MAX_UNITS = 2;

	public function format(int $seconds): string
	{
		$rest = max(0, $seconds);
		$parts = [];
		foreach (self::UNITS as $phrase => $unitSeconds)
		{
			$value = intdiv($rest, $unitSeconds);
			$rest %= $unitSeconds;
			if ($value > 0)
			{
				$parts[] = $this->formatUnit($phrase, $value);
			}

			if (count($parts) === self::MAX_UNITS)
			{
				break;
			}
		}

		if ($parts === [])
		{
			$parts[] = $this->formatUnit('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_DURATION_MINUTES', 0);
		}

		return implode(' ', $parts);
	}

	private function formatUnit(string $phrase, int $value): string
	{
		return (string)Loc::getMessage($phrase, ['#VALUE#' => (string)$value]);
	}
}
