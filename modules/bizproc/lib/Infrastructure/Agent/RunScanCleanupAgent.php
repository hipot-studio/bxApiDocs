<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanCleanupCommand;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanCleanupResult;
use Bitrix\Main\Application;

/**
 * The cleanup of the run scanner tables once a day; while a step has more to do - its limit is reached, or the look
 * through the marks has not reached the end of the table - the next one follows soon.
 */
final class RunScanCleanupAgent
{
	public const PERIOD_SECONDS = 86400;

	public static function runAgent(): string
	{
		$settings = new RunScanSettings();
		$hasMore = false;

		try
		{
			/** @var RunScanCleanupResult $result */
			$result = (new RunScanCleanupCommand($settings->getCleanupBatchSize()))->run();
			$hasMore = $result->hasMore;
		}
		catch (\Throwable $exception)
		{
			// the next run repeats the step: a failure must not remove the schedule
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		global $pPERIOD;
		$pPERIOD = $hasMore ? $settings->getCleanupContinueSeconds() : self::PERIOD_SECONDS;

		return __METHOD__ . '();';
	}
}
