<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Command\Booking\RemoveBookingCommand;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingActivityService;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingCancelActivity extends BaseActivity
{
	protected static $requiredModules = ['booking'];

	private const SELECTOR_ENTITY_BOOKING = 'booking';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'BookingId' => null,
		];

		$this->setPropertiesTypes([
			'BookingId' => ['Type' => FieldType::ENTITYSELECTOR],
		]);
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}

	/** The designer builds the map with booking unloaded, so property names stay literals here. */
	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return [
			'BookingId' => [
				'Name' => Loc::getMessage('BOOKING_BCNA_MAP_BOOKING_ID'),
				'FieldName' => 'booking_id',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => [
					'entity' => [
						'id' => self::SELECTOR_ENTITY_BOOKING,
						'dynamicLoad' => true,
						'dynamicSearch' => true,
					],
					'enableSearch' => true,
				],
				'Required' => true,
				'AllowSelection' => true,
			],
		];
	}

	protected function makeCommand(): RemoveBookingCommand
	{
		return BookingActivityService::makeRemoveCommand($this->getBookingId(), $this->getStartedByUserId());
	}

	private function getBookingId(): int
	{
		return BookingActivityService::toEntityId($this->BookingId);
	}

	private function getStartedByUserId(): int
	{
		return (int)($this->workflow?->getStartedBy() ?? 0);
	}

	protected function checkProperties(): ErrorCollection
	{
		$errors = parent::checkProperties();

		if ($this->getBookingId() <= 0)
		{
			$errors->setError(new Error(Loc::getMessage('BOOKING_BCNA_ERROR_EMPTY_BOOKING_ID') ?? ''));
		}

		return $errors;
	}

	protected function internalExecute(): ErrorCollection
	{
		// The process acts as the user who started it, and a booking is not a document of that process.
		if (!BookingDocument::canUserManageBookings($this->getStartedByUserId()))
		{
			return new ErrorCollection([new Error(BookingActivityService::getAccessDeniedMessage())]);
		}

		$isDeleted = BookingActivityService::isBookingDeleted($this->getBookingId());

		if ($isDeleted === null)
		{
			return new ErrorCollection([new Error(Loc::getMessage('BOOKING_BCNA_ERROR_NOT_FOUND') ?? '')]);
		}

		if ($isDeleted)
		{
			return new ErrorCollection([new Error(Loc::getMessage('BOOKING_BCNA_ERROR_ALREADY_CANCELED') ?? '')]);
		}

		try
		{
			$result = $this->makeCommand()->run();
		}
		catch (\Throwable $exception)
		{
			$this->logError($exception->getMessage());
			$result = null;
		}

		if ($result === null || !$result->isSuccess())
		{
			return new ErrorCollection([new Error(BookingActivityService::getErrorMessage($result))]);
		}

		$this->log(Loc::getMessage('BOOKING_BCNA_TRACK_CANCELED') ?? '');

		return new ErrorCollection();
	}
}
