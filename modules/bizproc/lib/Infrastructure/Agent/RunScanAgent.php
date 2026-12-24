<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassCommand;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassResult;
use Bitrix\Main\Application;

/**
 * The pass of the run scanner every interval. While the flag of the process control nodes is off, the pass leaves
 * at once. While a source catches up and fires, the next pass comes the catch-up interval after the start of this one
 * ({@see RunScanSettings::getNextPassSeconds()}); a skipped or failed pass keeps the interval.
 */
final class RunScanAgent
{
	public static function runAgent(): string
	{
		$settings = new RunScanSettings();
		try
		{
			$result = (new RunScanPassCommand())->run();
			$period = $result instanceof RunScanPassResult
				? $settings->getNextPassSeconds($result->isCatchingUp(), $result->getPassSeconds())
				: $settings->getIntervalSeconds()
			;
		}
		catch (\Throwable $exception)
		{
			// the next run repeats the pass: a failure must not remove the schedule
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$period = $settings->getIntervalSeconds();
		}

		global $pPERIOD;
		$pPERIOD = $period;

		return __METHOD__ . '();';
	}
}
