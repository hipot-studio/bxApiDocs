<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanCleanup;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Main\Command\AbstractCommand;

/**
 * One step of the cleanup of the marks of a removed subscription of the run scanner.
 */
class RunScanSubscriptionCleanupCommand extends AbstractCommand
{
	public function __construct(public readonly int $subscriptionId)
	{
	}

	protected function execute(): RunScanCleanupResult
	{
		$portion = (new RunScanSettings())->getSubscriptionCleanupPortion();

		return new RunScanCleanupResult(
			(new RunScanCleanup())->deleteMarksOfSubscription($this->subscriptionId, $portion),
		);
	}
}
