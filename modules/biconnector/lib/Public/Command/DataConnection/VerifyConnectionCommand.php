<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Public\Command\DataConnection;

use Bitrix\BIConnector\Internal\Operation\DataConnection\CallerContext;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionArgumentContract;
use Bitrix\BIConnector\Internal\Operation\DataConnection\ResourceReference;
use Bitrix\BIConnector\Internal\Operation\DataConnection\VerificationOperation;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

final class VerifyConnectionCommand extends AbstractCommand
{
	public function __construct(
		private readonly CallerContext $caller,
		private readonly ResourceReference $target,
		private readonly VerificationOperation $operation = new VerificationOperation(),
	)
	{
	}

	protected function execute(): Result
	{
		$valid = DataConnectionArgumentContract::validate(
			'biconnector.connection.verify', ['resourceRef' => $this->target->toArray()], $this->caller->channel,
		);

		return $valid->isSuccess() ? $this->operation->execute($this->caller, $this->target) : $valid;
	}
}
