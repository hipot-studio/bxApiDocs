<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Command\Booking\UpdateBookingCommand;
use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingActivityService;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingUpdateActivity extends BaseActivity
{
	protected static $requiredModules = ['booking'];

	private const SELECTOR_ENTITY_BOOKING = 'booking';
	private const SELECTOR_ENTITY_RESOURCE = 'resource';
	private const SELECTOR_ENTITY_CONTACT = 'contact';
	private const SELECTOR_ENTITY_COMPANY = 'company';
	private const SELECTOR_ENTITY_DEAL = 'deal';

	private const CHANGEABLE_PROPERTIES = ['DateFrom', 'DateTo', 'Resources', 'Contact', 'Company', 'Deal'];
	private const PERIOD_PROPERTIES = ['DateFrom', 'DateTo'];

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'BookingId' => null,
			'DateFrom' => null,
			'DateTo' => null,
			'Resources' => null,
			'Contact' => null,
			'Company' => null,
			'Deal' => null,
		];

		$this->setPropertiesTypes([
			'BookingId' => ['Type' => FieldType::ENTITYSELECTOR],
			'DateFrom' => ['Type' => FieldType::DATETIME],
			'DateTo' => ['Type' => FieldType::DATETIME],
			'Resources' => ['Type' => FieldType::ENTITYSELECTOR, 'Multiple' => true],
			'Contact' => ['Type' => FieldType::ENTITYSELECTOR],
			'Company' => ['Type' => FieldType::ENTITYSELECTOR],
			'Deal' => ['Type' => FieldType::ENTITYSELECTOR],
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
			'BookingId' => [
				'Name' => Loc::getMessage('BOOKING_BUA_MAP_BOOKING_ID'),
				'FieldName' => 'booking_id',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_BOOKING),
				'Required' => true,
				'AllowSelection' => true,
			],
			'DateFrom' => [
				'Name' => Loc::getMessage('BOOKING_BUA_MAP_DATE_FROM'),
				'FieldName' => 'date_from',
				'Type' => FieldType::DATETIME,
				'Required' => false,
			],
			'DateTo' => [
				'Name' => Loc::getMessage('BOOKING_BUA_MAP_DATE_TO'),
				'FieldName' => 'date_to',
				'Type' => FieldType::DATETIME,
				'Required' => false,
			],
			'Resources' => [
				'Name' => Loc::getMessage('BOOKING_BUA_MAP_RESOURCES'),
				'FieldName' => 'resources',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_RESOURCE),
				'Multiple' => true,
				'Required' => false,
				'AllowSelection' => true,
			],
			'Contact' => [
				'Name' => Loc::getMessage('BOOKING_BUA_MAP_CONTACT'),
				'Description' => Loc::getMessage('BOOKING_BUA_MAP_CONTACT_HINT'),
				'FieldName' => 'contact',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_CONTACT),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Company' => [
				'Name' => Loc::getMessage('BOOKING_BUA_MAP_COMPANY'),
				'Description' => Loc::getMessage('BOOKING_BUA_MAP_COMPANY_HINT'),
				'FieldName' => 'company',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_COMPANY),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Deal' => [
				'Name' => Loc::getMessage('BOOKING_BUA_MAP_DEAL'),
				'Description' => Loc::getMessage('BOOKING_BUA_MAP_DEAL_HINT'),
				'FieldName' => 'deal',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_DEAL),
				'Required' => false,
				'AllowSelection' => true,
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

	/** The seam a unit test replaces: the command needs the booking itself, not the data a grid row shows. */
	protected function readBooking(int $bookingId): Booking|null
	{
		return $bookingId > 0
			? Container::getBookingRepository()->getById(
				id: $bookingId,
				withCounters: false,
				withClientsData: false,
			)
			: null
		;
	}

	protected function makeCommand(Booking $booking): UpdateBookingCommand
	{
		return BookingActivityService::makeUpdateCommand(
			BookingActivityService::applyProperties($booking, [
				BookingActivityService::PROPERTY_DATE_FROM => $this->DateFrom,
				BookingActivityService::PROPERTY_DATE_TO => $this->DateTo,
				BookingActivityService::PROPERTY_RESOURCES => $this->Resources,
				BookingActivityService::PROPERTY_CONTACT => $this->Contact,
				BookingActivityService::PROPERTY_COMPANY => $this->Company,
				BookingActivityService::PROPERTY_DEAL => $this->Deal,
			]),
			$this->getStartedByUserId(),
		);
	}

	private function getBookingId(): int
	{
		return BookingActivityService::toEntityId($this->BookingId);
	}

	private function getStartedByUserId(): int
	{
		return (int)($this->workflow?->getStartedBy() ?? 0);
	}

	private function getFilledProperties(array $propertyIds): array
	{
		return array_values(array_filter(
			$propertyIds,
			fn(string $propertyId): bool => !\CBPHelper::isEmptyValue($this->{$propertyId}),
		));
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
					Loc::getMessage('BOOKING_BUA_ERROR_EMPTY_PROPERTY', ['#PROPERTY#' => $propertyName]) ?? '',
				));
			}
			elseif (!BookingActivityService::isValueReadable($propertyId, $this->{$propertyId}))
			{
				$errors->setError(new Error(BookingActivityService::getInvalidPropertyMessage($propertyName)));
			}
		}

		if ($this->getFilledProperties(self::CHANGEABLE_PROPERTIES) === [])
		{
			$errors->setError(new Error(Loc::getMessage('BOOKING_BUA_ERROR_NOTHING_TO_CHANGE') ?? ''));
		}
		elseif (count($this->getFilledProperties(self::PERIOD_PROPERTIES)) === 1)
		{
			$errors->setError(new Error(Loc::getMessage('BOOKING_BUA_ERROR_HALF_OPEN_PERIOD') ?? ''));
		}

		return $errors;
	}

	protected function internalExecute(): ErrorCollection
	{
		if (!$this->canManageBookings())
		{
			return new ErrorCollection([new Error(BookingActivityService::getAccessDeniedMessage())]);
		}

		$booking = $this->readBooking($this->getBookingId());

		if ($booking === null)
		{
			return new ErrorCollection([new Error(Loc::getMessage('BOOKING_BUA_ERROR_NOT_FOUND') ?? '')]);
		}

		try
		{
			$result = $this->makeCommand($booking)->run();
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

		$this->log(Loc::getMessage('BOOKING_BUA_TRACK_UPDATED') ?? '');

		return new ErrorCollection();
	}
}
