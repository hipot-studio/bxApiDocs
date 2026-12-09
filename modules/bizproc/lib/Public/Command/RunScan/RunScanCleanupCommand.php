<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanCleanup;
use Bitrix\Main\Command\AbstractCommand;

/**
 * One step of the cleanup of the run scanner tables: the same for the agent, the CLI and the tests.
 */
class RunScanCleanupCommand extends AbstractCommand
{
	/**
	 * @param int $limit rows a step of the cleanup deletes at most
	 */
	public function __construct(public readonly int $limit)
	{
	}

	protected function execute(): RunScanCleanupResult
	{
		return new RunScanCleanupResult((new RunScanCleanup())->run($this->limit));
	}
}
