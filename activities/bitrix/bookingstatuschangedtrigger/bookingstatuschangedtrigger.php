<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Result;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingTriggerEvent;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingStatusChangedTrigger extends BaseTrigger
{
	private const PARAM_STATUS_FILTER = 'Statuses';

	private const RETURN_BOOKING_ID = 'BookingId';
	private const RETURN_DATE_FROM = 'DateFrom';
	private const RETURN_DATE_TO = 'DateTo';
	private const RETURN_CONTACT = 'Contact';
	private const RETURN_STATUS = 'Status';
	private const RETURN_DEAL_ID = 'DealId';

	/**
	 * Statuses the dispatcher raises the event with, mirrored as literals on purpose: the designer asks a
	 * node for its settings without loading the module that owns it, so a booking class read from here
	 * would be missing. The unit test of the node holds the two lists together.
	 */
	private const STATUS_CONFIRMED_BY_CLIENT = 'confirmedByClient';
	private const STATUS_CONFIRMED_BY_MANAGER = 'confirmedByManager';
	private const STATUS_UNCONFIRMED = 'unconfirmed';
	private const STATUS_COMING_SOON = 'comingSoon';
	private const STATUS_DELAYED_COUNTER_ACTIVATED = 'delayedCounterActivated';
	private const STATUS_CONFIRM_COUNTER_ACTIVATED = 'confirmCounterActivated';
	private const STATUS_CANCELED_BY_CLIENT = 'canceledByClient';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			self::PARAM_STATUS_FILTER => null,
			self::RETURN_BOOKING_ID => null,
			self::RETURN_DATE_FROM => null,
			self::RETURN_DATE_TO => null,
			self::RETURN_CONTACT => null,
			self::RETURN_STATUS => null,
			self::RETURN_DEAL_ID => null,
		];

		$this->setPropertiesTypes([
			self::RETURN_BOOKING_ID => ['Type' => FieldType::INT],
			self::RETURN_DATE_FROM => ['Type' => FieldType::DATETIME],
			self::RETURN_DATE_TO => ['Type' => FieldType::DATETIME],
			self::RETURN_CONTACT => [
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getContactSelectorSettings(),
			],
			self::RETURN_STATUS => ['Type' => FieldType::SELECT, 'Options' => self::getStatusOptions()],
			self::RETURN_DEAL_ID => ['Type' => FieldType::INT],
		]);
	}

	public function execute(): int
	{
		$eventData = (array)$this->getRootActivity()->getRawPropertyValue(\CBPDocument::PARAM_TRIGGER_EVENT_DATA);
		$document = (array)($eventData[BookingTriggerEvent::PARAM_BOOKING] ?? []);

		$this->{self::RETURN_BOOKING_ID} = (int)($eventData[BookingTriggerEvent::PARAM_BOOKING_ID] ?? 0);
		$this->{self::RETURN_DATE_FROM} = $document[BookingDocument::FIELD_DATE_FROM] ?? null;
		$this->{self::RETURN_DATE_TO} = $document[BookingDocument::FIELD_DATE_TO] ?? null;
		$this->{self::RETURN_CONTACT} = $document[BookingDocument::FIELD_CONTACT] ?? null;
		$this->{self::RETURN_STATUS} = (string)($eventData[BookingTriggerEvent::PARAM_STATUS] ?? '');
		$this->{self::RETURN_DEAL_ID} = (int)($document[BookingDocument::FIELD_DEAL_ID] ?? 0);

		return CBPActivityExecutionStatus::Closed;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			self::PARAM_STATUS_FILTER => [
				'Name' => Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_PROPERTY_STATUSES') ?? '',
				'Description' => Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_PROPERTY_STATUSES_DESCR') ?? '',
				'FieldName' => self::PARAM_STATUS_FILTER,
				'Type' => FieldType::SELECT,
				'Options' => self::getStatusOptions(),
				'Multiple' => true,
				'AllowSelection' => false,
			],
		];
	}

	/**
	 * The options of both the filter and the returned status: the printable value of the returned field is
	 * the label of the option the event carries.
	 */
	public static function getStatusOptions(): array
	{
		return [
			self::STATUS_CONFIRMED_BY_CLIENT =>
				Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_STATUS_CONFIRMED_BY_CLIENT') ?? ''
			,
			self::STATUS_CONFIRMED_BY_MANAGER =>
				Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_STATUS_CONFIRMED_BY_MANAGER') ?? ''
			,
			self::STATUS_UNCONFIRMED =>
				Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_STATUS_UNCONFIRMED') ?? ''
			,
			self::STATUS_COMING_SOON =>
				Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_STATUS_COMING_SOON') ?? ''
			,
			self::STATUS_DELAYED_COUNTER_ACTIVATED =>
				Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_STATUS_DELAYED_COUNTER_ACTIVATED') ?? ''
			,
			self::STATUS_CONFIRM_COUNTER_ACTIVATED =>
				Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_STATUS_CONFIRM_COUNTER_ACTIVATED') ?? ''
			,
			self::STATUS_CANCELED_BY_CLIENT =>
				Loc::getMessage('BOOKING_STATUS_CHANGED_TRIGGER_STATUS_CANCELED_BY_CLIENT') ?? ''
			,
		];
	}

	/**
	 * The filter of the node against the status the event carries. A node saved without the filter takes
	 * every status change; a filled one takes the picked statuses alone.
	 */
	public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		if ((int)$parameters->get(BookingTriggerEvent::PARAM_BOOKING_ID) <= 0)
		{
			return Result::createError(new Error(
				'the event carries no booking',
				BookingTriggerEvent::FILTER_REFUSAL_CODE_PREFIX . 'NO_BOOKING',
			));
		}

		$selected = \CBPHelper::flatten($this->getRawProperty(self::PARAM_STATUS_FILTER));
		if (\CBPHelper::isEmptyValue($selected))
		{
			return Result::createOk();
		}

		$status = (string)$parameters->get(BookingTriggerEvent::PARAM_STATUS);
		if (in_array($status, array_map('strval', $selected), true))
		{
			return Result::createOk();
		}

		return Result::createError(new Error(
			'the status of the booking is outside the filter',
			BookingTriggerEvent::FILTER_REFUSAL_CODE_PREFIX . 'STATUS_NOT_MATCHED',
		));
	}

	protected static function getModuleId(): ?string
	{
		return 'booking';
	}

	// The trigger row is published against the document named here; left to the default it lands on the
	// Workflow pseudo-document, where no booking event ever finds it.
	protected function getDocumentComplexType(): array
	{
		return BookingDocument::getComplexType();
	}

	// The designer builds the node without this module, so the settings of BookingDocument are repeated here.
	private static function getContactSelectorSettings(): array
	{
		return [
			'entity' => ['id' => 'contact', 'dynamicLoad' => true, 'dynamicSearch' => true],
			'enableSearch' => true,
		];
	}
}
