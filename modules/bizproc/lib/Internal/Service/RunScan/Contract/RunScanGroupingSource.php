<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

/**
 * A source whose verdict on a candidate depends on a part of the conditions of a subscription only: the subscriptions
 * of one group of the verdict and one threshold get one verdict {@see RunScanSource::check()} on a candidate in a
 * pass, made for the first of them, its payload delivered to each of them.
 *
 * A source that does not implement it is checked for every subscription on its own.
 */
interface RunScanGroupingSource extends RunScanSource
{
	/**
	 * The group of the verdict of the subscription: the subscriptions of one group are decided the same way, the
	 * payload of a firing included.
	 */
	public function getVerdictGroup(RunScanSubscription $subscription): string;
}
