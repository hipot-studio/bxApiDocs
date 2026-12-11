<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Command\Booking\AddBookingCommand;
use Bitrix\Booking\Command\Booking\BookingResult;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingActivityService;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingAddActivity extends BaseActivity
{
	protected static $requiredModules = ['booking'];

	private const SELECTOR_ENTITY_RESOURCE = 'resource';
	private const SELECTOR_ENTITY_CONTACT = 'contact';
	private const SELECTOR_ENTITY_COMPANY = 'company';
	private const SELECTOR_ENTITY_DEAL = 'deal';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'DateFrom' => null,
			'DateTo' => null,
			'Resources' => null,
			'Contact' => null,
			'Company' => null,
			'Deal' => null,
			'BookingId' => null,
		];

		$this->setPropertiesTypes([
			'DateFrom' => ['Type' => FieldType::DATETIME],
			'DateTo' => ['Type' => FieldType::DATETIME],
			'Resources' => ['Type' => FieldType::ENTITYSELECTOR, 'Multiple' => true],
			'Contact' => ['Type' => FieldType::ENTITYSELECTOR],
			'Company' => ['Type' => FieldType::ENTITYSELECTOR],
			'Deal' => ['Type' => FieldType::ENTITYSELECTOR],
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
			'DateFrom' => [
				'Name' => Loc::getMessage('BOOKING_BAA_MAP_DATE_FROM'),
				'FieldName' => 'date_from',
				'Type' => FieldType::DATETIME,
				'Required' => true,
			],
			'DateTo' => [
				'Name' => Loc::getMessage('BOOKING_BAA_MAP_DATE_TO'),
				'FieldName' => 'date_to',
				'Type' => FieldType::DATETIME,
				'Required' => true,
			],
			'Resources' => [
				'Name' => Loc::getMessage('BOOKING_BAA_MAP_RESOURCES'),
				'FieldName' => 'resources',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_RESOURCE),
				'Multiple' => true,
				'Required' => true,
				'AllowSelection' => true,
			],
			'Contact' => [
				'Name' => Loc::getMessage('BOOKING_BAA_MAP_CONTACT'),
				'FieldName' => 'contact',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_CONTACT),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Company' => [
				'Name' => Loc::getMessage('BOOKING_BAA_MAP_COMPANY'),
				'Description' => Loc::getMessage('BOOKING_BAA_MAP_COMPANY_HINT'),
				'FieldName' => 'company',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_COMPANY),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Deal' => [
				'Name' => Loc::getMessage('BOOKING_BAA_MAP_DEAL'),
				'Description' => Loc::getMessage('BOOKING_BAA_MAP_DEAL_HINT'),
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

	/** The form "New" of a test run asks what the dialog asks; the input of a field is named by its key. */
	public static function getTestRunDocumentFields(array $documentType): array
	{
		return array_map(
			static fn(array $property): array => array_diff_key(
				$property,
				['FieldName' => true, 'AllowSelection' => true],
			),
			static::getPropertiesDialogMap(),
		);
	}

	/**
	 * @return array{
	 *     fields: array<string, mixed>,
	 *     errors: list<array{code: string, message: string, parameter: string}>,
	 * }
	 */
	public static function parseTestRunDocumentValues(array $documentType, array $formValues): array
	{
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$fields = [];
		$errors = [];

		foreach (static::getTestRunDocumentFields($documentType) as $propertyId => $property)
		{
			$inputErrors = [];
			$value = $documentService->getFieldInputValue(
				$documentType,
				$property,
				$propertyId,
				$formValues,
				$inputErrors,
			);
			$message = $inputErrors
				? (string)($inputErrors[0]['message'] ?? '')
				: self::findPropertyError($propertyId, $property, $value)
			;

			if ($message === null)
			{
				$fields[$propertyId] = $value;
			}
			else
			{
				$errors[] = ['code' => 'ErrorValue', 'message' => $message, 'parameter' => $propertyId];
			}
		}

		return ['fields' => $errors ? [] : $fields, 'errors' => $errors];
	}

	protected function makeCommand(): AddBookingCommand
	{
		return BookingActivityService::makeAddCommand(
			[
				BookingActivityService::PROPERTY_DATE_FROM => $this->DateFrom,
				BookingActivityService::PROPERTY_DATE_TO => $this->DateTo,
				BookingActivityService::PROPERTY_RESOURCES => $this->Resources,
				BookingActivityService::PROPERTY_CONTACT => $this->Contact,
				BookingActivityService::PROPERTY_COMPANY => $this->Company,
				BookingActivityService::PROPERTY_DEAL => $this->Deal,
			],
			$this->getStartedByUserId(),
		);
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
			$message = self::findPropertyError($propertyId, $property, $this->{$propertyId});
			if ($message !== null)
			{
				$errors->setError(new Error($message));
			}
		}

		return $errors;
	}

	private static function findPropertyError(string $propertyId, array $property, mixed $value): ?string
	{
		$propertyName = (string)($property['Name'] ?? $propertyId);

		if (($property['Required'] ?? false) && \CBPHelper::isEmptyValue($value))
		{
			return Loc::getMessage('BOOKING_BAA_ERROR_EMPTY_PROPERTY', ['#PROPERTY#' => $propertyName]) ?? '';
		}

		if (!BookingActivityService::isValueReadable($propertyId, $value))
		{
			return BookingActivityService::getInvalidPropertyMessage($propertyName);
		}

		return null;
	}

	protected function internalExecute(): ErrorCollection
	{
		// The process acts as the user who started it, and a booking is not a document of that process.
		if (!BookingDocument::canUserManageBookings($this->getStartedByUserId()))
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
		$this->log(Loc::getMessage('BOOKING_BAA_TRACK_CREATED') ?? '');

		return new ErrorCollection();
	}
}
