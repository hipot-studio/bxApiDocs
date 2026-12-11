<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceOrder;

use Bitrix\Booking\Command\AbstractCommand;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Main\Result;

class MoveResourceOrderCommand extends AbstractCommand
{
	/**
	 * @param int|null $afterResourceId resource the moved one now follows, null for the front
	 */
	public function __construct(
		public readonly int $managerId,
		public readonly int $resourceId,
		public readonly int|null $afterResourceId,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'managerId' => $this->managerId,
			'resourceId' => $this->resourceId,
			'afterResourceId' => $this->afterResourceId,
		];
	}

	protected function execute(): Result
	{
		try
		{
			(new MoveResourceOrderCommandHandler())($this);

			return new Result();
		}
		catch (Exception $bookingException)
		{
			return (new Result())->addError(ErrorBuilder::buildFromException($bookingException));
		}
	}
}
