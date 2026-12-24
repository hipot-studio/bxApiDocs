<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

use Bitrix\Mail\Public\Features\HistoryBackfillFeature;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;

/**
 * Switches and pace parameters of the background processing of the mail history.
 */
final class BackfillSettings
{
	public const OPTION_STOPPED = 'history_backfill_stopped';
	public const OPTION_WINDOW_DAYS = 'history_backfill_window_days';
	public const OPTION_STEP_PAUSE = 'history_backfill_step_pause';
	public const OPTION_SLOW_STEP_THRESHOLD = 'history_backfill_slow_step_threshold';
	public const OPTION_SLOW_STEP_FACTOR = 'history_backfill_slow_step_factor';
	public const OPTION_PROJECTION_STEP_MESSAGES = 'history_backfill_projection_step_messages';
	public const OPTION_PROJECTION_STEP_ROWS = 'history_backfill_projection_step_rows';
	public const OPTION_PROJECTION_WINDOW_ROWS = 'history_backfill_projection_window_rows';
	public const OPTION_COMPONENT_MAX_MESSAGES = 'history_backfill_component_max_messages';
	/**
	 * Moments from which the deferrals of the pass are taken back: a JSON object of them by mailbox, written when a
	 * mailbox may have recovered, or one number for every mailbox. Not a setting, it has no default.
	 */
	public const OPTION_RETRY_RESET = 'history_backfill_retry_reset';

	private const MODULE_ID = 'mail';
	private const SECONDS_IN_DAY = 86400;

	/** Fallbacks for empty or invalid values; they repeat default_option.php. */
	private const DEFAULTS = [
		self::OPTION_STOPPED => 'N',
		self::OPTION_WINDOW_DAYS => '60',
		self::OPTION_STEP_PAUSE => '30',
		self::OPTION_SLOW_STEP_THRESHOLD => '3',
		self::OPTION_SLOW_STEP_FACTOR => '9',
		self::OPTION_PROJECTION_STEP_MESSAGES => '100',
		self::OPTION_PROJECTION_STEP_ROWS => '75',
		self::OPTION_PROJECTION_WINDOW_ROWS => '150',
		self::OPTION_COMPONENT_MAX_MESSAGES => '1000',
	];

	private function __construct(
		public readonly bool $stopped,
		public readonly float $windowDays,
		public readonly int $stepPause,
		public readonly float $slowStepThreshold,
		public readonly int $slowStepFactor,
		public readonly int $projectionStepMessages,
		public readonly int $projectionStepRows,
		public readonly int $projectionWindowRows,
		public readonly int $componentMaxMessages,
		public readonly int $retryResetAt = 0,
		/** @var array<int, int> */
		public readonly array $mailboxRetryResets = [],
	)
	{
	}

	public static function read(): self
	{
		return self::readWith([Option::class, 'get']);
	}

	/**
	 * Reads the options without a default of the call, so an absent option takes the value of default_option.php;
	 * the constants of the class only replace an empty or invalid value.
	 *
	 * @param callable(string, string, string=): mixed $optionGet a getter with the contract of Option::get()
	 */
	public static function readWith(callable $optionGet): self
	{
		$values = [];
		foreach (array_keys(self::DEFAULTS) as $name)
		{
			$values[$name] = (string)$optionGet(self::MODULE_ID, $name);
		}
		$values[self::OPTION_RETRY_RESET] = (string)$optionGet(self::MODULE_ID, self::OPTION_RETRY_RESET);

		return self::fromValues($values);
	}

	/**
	 * @param array<string, string> $values raw option values by name; absent ones take defaults
	 */
	public static function fromValues(array $values): self
	{
		$values += self::DEFAULTS;

		return new self(
			stopped: $values[self::OPTION_STOPPED] === 'Y',
			windowDays: self::positiveFloat($values, self::OPTION_WINDOW_DAYS),
			stepPause: self::positiveInt($values, self::OPTION_STEP_PAUSE),
			slowStepThreshold: self::positiveFloat($values, self::OPTION_SLOW_STEP_THRESHOLD),
			slowStepFactor: self::positiveInt($values, self::OPTION_SLOW_STEP_FACTOR),
			projectionStepMessages: self::positiveInt($values, self::OPTION_PROJECTION_STEP_MESSAGES),
			projectionStepRows: self::positiveInt($values, self::OPTION_PROJECTION_STEP_ROWS),
			projectionWindowRows: self::positiveInt($values, self::OPTION_PROJECTION_WINDOW_ROWS),
			componentMaxMessages: self::positiveInt($values, self::OPTION_COMPONENT_MAX_MESSAGES),
			retryResetAt: self::retryResetForAll((string)($values[self::OPTION_RETRY_RESET] ?? '')),
			mailboxRetryResets: self::retryResetsByMailbox((string)($values[self::OPTION_RETRY_RESET] ?? '')),
		);
	}

	/** The moment from which the deferral of the mailbox is taken back, 0 when it never is. */
	public function retryResetOf(int $mailboxId): int
	{
		return max($this->retryResetAt, $this->mailboxRetryResets[$mailboxId] ?? 0);
	}

	private static function retryResetForAll(string $value): int
	{
		return preg_match('/^[0-9]+$/D', $value) === 1 ? (int)$value : 0;
	}

	/** @return array<int, int> */
	private static function retryResetsByMailbox(string $value): array
	{
		if (!str_starts_with($value, '{'))
		{
			return [];
		}
		try
		{
			$decoded = Json::decode($value);
		}
		catch (ArgumentException)
		{
			return [];
		}

		$resets = [];
		foreach ((array)$decoded as $mailboxId => $moment)
		{
			if ((int)$mailboxId > 0 && is_numeric($moment))
			{
				$resets[(int)$mailboxId] = max(0, (int)$moment);
			}
		}

		return $resets;
	}

	public function isStopped(): bool
	{
		return $this->stopped;
	}

	public function isFeatureEnabled(): bool
	{
		// Agents run without a user: rules bound to a user must not decide for the whole portal.
		return Feature::isEnabled(HistoryBackfillFeature::class, new Feature\Context(null));
	}

	/** Window W of the stretched start in seconds; a fraction of a day is kept to a second. */
	public function windowSeconds(): int
	{
		return max(1, (int)round($this->windowDays * self::SECONDS_IN_DAY));
	}

	private static function positiveInt(array $values, string $name): int
	{
		$value = trim((string)$values[$name]);
		if (preg_match('/^\d+$/', $value) === 1 && strlen($value) <= 9 && (int)$value > 0)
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
