<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\AiAgent\Access\EventHandler\AccessLifecycleEventHandler;

final class AgentAccessCleanupAgent
{
	private const RETRY_INTERVAL_SECONDS = 60;

	public static function schedule(int $templateId): void
	{
		$id = \CAgent::AddAgent(
			name: self::name($templateId),
			module: 'bizproc',
			interval: self::RETRY_INTERVAL_SECONDS,
			next_exec: \ConvertTimeStamp(time() + \CTimeZone::GetOffset() + self::RETRY_INTERVAL_SECONDS, 'FULL'),
			existError: false,
		);
		if (!$id)
		{
			throw new \RuntimeException('Unable to schedule deleted agent access cleanup');
		}
	}

	public static function run(int $templateId): string
	{
		try
		{
			if ((new AccessLifecycleEventHandler())->tryDropTemplate($templateId, onlyIfDeleted: true))
			{
				return '';
			}
		}
		catch (\Throwable)
		{
			// Keep the durable retry when the lock or a cleanup write fails again.
		}

		return self::name($templateId);
	}

	private static function name(int $templateId): string
	{
		return self::class . '::run(' . $templateId . ');';
	}
}
