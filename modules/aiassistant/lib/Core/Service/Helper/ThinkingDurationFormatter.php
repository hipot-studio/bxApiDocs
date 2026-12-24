<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Helper;

use Bitrix\Main\Localization\Loc;

/**
 * One whole phrase per duration format ("Thought for 15 sec", "… 1 h 2 min") with #PLACEHOLDER#
 * counts and the verb included, so nothing is concatenated and each locale owns the unit spelling
 * and word order — verb-final locales (de, kz) place the verb after the duration inside the phrase.
 */
final class ThinkingDurationFormatter
{
	private const SECONDS_CODE = 'AIASSISTANT_THINKING_DURATION_SECONDS';
	private const MINUTES_CODE = 'AIASSISTANT_THINKING_DURATION_MINUTES';
	private const MINUTES_SECONDS_CODE = 'AIASSISTANT_THINKING_DURATION_MINUTES_SECONDS';
	private const HOURS_CODE = 'AIASSISTANT_THINKING_DURATION_HOURS';
	private const HOURS_MINUTES_CODE = 'AIASSISTANT_THINKING_DURATION_HOURS_MINUTES';

	public static function format(int $seconds): string
	{
		return self::durationPhrase(max(0, $seconds));
	}

	private static function durationPhrase(int $s): string
	{
		if ($s < 60)
		{
			return self::phrase(self::SECONDS_CODE, ['#SECONDS#' => $s]);
		}

		if ($s < 3600)
		{
			$minutes = intdiv($s, 60);
			$seconds = $s % 60;
			if ($seconds > 0)
			{
				return self::phrase(self::MINUTES_SECONDS_CODE, ['#MINUTES#' => $minutes, '#SECONDS#' => $seconds]);
			}

			return self::phrase(self::MINUTES_CODE, ['#MINUTES#' => $minutes]);
		}

		$hours = intdiv($s, 3600);
		$minutes = intdiv($s % 3600, 60);
		if ($minutes > 0)
		{
			return self::phrase(self::HOURS_MINUTES_CODE, ['#HOURS#' => $hours, '#MINUTES#' => $minutes]);
		}

		return self::phrase(self::HOURS_CODE, ['#HOURS#' => $hours]);
	}

	/** @param array<string, int> $counts */
	private static function phrase(string $code, array $counts): string
	{
		$replace = array_map('strval', $counts);
		$text = (string)Loc::getMessage($code, $replace);

		// A locale missing the phrase falls back to bare counts so the duration never vanishes.
		return $text !== '' ? $text : implode(' ', $replace);
	}
}
