<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Resource;

use Bitrix\Booking\Command\AbstractCommand;
use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Main\Result;

class AddResourceCommand extends AbstractCommand
{
	private const MAX_COPIES = 50;

	private int|null $copies;

	public function __construct(
		public readonly int $createdBy,
		public readonly Entity\Resource\Resource $resource,
		int|null $copies = null,
		public readonly int|null $sourceResourceId = null,
	)
	{
		$this->copies = $copies && $copies > self::MAX_COPIES
			? self::MAX_COPIES
			: $copies
		;
	}

	public function getCopies(): int|null
	{
		return $this->copies;
	}

	public function toArray(): array
	{
		return [
			'resource' => $this->resource->toArray(),
			'createdBy' => $this->createdBy,
			'copies' => $this->copies,
			'sourceResourceId' => $this->sourceResourceId,
		];
	}

	public static function mapFromArray(array $props): self
	{
		return new self(
			createdBy: $props['createdBy'],
			resource: Entity\Resource\Resource::mapFromArray($props['resource']),
			copies: $props['copies'] ?? null,
			sourceResourceId: $props['sourceResourceId'] ?? null,
		);
	}

	protected function execute(): Result
	{
		try
		{
			return new ResourceResult(
				(new AddResourceCommandHandler())($this),
			);
		}
		catch (Exception $bookingException)
		{
			return (new Result())->addError(ErrorBuilder::buildFromException($bookingException));
		}
	}
}
