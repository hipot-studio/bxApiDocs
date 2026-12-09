<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

/**
 * One batch a source has read: the candidates, how far along the queue the source has read, and whether the queue
 * ends there. A source may read further than its last candidate - up to the end of its window - so a batch with
 * fewer candidates than asked for is not the end of the queue by itself. For a band the end of the queue is the
 * end of the band, for a catch-up the end of the runs of its template; the position of a catch-up is in the order
 * of the template ({@see RunScanQuery}).
 */
final class RunScanBatch
{
	/**
	 * @param list<RunScanCandidate> $candidates in the order of the keyset, at most the limit of the query
	 * @param RunScanCandidate|null $readUpTo the position the source has read up to: the last candidate of a full
	 * batch or the end of the window, a candidate without the row of the source; null - nothing after `after`
	 * @param bool $isQueueEnd nothing of the queue is left after $readUpTo
	 */
	public function __construct(
		public readonly array $candidates,
		public readonly ?RunScanCandidate $readUpTo = null,
		public readonly bool $isQueueEnd = false,
	)
	{
	}
}
