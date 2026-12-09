<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

/**
 * A source whose legal wait is a property of the run and its episode, not of a subscription: its verdict
 * {@see RunScanVerdict::defer()} is kept by the scanner as one deferral of the run and episode for the recheck period,
 * and that deferral closes the candidate for every subscription of the source that takes it. So a run waiting legally
 * is unpacked once a period, whatever the number of the subscriptions watching it.
 *
 * A source that does not implement it keeps no deferral: the cursor of its queue goes past a candidate it defers, and
 * the candidate is checked again by the next circle of the queue.
 */
interface RunScanDeferringSource extends RunScanSource
{
	/**
	 * Whether the deferral of a run and episode closes the candidate for the subscription: the subscription decides
	 * the legal wait the same way as every other one the source answers true for.
	 */
	public function takesDeferral(RunScanSubscription $subscription): bool;
}
