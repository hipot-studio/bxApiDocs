<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Pilot;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;

/**
 * Whether the portal is known to keep the marks of the version choice, and since when. The option behind
 * the answer is written by the migration alone, and only where the whole shape of the storage has been
 * confirmed at once: both tables, the range index and the key of the marks. A portal the code reached
 * ahead of the schema - an update that was not allowed to touch the base, a migration that stopped
 * halfway - therefore answers "not ready" and is never sent to a table that is not there.
 *
 * The answer costs no query of its own: the options of a module are read in one go per hit, and every
 * path asking here - the start of a process, the removal of one, the reader of a period - has already
 * paid for that read.
 */
final class PilotDiagnosticsReadiness
{
	private const MODULE_ID = 'bizproc';
	private const DIAGNOSTICS_SINCE_OPTION = 'pilot_diagnostics_since';

	public static function isReady(): bool
	{
		return self::storedSince() !== '';
	}

	/**
	 * The first moment a period may be trusted from; null while the portal was never known to store the
	 * marks, and null as well for a value the portal cannot read as a moment - a beginning nobody can
	 * place in time covers no period.
	 */
	public static function since(): ?DateTime
	{
		$since = self::storedSince();
		if ($since === '')
		{
			return null;
		}

		try
		{
			return new DateTime($since, 'Y-m-d H:i:s');
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private static function storedSince(): string
	{
		return (string)Option::get(self::MODULE_ID, self::DIAGNOSTICS_SINCE_OPTION, '');
	}
}
