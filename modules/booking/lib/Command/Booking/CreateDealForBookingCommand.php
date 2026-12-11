<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Booking;

use Bitrix\Booking\Command\AbstractCommand;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class CreateDealForBookingCommand extends AbstractCommand
{
	public const ERROR_CODE_CATEGORY_NOT_FOUND = 'CATEGORY_NOT_FOUND';

	public function __construct(
		public readonly int $bookingId,
		public readonly int $updatedBy,
		public readonly int|null $categoryId = null,
	)
	{
	}

	protected function execute(): Result
	{
		try
		{
			return new BookingResult(
				booking: (new CreateDealForBookingCommandHandler())($this),
			);
		}
		catch (Exception $bookingException)
		{
			return (new Result())->addError($this->buildError($bookingException));
		}
	}

	public function toArray(): array
	{
		return [
			'bookingId' => $this->bookingId,
			'updatedBy' => $this->updatedBy,
			'categoryId' => $this->categoryId,
		];
	}

	private function buildError(Exception $exception): Error
	{
		if ($exception->getCode() === Exception::CODE_DEAL_CATEGORY_NOT_FOUND)
		{
			return ErrorBuilder::build(
				message: $exception->getMessage(),
				code: self::ERROR_CODE_CATEGORY_NOT_FOUND,
				isPublic: $exception->isPublic(),
			);
		}

		return ErrorBuilder::buildFromException($exception);
	}
}
