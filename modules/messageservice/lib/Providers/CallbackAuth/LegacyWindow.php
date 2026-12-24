<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;

/**
 * The 72-hour window that keeps in-flight callbacks of the pre-migration URL working.
 *
 * Both borders are module-wide plain options: the migration moment is a Unix UTC timestamp and
 * the end is the same timestamp plus WINDOW_SECONDS. The window closes on the boundary and is
 * closed while either option is missing or zero.
 */
final class LegacyWindow
{
	public const OPTION_MIGRATION_TIME = 'callback_migration_time';
	public const OPTION_WINDOW_END = 'callback_window_end';
	public const WINDOW_SECONDS = 259200;

	private const MODULE_ID = 'messageservice';

	public function isOpen(): bool
	{
		$migrationTime = $this->migrationTime();
		$end = (int)Option::get(self::MODULE_ID, self::OPTION_WINDOW_END, '0');

		return $migrationTime > 0 && $end > 0 && time() < $end;
	}

	public function isPreMigration(?DateTime $dateInsert): bool
	{
		$migrationTime = $this->migrationTime();

		return
			$dateInsert !== null
			&& $migrationTime > 0
			&& $dateInsert->getTimestamp() < $migrationTime
		;
	}

	public function isRecorded(): bool
	{
		return $this->migrationTime() > 0;
	}

	private function migrationTime(): int
	{
		return (int)Option::get(self::MODULE_ID, self::OPTION_MIGRATION_TIME, '0');
	}
}
