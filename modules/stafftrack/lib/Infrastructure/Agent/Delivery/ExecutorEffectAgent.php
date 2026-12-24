<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorEffectLog;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorEffectWorker;

final class ExecutorEffectAgent
{
	public static function run(): string
	{
		try
		{
			(new ExecutorEffectWorker())->run();
		}
		catch (\Throwable $exception)
		{
			ExecutorEffectLog::failure('queue', $exception::class);
		}

		return self::class . '::run();';
	}
}
