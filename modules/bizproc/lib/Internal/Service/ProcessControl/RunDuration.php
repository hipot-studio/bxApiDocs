<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessCompletedTrigger;
use Bitrix\Main\Localization\Loc;

/**
 * Duration of a run for the node «Процесс завершён»: calendar seconds from its start to the event,
 * the condition «Длительность» and the text of the field «Длительность».
 */
final class RunDuration
{
	public const UNIT_SECONDS = [
		ProcessCompletedTrigger::UNIT_MINUTES => 60,
		ProcessCompletedTrigger::UNIT_HOURS => 3600,
		ProcessCompletedTrigger::UNIT_DAYS => 86400,
	];

	private const FORMAT_PARTS = [
		'BIZPROC_PROCESS_COMPLETED_TRIGGER_DURATION_DAYS' => 86400,
		'BIZPROC_PROCESS_COMPLETED_TRIGGER_DURATION_HOURS' => 3600,
		'BIZPROC_PROCESS_COMPLETED_TRIGGER_DURATION_MINUTES' => 60,
		'BIZPROC_PROCESS_COMPLETED_TRIGGER_DURATION_SECONDS' => 1,
	];

	private const FORMAT_PARTS_LIMIT = 2;

	public static function calculate(mixed $startedAt, mixed $eventAt): ?int
	{
		$start = self::toTimestamp($startedAt);
		$end = self::toTimestamp($eventAt);

		if ($start === null || $end === null)
		{
			return null;
		}

		return max(0, $end - $start);
	}

	public static function normalizeValue(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1)
		{
			$value = (int)$value;
		}

		if (!is_int($value))
		{
			return null;
		}

		$isInRange =
			$value >= ProcessCompletedTrigger::DURATION_VALUE_MIN
			&& $value <= ProcessCompletedTrigger::DURATION_VALUE_MAX
		;

		return $isInRange ? $value : null;
	}

	public static function matches(string $mode, ?int $value, string $unit, ?int $duration): bool
	{
		if ($mode === ProcessCompletedTrigger::MODE_ANY)
		{
			return true;
		}

		$unitSeconds = self::UNIT_SECONDS[$unit] ?? null;
		if ($unitSeconds === null || $value === null || $duration === null)
		{
			return false;
		}

		$threshold = $value * $unitSeconds;

		return match ($mode)
		{
			ProcessCompletedTrigger::MODE_MORE => $duration > $threshold,
			ProcessCompletedTrigger::MODE_LESS => $duration < $threshold,
			default => false,
		};
	}

	/**
	 * Two leading non-zero units, the lower ones are dropped without rounding: 4800 is «1 ч 20 мин».
	 */
	public static function format(int $seconds): string
	{
		$rest = max(0, $seconds);
		$parts = [];

		foreach (self::FORMAT_PARTS as $messageCode => $unitSeconds)
		{
			$count = intdiv($rest, $unitSeconds);
			$rest %= $unitSeconds;

			if ($count > 0)
			{
				$parts[] = self::formatPart($messageCode, $count);
			}

			if (count($parts) === self::FORMAT_PARTS_LIMIT)
			{
				break;
			}
		}

		if ($parts === [])
		{
			return self::formatPart('BIZPROC_PROCESS_COMPLETED_TRIGGER_DURATION_SECONDS', 0);
		}

		return implode(' ', $parts);
	}

	private static function formatPart(string $messageCode, int $count): string
	{
		return (string)Loc::getMessage($messageCode, ['#VALUE#' => $count]);
	}

	private static function toTimestamp(mixed $value): ?int
	{
		$timestamp = filter_var($value, FILTER_VALIDATE_INT);

		return $timestamp !== false && $timestamp > 0 ? $timestamp : null;
	}
}
