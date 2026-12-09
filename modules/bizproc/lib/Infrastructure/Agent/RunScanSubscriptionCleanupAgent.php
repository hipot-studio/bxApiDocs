<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanCleanupResult;
use Bitrix\Bizproc\Public\Command\RunScan\RunScanSubscriptionCleanupCommand;
use Bitrix\Main\Application;

/**
 * The cleanup of the marks of one removed subscription of the run scanner: a step soon after another while there is
 * more, and the agent is gone with the last of them. A repeated step deletes nothing and ends it.
 */
final class RunScanSubscriptionCleanupAgent
{
	public static function getName(int $subscriptionId): string
	{
		return self::class . '::runAgent(' . $subscriptionId . ');';
	}

	public static function runAgent(int $subscriptionId = 0): string
	{
		if ($subscriptionId <= 0)
		{
			return '';
		}

		$hasMore = true;
		try
		{
			/** @var RunScanCleanupResult $result */
			$result = (new RunScanSubscriptionCleanupCommand($subscriptionId))->run();
			$hasMore = $result->hasMore;
		}
		catch (\Throwable $exception)
		{
			// the next run repeats the step: a failure must not drop the marks to the cleanup of the whole table
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		if (!$hasMore)
		{
			return '';
		}

		global $pPERIOD;
		$pPERIOD = (new RunScanSettings())->getCleanupContinueSeconds();

		return self::getName($subscriptionId);
	}
}
