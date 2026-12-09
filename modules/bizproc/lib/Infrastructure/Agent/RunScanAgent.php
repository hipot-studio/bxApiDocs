<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanPassCommand;
use Bitrix\Main\Application;

/**
 * The pass of the run scanner every interval. While the flag of the process control nodes is off, the pass leaves
 * at once.
 */
final class RunScanAgent
{
	public static function runAgent(): string
	{
		try
		{
			(new RunScanPassCommand())->run();
		}
		catch (\Throwable $exception)
		{
			// the next run repeats the pass: a failure must not remove the schedule
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		global $pPERIOD;
		$pPERIOD = (new RunScanSettings())->getIntervalSeconds();

		return __METHOD__ . '();';
	}
}
