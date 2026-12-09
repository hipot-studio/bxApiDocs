<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\RunScan;

use Bitrix\Main\Result;

class RunScanCleanupResult extends Result
{
	/**
	 * @param bool $hasMore the next step should follow soon: a step has reached its limit, or the look through the
	 * marks has not reached the end of the table within its reads
	 */
	public function __construct(public readonly bool $hasMore)
	{
		parent::__construct();
	}
}
