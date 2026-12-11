<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceOrder;

use Bitrix\Booking\Command\AbstractCommand;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Main\Result;

class SetResourceOrderCommand extends AbstractCommand
{
	/**
	 * @param int[] $resourcesIds resource ids in the new personal order
	 */
	public function __construct(
		public readonly int $managerId,
		public readonly array $resourcesIds,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'managerId' => $this->managerId,
			'resourcesIds' => $this->resourcesIds,
		];
	}

	protected function execute(): Result
	{
		try
		{
			(new SetResourceOrderCommandHandler())($this);

			return new Result();
		}
		catch (Exception $bookingException)
		{
			return (new Result())->addError(ErrorBuilder::buildFromException($bookingException));
		}
	}
}
