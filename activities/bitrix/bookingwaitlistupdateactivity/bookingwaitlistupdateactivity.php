<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Command\WaitListItem\UpdateWaitListItemCommand;
use Bitrix\Booking\Entity\WaitListItem\WaitListItem;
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

class CBPBookingWaitListUpdateActivity extends BaseActivity
{
	protected static $requiredModules = ['booking'];

	private const SELECTOR_ENTITY_WAIT_LIST_ITEM = 'wait-list-item';
	private const SELECTOR_ENTITY_CONTACT = 'contact';
	private const SELECTOR_ENTITY_COMPANY = 'company';
	private const SELECTOR_ENTITY_DEAL = 'deal';

	private const CHANGEABLE_PROPERTIES = ['Contact', 'Company', 'Deal', 'Note'];

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'WaitListItemId' => null,
			'Contact' => null,
			'Company' => null,
			'Deal' => null,
			'Note' => null,
		];

		$this->setPropertiesTypes([
			'WaitListItemId' => ['Type' => FieldType::ENTITYSELECTOR],
			'Contact' => ['Type' => FieldType::ENTITYSELECTOR],
			'Company' => ['Type' => FieldType::ENTITYSELECTOR],
			'Deal' => ['Type' => FieldType::ENTITYSELECTOR],
			'Note' => ['Type' => FieldType::STRING],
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
				'Name' => Loc::getMessage('BOOKING_BWLU_MAP_WAIT_LIST_ITEM_ID'),
				'FieldName' => 'wait_list_item_id',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_WAIT_LIST_ITEM),
				'Required' => true,
				'AllowSelection' => true,
			],
			'Contact' => [
				'Name' => Loc::getMessage('BOOKING_BWLU_MAP_CONTACT'),
				'Description' => Loc::getMessage('BOOKING_BWLU_MAP_CONTACT_HINT'),
				'FieldName' => 'contact',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_CONTACT),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Company' => [
				'Name' => Loc::getMessage('BOOKING_BWLU_MAP_COMPANY'),
				'Description' => Loc::getMessage('BOOKING_BWLU_MAP_COMPANY_HINT'),
				'FieldName' => 'company',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_COMPANY),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Deal' => [
				'Name' => Loc::getMessage('BOOKING_BWLU_MAP_DEAL'),
				'Description' => Loc::getMessage('BOOKING_BWLU_MAP_DEAL_HINT'),
				'FieldName' => 'deal',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getSelectorSettings(self::SELECTOR_ENTITY_DEAL),
				'Required' => false,
				'AllowSelection' => true,
			],
			'Note' => [
				'Name' => Loc::getMessage('BOOKING_BWLU_MAP_NOTE'),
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

	/** The seam a unit test replaces: an unfilled property keeps the value the stored item already has. */
	protected function readWaitListItem(int $waitListItemId): WaitListItem|null
	{
		return $waitListItemId > 0
			? Container::getWaitListItemRepository()->getById($waitListItemId, $this->getStartedByUserId())
			: null
		;
	}

	protected function makeCommand(WaitListItem $waitListItem): UpdateWaitListItemCommand
	{
		return BookingActivityService::makeUpdateWaitListItemCommand(
			BookingActivityService::applyWaitListItemProperties($waitListItem, [
				BookingActivityService::PROPERTY_CONTACT => $this->Contact,
				BookingActivityService::PROPERTY_COMPANY => $this->Company,
				BookingActivityService::PROPERTY_DEAL => $this->Deal,
				BookingActivityService::PROPERTY_NOTE => $this->Note,
			]),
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
					Loc::getMessage('BOOKING_BWLU_ERROR_EMPTY_PROPERTY', ['#PROPERTY#' => $propertyName]) ?? '',
				));
			}
			elseif (!BookingActivityService::isValueReadable($propertyId, $this->{$propertyId}))
			{
				$errors->setError(new Error(BookingActivityService::getInvalidPropertyMessage($propertyName)));
			}
		}

		if ($this->getFilledProperties(self::CHANGEABLE_PROPERTIES) === [])
		{
			$errors->setError(new Error(Loc::getMessage('BOOKING_BWLU_ERROR_NOTHING_TO_CHANGE') ?? ''));
		}

		return $errors;
	}

	protected function internalExecute(): ErrorCollection
	{
		if (!$this->canManageBookings())
		{
			return new ErrorCollection([new Error(BookingActivityService::getAccessDeniedMessage())]);
		}

		$waitListItem = $this->readWaitListItem($this->getWaitListItemId());

		if ($waitListItem === null)
		{
			return new ErrorCollection([new Error(Loc::getMessage('BOOKING_BWLU_ERROR_NOT_FOUND') ?? '')]);
		}

		try
		{
			$result = $this->makeCommand($waitListItem)->run();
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

		$this->log(Loc::getMessage('BOOKING_BWLU_TRACK_UPDATED') ?? '');

		return new ErrorCollection();
	}
}
