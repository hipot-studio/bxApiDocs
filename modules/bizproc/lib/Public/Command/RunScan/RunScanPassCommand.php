<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanPass;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Type\DateTime;

/**
 * One pass of the run scanner with the service of the base from the locator: the same for the agent, the CLI and
 * the tests.
 */
class RunScanPassCommand extends AbstractCommand
{
	/**
	 * @param DateTime|null $now the moment the pass is made for, the current one by default
	 */
	public function __construct(public readonly ?DateTime $now = null)
	{
	}

	protected function execute(): RunScanPassResult
	{
		return (new RunScanPass())->run($this->now);
	}
}
