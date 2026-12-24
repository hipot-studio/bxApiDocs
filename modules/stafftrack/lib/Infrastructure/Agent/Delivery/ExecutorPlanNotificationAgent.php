<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorEffectLog;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorPlanNotificationWorker;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorPlanReconciler;

final class ExecutorPlanNotificationAgent
{
	public static function run(): string
	{
		try
		{
			(new ExecutorPlanReconciler())->onDates();
			(new ExecutorPlanNotificationWorker())->run();
		}
		catch (\Throwable $exception)
		{
			ExecutorEffectLog::failure('plan agent', $exception::class);
		}

		return self::class . '::run();';
	}
}
