<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Agent\AddressBook;

use Bitrix\Main\Config\Option;

/**
 * Pace of the recalculation of the address book. The update binds it on all the portals at once,
 * so every portal keeps its own write rate low and starts at its own moment within a window; the values are options
 * to be changed without an update.
 */
final class ContactRecountSettings
{
	public const OPTION_STEP_ROWS = 'contact_recount_step_rows';
	public const OPTION_WINDOW_ROWS = 'contact_recount_window_rows';
	public const OPTION_STEP_PAUSE = 'contact_recount_step_pause';
	public const OPTION_STEP_MESSAGES = 'contact_recount_step_messages';
	public const OPTION_WINDOW_DAYS = 'contact_recount_window_days';

	/** A step longer than this tells of a loaded database: the next one waits SLOW_STEP_FACTOR times longer. */
	public const SLOW_STEP_THRESHOLD = 3.0;
	public const SLOW_STEP_FACTOR = 9;
	/** How often a closed recalculation looks at its flag and its moment of start. */
	public const CHECK_INTERVAL = 3600;

	private const MODULE_ID = 'mail';
	private const SECONDS_IN_DAY = 86400;
	private const SECONDS_IN_WINDOW = 60;

	/** Fallbacks for empty or invalid values; they repeat default_option.php. */
	private const DEFAULTS = [
		self::OPTION_STEP_ROWS => '50',
		self::OPTION_WINDOW_ROWS => '75',
		self::OPTION_STEP_PAUSE => '30',
		self::OPTION_STEP_MESSAGES => '100',
		self::OPTION_WINDOW_DAYS => '60',
	];

	private function __construct(
		public readonly int $stepRows,
		public readonly int $windowRows,
		public readonly int $stepPause,
		public readonly int $stepMessages,
		public readonly float $windowDays,
	)
	{
	}

	public static function read(): self
	{
		$values = [];
		foreach (array_keys(self::DEFAULTS) as $name)
		{
			$values[$name] = (string)Option::get(self::MODULE_ID, $name);
		}

		return self::fromValues($values);
	}

	/**
	 * @param array<string, string|int|float> $values raw option values by name; absent ones take defaults
	 */
	public static function fromValues(array $values): self
	{
		$values += self::DEFAULTS;

		return new self(
			stepRows: self::positiveInt($values, self::OPTION_STEP_ROWS),
			windowRows: self::positiveInt($values, self::OPTION_WINDOW_ROWS),
			stepPause: self::positiveInt($values, self::OPTION_STEP_PAUSE),
			stepMessages: self::positiveInt($values, self::OPTION_STEP_MESSAGES),
			windowDays: self::positiveFloat($values, self::OPTION_WINDOW_DAYS),
		);
	}

	public function windowSeconds(): int
	{
		return max(1, (int)round($this->windowDays * self::SECONDS_IN_DAY));
	}

	/**
	 * Seconds from the start of a step to the start of the next one: the pause, the time the written rows take
	 * at the rate of the window, and a long wait after a slow step — whichever is the latest.
	 */
	public function nextDelay(float $duration, int $rows): int
	{
		$delay = $this->stepPause;
		if ($rows > 0)
		{
			$delay = max($delay, (int)ceil(self::SECONDS_IN_WINDOW * $rows / $this->windowRows));
		}
		if ($duration > self::SLOW_STEP_THRESHOLD)
		{
			$delay = max($delay, (int)ceil($duration * (1 + self::SLOW_STEP_FACTOR)));
		}

		return $delay;
	}

	private static function positiveInt(array $values, string $name): int
	{
		$value = trim((string)$values[$name]);
		if (preg_match('/^\d{1,9}$/', $value) === 1 && (int)$value > 0)
		{
			return (int)$value;
		}

		return (int)self::DEFAULTS[$name];
	}

	private static function positiveFloat(array $values, string $name): float
	{
		$value = str_replace(',', '.', trim((string)$values[$name]));
		if (preg_match('/^\d{1,6}(\.\d+)?$/', $value) === 1 && (float)$value > 0)
		{
			return (float)$value;
		}

		return (float)self::DEFAULTS[$name];
	}
}
