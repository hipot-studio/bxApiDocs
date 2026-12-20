<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\VibeBalance;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

final class RefreshVibeBalanceCommand extends AbstractCommand
{
	public function __construct(
		private readonly RefreshVibeBalanceCommandHandler $handler = new RefreshVibeBalanceCommandHandler(),
	)
	{
	}

	protected function execute(): Result
	{
		return ($this->handler)($this);
	}
}
