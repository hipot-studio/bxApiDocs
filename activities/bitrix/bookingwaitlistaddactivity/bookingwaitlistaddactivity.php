<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Command\WaitListItem\AddWaitListItemCommand;
use Bitrix\Booking\Command\WaitListItem\WaitListItemResult;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingActivityService;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingWaitListAddActivity extends BaseActivity
{
	protected static $requiredModules = ['booking'];

	private const SELECTOR_ENTITY_CONTACT = 'contact';
	private const SELECTOR_ENTITY_COMPANY = 'company';
	private const SELECTOR_ENTITY_DEAL = 'deal';

	private const FILLABLE_PROPERTIES = ['Contact', 'Company', 'Deal', 'Note'];

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'Contact' => null,
			'Company' => null,
			'Deal' => null,
			'Note' => null,
			'WaitListItemId' => null,
		];

		$this->setPropertiesTypes([
			'Contact' => ['Type' => FieldType::ENTITYSELECTOR],
			'Company' => ['Type' => FieldType::ENTITYSELECTOR],
			'Deal' => ['Type' => FieldType::ENTITYSELECTOR],
			'Note' => ['Type' => FieldType::STRING],
			'WaitListItemId' => ['Type' => FieldType::INT],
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
			'Contact' => [
				'Name' => Loc::getMessage('BOOKING_BWLA_MAP_CONTACT'),
				'FieldName' => 'contact',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_CONTACT),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Company' => [
				'Name' => Loc::getMessage('BOOKING_BWLA_MAP_COMPANY'),
				'Description' => Loc::getMessage('BOOKING_BWLA_MAP_COMPANY_HINT'),
				'FieldName' => 'company',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_COMPANY),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Deal' => [
				'Name' => Loc::getMessage('BOOKING_BWLA_MAP_DEAL'),
				'Description' => Loc::getMessage('BOOKING_BWLA_MAP_DEAL_HINT'),
				'FieldName' => 'deal',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_DEAL),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Note' => [
				'Name' => Loc::getMessage('BOOKING_BWLA_MAP_NOTE'),
				'FieldName' => 'note',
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

	// The process acts as the user who started it, and a wait list item is not a document of that process.
	protected function canManageBookings(): bool
	{
		return BookingDocument::canUserManageBookings($this->getStartedByUserId());
	}

	protected function makeCommand(): AddWaitListItemCommand
	{
		return BookingActivityService::makeAddWaitListItemCommand(
			[
				BookingActivityService::PROPERTY_CONTACT => $this->Contact,
				BookingActivityService::PROPERTY_COMPANY => $this->Company,
				BookingActivityService::PROPERTY_DEAL => $this->Deal,
				BookingActivityService::PROPERTY_NOTE => $this->Note,
			],
			$this->getStartedByUserId(),
		);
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
			if (!BookingActivityService::isValueReadable($propertyId, $this->{$propertyId}))
			{
				$errors->setError(new Error(BookingActivityService::getInvalidPropertyMessage(
					(string)($property['Name'] ?? $propertyId),
				)));
			}
		}

		if ($this->getFilledProperties(self::FILLABLE_PROPERTIES) === [])
		{
			$errors->setError(new Error(Loc::getMessage('BOOKING_BWLA_ERROR_NOTHING_TO_ADD') ?? ''));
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

		$waitListItem = ($result instanceof WaitListItemResult && $result->isSuccess())
			? $result->getWaitListItem()
			: null
		;

		if ($waitListItem === null)
		{
			return new ErrorCollection([new Error(BookingActivityService::getErrorMessage($result))]);
		}

		$this->preparedProperties['WaitListItemId'] = (int)$waitListItem->getId();
		$this->log(Loc::getMessage('BOOKING_BWLA_TRACK_CREATED') ?? '');

		return new ErrorCollection();
	}
}
