<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Portal;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\Portal\PortalTariffPublisher;

final class PublishTariffEventCommand extends AbstractCommand
{
	public function __construct(
		private readonly string $current,
		private readonly PortalTariffPublisher $publisher = new PortalTariffPublisher(),
	)
	{
	}

	protected function execute(): Result
	{
		$this->publisher->publish($this->current);

		return new Result();
	}
}
