<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

/**
 * A source that reads what its checks need for a portion of candidates at once: the scanner calls prepare() once a
 * portion, before the candidates of it are checked ({@see RunScanSource::check()}), with the candidates that still
 * have a subscription to be decided for.
 *
 * A source that does not implement it reads what a check needs in the check.
 */
interface RunScanPreparingSource extends RunScanSource
{
	/**
	 * @param list<RunScanCandidate> $candidates the candidates of the portion to be checked, in the order of the read
	 * @param RunScanBudget $budget the budget of the source in the pass the checks are made with
	 */
	public function prepare(array $candidates, RunScanBudget $budget): void;
}
