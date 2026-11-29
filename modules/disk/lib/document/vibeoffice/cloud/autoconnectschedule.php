<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Cloud;

final class AutoConnectSchedule
{
	public const AGENT_NAME = 'Bitrix\\Disk\\Document\\Vibeoffice\\Box\\AutoConnectAgent::runAgent();';
	public const INTERVAL = 3600;
	public const MIN_INTERVAL = 60;

	/**
	 * Called from the agent run only: the next run comes at the journal's retry time
	 * when it is earlier than the regular hourly step. The agent's own interval is not changed.
	 */
	public static function comeBackAt(?int $nextAt, int $now): void
	{
		$period = self::periodFor($nextAt, $now);
		if ($period !== null)
		{
			global $pPERIOD;
			$pPERIOD = $period;
		}
	}

	public static function periodFor(?int $nextAt, int $now): ?int
	{
		// A retry time already in the past is left to the regular step: a portal that stopped being eligible
		// keeps its stale time and must not wake the agent every minute.
		if ($nextAt === null || $nextAt <= $now || $nextAt - $now >= self::INTERVAL)
		{
			return null;
		}

		return max(self::MIN_INTERVAL, $nextAt - $now);
	}

	public static function runSoon(int $now): bool
	{
		$agent = \CAgent::GetList([], ['MODULE_ID' => 'disk', '=NAME' => self::AGENT_NAME])->Fetch();
		if ($agent === false || \MakeTimeStamp($agent['NEXT_EXEC']) - \CTimeZone::GetOffset() <= $now)
		{
			return false;
		}

		return \CAgent::Update((int)$agent['ID'], [
			'NEXT_EXEC' => \ConvertTimeStamp($now + \CTimeZone::GetOffset(), 'FULL'),
		]) !== false;
	}
}
