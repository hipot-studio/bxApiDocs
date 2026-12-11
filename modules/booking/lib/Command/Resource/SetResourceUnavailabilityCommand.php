<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Resource;

use Bitrix\Booking\Command\AbstractCommand;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Main\Result;

class SetResourceUnavailabilityCommand extends AbstractCommand
{
	public function __construct(
		public readonly int $resourceId,
		public readonly int $updatedBy,
		public readonly int|null $unavailableFrom,
		public readonly int|null $unavailableUntil,
		public readonly bool $force = false,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'resourceId' => $this->resourceId,
			'updatedBy' => $this->updatedBy,
			'unavailableFrom' => $this->unavailableFrom,
			'unavailableUntil' => $this->unavailableUntil,
			'force' => $this->force,
		];
	}

	public static function mapFromArray(array $props): self
	{
		return new self(
			resourceId: $props['resourceId'],
			updatedBy: $props['updatedBy'],
			unavailableFrom: $props['unavailableFrom'] ?? null,
			unavailableUntil: $props['unavailableUntil'] ?? null,
			force: (bool)($props['force'] ?? false),
		);
	}

	protected function execute(): Result
	{
		try
		{
			return new ResourceResult(
				(new SetResourceUnavailabilityCommandHandler())($this),
			);
		}
		catch (Exception $bookingException)
		{
			return (new Result())->addError(ErrorBuilder::buildFromException($bookingException));
		}
	}
}
