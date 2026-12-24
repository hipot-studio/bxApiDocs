<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\AddressBook;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;

/**
 * Pace of the copy of contacts on mailbox sharing. A user who opens the mailbox gets the copy at once, bounded by
 * one portion; the background copy of the portal writes the way the recalculation does: a few rows a step,
 * a pause between the steps, a bounded number of rows a minute and a long step pushing the next one further.
 * The values are options to be changed without an update.
 */
final class ContactShareCopySettings
{
	/** Contacts the copy made on opening the mailbox may write at once. */
	public const OPTION_CHUNK_ROWS = 'contact_share_copy_chunk_rows';
	/** Rows a background step writes: contacts and their links with the mailbox together. */
	public const OPTION_STEP_ROWS = 'contact_share_copy_step_rows';
	/** Seconds at least between two background steps of the portal. */
	public const OPTION_STEP_PAUSE = 'contact_share_copy_step_pause';
	/** Rows a minute the portal writes on average. */
	public const OPTION_WINDOW_ROWS = 'contact_share_copy_window_rows';
	/** Unix time before which no background job of the portal copies; set after each portion. */
	public const OPTION_NEXT_AT = 'contact_share_copy_next_at';

	/** Named database lock: one copy of the portal writes at a time. */
	public const LOCK_NAME = 'mail_contact_share_copy';

	/** A step longer than this, in seconds, pushes the next one further by the factor, as the recalculation does. */
	public const SLOW_STEP_SECONDS = 3;
	public const SLOW_STEP_FACTOR = 10;

	private const MODULE_ID = 'mail';

	/** A copied contact is written together with its link with the mailbox. */
	private const ROWS_PER_CONTACT = 2;

	/** Fallbacks for empty or invalid values; they repeat default_option.php. */
	private const DEFAULTS = [
		self::OPTION_CHUNK_ROWS => '5000',
		self::OPTION_STEP_ROWS => '50',
		self::OPTION_STEP_PAUSE => '30',
		self::OPTION_WINDOW_ROWS => '75',
	];

	private function __construct(
		public readonly int $chunkRows,
		public readonly int $stepRows,
		public readonly int $stepPause,
		public readonly int $windowRows,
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
	 * @param array<string, string|int> $values raw option values by name; absent ones take defaults
	 */
	public static function fromValues(array $values): self
	{
		$values += self::DEFAULTS;

		return new self(
			chunkRows: self::positiveInt($values, self::OPTION_CHUNK_ROWS),
			stepRows: self::positiveInt($values, self::OPTION_STEP_ROWS),
			stepPause: self::positiveInt($values, self::OPTION_STEP_PAUSE),
			windowRows: self::positiveInt($values, self::OPTION_WINDOW_ROWS),
		);
	}

	/**
	 * Contacts of a background portion: each of them is written with its link, so the step keeps to its rows.
	 */
	public function stepContacts(): int
	{
		return max(1, intdiv($this->stepRows, self::ROWS_PER_CONTACT));
	}

	/**
	 * Seconds the portal waits before its next background step after writing the rows: the pause at least, the time
	 * the rows take at the rate of the minute otherwise; a long step multiplies the wait.
	 */
	public function waitFor(int $rows, float $duration = 0.0): int
	{
		$wait = max($this->stepPause, (int)ceil(max(0, $rows) * 60 / $this->windowRows));
		if ($duration > self::SLOW_STEP_SECONDS)
		{
			$wait *= self::SLOW_STEP_FACTOR;
		}

		return $wait;
	}

	/**
	 * Read past the option cache: a worker that runs many jobs would keep the time it saw first.
	 */
	public static function readNextAt(): int
	{
		$connection = Application::getConnection();
		$row = $connection->query(
			"SELECT VALUE FROM b_option WHERE MODULE_ID = '" . self::MODULE_ID . "' AND NAME = '"
			. $connection->getSqlHelper()->forSql(self::OPTION_NEXT_AT) . "'"
		)->fetch();

		return is_array($row) ? (int)$row['VALUE'] : 0;
	}

	public static function writeNextAt(int $time): void
	{
		Option::set(self::MODULE_ID, self::OPTION_NEXT_AT, (string)$time);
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
}
