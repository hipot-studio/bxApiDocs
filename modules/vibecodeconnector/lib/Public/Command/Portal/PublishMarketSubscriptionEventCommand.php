<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Portal;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\Portal\PortalMarketSubscriptionPublisher;

final class PublishMarketSubscriptionEventCommand extends AbstractCommand
{
	public function __construct(
		private readonly string $value,
		private readonly PortalMarketSubscriptionPublisher $publisher = new PortalMarketSubscriptionPublisher(),
	)
	{
	}

	protected function execute(): Result
	{
		$this->publisher->publish($this->value);

		return new Result();
	}
}
