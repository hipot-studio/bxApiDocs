<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Command\Booking\BookingResult;
use Bitrix\Booking\Command\Booking\CreateBookingFromWaitListItemCommand;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingActivityService;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingWaitListConvertActivity extends BaseActivity
{
	protected static $requiredModules = ['booking'];

	private const SELECTOR_ENTITY_WAIT_LIST_ITEM = 'wait-list-item';
	private const SELECTOR_ENTITY_RESOURCE = 'resource';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'WaitListItemId' => null,
			'DateFrom' => null,
			'DateTo' => null,
			'Resources' => null,
			'Name' => null,
			'BookingId' => null,
		];

		$this->setPropertiesTypes([
			'WaitListItemId' => ['Type' => FieldType::ENTITYSELECTOR],
			'DateFrom' => ['Type' => FieldType::DATETIME],
			'DateTo' => ['Type' => FieldType::DATETIME],
			'Resources' => ['Type' => FieldType::ENTITYSELECTOR, 'Multiple' => true],
			'Name' => ['Type' => FieldType::STRING],
			'BookingId' => ['Type' => FieldType::INT],
		]);
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}

	/** Property names repeat BookingActivityService constants: the designer builds the map with booking unloaded. */
	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return [
			'WaitListItemId' => [
				'Name' => Loc::getMessage('BOOKING_BWLC_MAP_WAIT_LIST_ITEM_ID'),
				'FieldName' => 'wait_list_item_id',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_WAIT_LIST_ITEM),
				'Required' => true,
				'AllowSelection' => true,
			],
			'DateFrom' => [
				'Name' => Loc::getMessage('BOOKING_BWLC_MAP_DATE_FROM'),
				'FieldName' => 'date_from',
				'Type' => FieldType::DATETIME,
				'Required' => true,
			],
			'DateTo' => [
				'Name' => Loc::getMessage('BOOKING_BWLC_MAP_DATE_TO'),
				'FieldName' => 'date_to',
				'Type' => FieldType::DATETIME,
				'Required' => true,
			],
			'Resources' => [
				'Name' => Loc::getMessage('BOOKING_BWLC_MAP_RESOURCES'),
				'FieldName' => 'resources',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_RESOURCE),
				'Multiple' => true,
				'Required' => true,
				'AllowSelection' => true,
			],
			'Name' => [
				'Name' => Loc::getMessage('BOOKING_BWLC_MAP_NAME'),
				'Description' => Loc::getMessage('BOOKING_BWLC_MAP_NAME_HINT'),
				'FieldName' => 'name',
				'Type' => FieldType::STRING,
				'Required' => false,
			],
		];
	}

	private static function getSelectorSettings(string $entityId): array
	{
		return [
			'entity' => [
				'id' => $entityId,
				'dynamicLoad' => true,
				'dynamicSearch' => true,
			],
			'enableSearch' => true,
		];
	}

	// The process acts as the user who started it, and a booking is not a document of that process.
	protected function canManageBookings(): bool
	{
		return BookingDocument::canUserManageBookings($this->getStartedByUserId());
	}

	protected function makeCommand(): CreateBookingFromWaitListItemCommand
	{
		return BookingActivityService::makeCreateBookingFromWaitListItemCommand(
			$this->getWaitListItemId(),
			[
				BookingActivityService::PROPERTY_DATE_FROM => $this->DateFrom,
				BookingActivityService::PROPERTY_DATE_TO => $this->DateTo,
				BookingActivityService::PROPERTY_RESOURCES => $this->Resources,
				BookingActivityService::PROPERTY_NAME => $this->Name,
			],
			$this->getStartedByUserId(),
		);
	}

	private function getWaitListItemId(): int
	{
		return BookingActivityService::toEntityId($this->WaitListItemId);
	}

	private function getStartedByUserId(): int
	{
		return (int)($this->workflow?->getStartedBy() ?? 0);
	}

	protected function checkProperties(): ErrorCollection
	{
		$errors = parent::checkProperties();

		foreach (static::getPropertiesDialogMap() as $propertyId => $property)
		{
			$propertyName = (string)($property['Name'] ?? $propertyId);

			if (($property['Required'] ?? false) && \CBPHelper::isEmptyValue($this->{$propertyId}))
			{
				$errors->setError(new Error(
					Loc::getMessage('BOOKING_BWLC_ERROR_EMPTY_PROPERTY', ['#PROPERTY#' => $propertyName]) ?? '',
				));
			}
			elseif (!BookingActivityService::isValueReadable($propertyId, $this->{$propertyId}))
			{
				$errors->setError(new Error(BookingActivityService::getInvalidPropertyMessage($propertyName)));
			}
		}

		return $errors;
	}

	protected function internalExecute(): ErrorCollection
	{
		if (!$this->canManageBookings())
		{
			return new ErrorCollection([new Error(BookingActivityService::getAccessDeniedMessage())]);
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

		$booking = ($result instanceof BookingResult && $result->isSuccess()) ? $result->getBooking() : null;

		if ($booking === null)
		{
			return new ErrorCollection([new Error(BookingActivityService::getErrorMessage($result))]);
		}

		$this->preparedProperties['BookingId'] = (int)$booking->getId();
		$this->log(Loc::getMessage('BOOKING_BWLC_TRACK_CONVERTED') ?? '');

		return new ErrorCollection();
	}
}
