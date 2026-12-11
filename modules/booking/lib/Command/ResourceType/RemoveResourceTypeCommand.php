<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceType;

use Bitrix\Booking\Command\AbstractCommand;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Main\Result;

class RemoveResourceTypeCommand extends AbstractCommand
{
	public function __construct(
		public readonly int $id,
		public readonly int $removedBy,
		public readonly int|null $moveResourcesToTypeId = null,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'removedBy' => $this->removedBy,
			// the name the journal row and the push carry: the command is read back from that row
			'movedToTypeId' => $this->moveResourcesToTypeId,
		];
	}

	public static function mapFromArray(array $props): self
	{
		return new self(
			id: $props['id'],
			removedBy: $props['removedBy'],
			// journal rows written before the release carry no transfer at all
			moveResourcesToTypeId: $props['movedToTypeId'] ?? null,
		);
	}

	protected function execute(): Result
	{
		try
		{
			return (new Result())->setData(
				(new RemoveResourceTypeCommandHandler())($this),
			);
		}
		catch (Exception $bookingException)
		{
			return (new Result())->addError(ErrorBuilder::buildFromException($bookingException));
		}
	}
}
