<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Command\AbstractCommand;
use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingVisitStatus;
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

class CBPBookingSetStatusActivity extends BaseActivity
{
	protected static $requiredModules = ['booking'];

	/**
	 * The two branches of the action, mirrored as literals on purpose: the designer asks a node for its
	 * settings without loading the module that owns it. The visit statuses repeat
	 * {@see BookingVisitStatus}, and the unit test of the node holds the two lists together.
	 */
	private const STATUS_CONFIRMED = 'confirmed';
	private const STATUS_UNCONFIRMED = 'unconfirmed';

	private const SELECTOR_ENTITY_BOOKING = 'booking';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'BookingId' => null,
			'Status' => null,
		];

		$this->setPropertiesTypes([
			'BookingId' => ['Type' => FieldType::ENTITYSELECTOR],
			'Status' => ['Type' => FieldType::SELECT, 'Options' => self::getStatusOptions()],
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
				'Name' => Loc::getMessage('BOOKING_BSSA_MAP_BOOKING_ID'),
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
			'Status' => [
				'Name' => Loc::getMessage('BOOKING_BSSA_MAP_STATUS'),
				'FieldName' => 'status',
				'Type' => FieldType::SELECT,
				'Options' => self::getStatusOptions(),
				'Required' => true,
				'AllowSelection' => true,
			],
		];
	}

	/**
	 * The statuses the action can set, cancellation excluded on purpose: a booking is cancelled by its own
	 * action. The printable value of the property is the label of the option chosen here.
	 */
	public static function getStatusOptions(): array
	{
		return [
			self::STATUS_CONFIRMED => Loc::getMessage('BOOKING_BSSA_STATUS_CONFIRMED') ?? '',
			self::STATUS_UNCONFIRMED => Loc::getMessage('BOOKING_BSSA_STATUS_UNCONFIRMED') ?? '',
			'visited' => Loc::getMessage('BOOKING_BSSA_STATUS_VISITED') ?? '',
			'notVisited' => Loc::getMessage('BOOKING_BSSA_STATUS_NOT_VISITED') ?? '',
			'unknown' => Loc::getMessage('BOOKING_BSSA_STATUS_UNKNOWN') ?? '',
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

	/** Null means the visit branch found no booking to change; the confirmation branch reads nothing. */
	protected function makeCommand(): AbstractCommand|null
	{
		$bookingId = $this->getBookingId();
		$startedBy = $this->getStartedByUserId();
		$status = $this->getStatus();

		if ($status === self::STATUS_CONFIRMED)
		{
			return BookingActivityService::makeConfirmCommand($bookingId, $startedBy);
		}

		if ($status === self::STATUS_UNCONFIRMED)
		{
			return BookingActivityService::makeUnconfirmCommand($bookingId, $startedBy);
		}

		$booking = $this->readBooking($bookingId);

		return $booking === null
			? null
			: BookingActivityService::makeUpdateCommand(
				$booking->setVisitStatus(BookingVisitStatus::from($status)),
				$startedBy,
			)
		;
	}

	private function getBookingId(): int
	{
		return BookingActivityService::toEntityId($this->BookingId);
	}

	private function getStatus(): string
	{
		return BookingActivityService::toStringValue($this->Status);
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
			if (($property['Required'] ?? false) && \CBPHelper::isEmptyValue($this->{$propertyId}))
			{
				$errors->setError(new Error(
					Loc::getMessage(
						'BOOKING_BSSA_ERROR_EMPTY_PROPERTY',
						['#PROPERTY#' => (string)($property['Name'] ?? $propertyId)],
					) ?? '',
				));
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

		$options = static::getStatusOptions();
		$status = $this->getStatus();

		// An unknown status must not reach the entity: mapping it there is a fatal, not an error.
		if (!isset($options[$status]))
		{
			return new ErrorCollection([new Error(Loc::getMessage('BOOKING_BSSA_ERROR_UNKNOWN_STATUS') ?? '')]);
		}

		$command = $this->makeCommand();

		if ($command === null)
		{
			return new ErrorCollection([new Error(Loc::getMessage('BOOKING_BSSA_ERROR_NOT_FOUND') ?? '')]);
		}

		try
		{
			$result = $command->run();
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

		$this->log(Loc::getMessage('BOOKING_BSSA_TRACK_STATUS_SET', ['#STATUS#' => $options[$status]]) ?? '');

		return new ErrorCollection();
	}
}
