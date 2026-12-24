<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Diag\LoggerFactory;

final class ExecutorEffectLog
{
	private const LOGGER_ID = 'stafftrack.executorEffect';

	public static function failure(string $operation, string $reason): void
	{
		try
		{
			$logger = (new LoggerFactory())->createById(self::LOGGER_ID);
			if ($logger !== null)
			{
				$logger->warning('Executor effect {operation}: {reason}', ['operation' => $operation, 'reason' => $reason]);

				return;
			}

			error_log('StaffTrack executor effect ' . $operation . ': ' . $reason);
		}
		catch (\Throwable)
		{
			// Diagnostics must not change the state of an effect or the receipt.
		}
	}
}
