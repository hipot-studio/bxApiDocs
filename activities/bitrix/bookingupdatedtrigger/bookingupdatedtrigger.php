<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Result;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingTriggerEvent;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingUpdatedTrigger extends BaseTrigger
{
	private const RETURN_BOOKING_ID = 'BookingId';
	private const RETURN_DATE_FROM = 'DateFrom';
	private const RETURN_DATE_TO = 'DateTo';
	private const RETURN_CONTACT = 'Contact';
	private const RETURN_PREVIOUS_DATE_FROM = 'PreviousDateFrom';
	private const RETURN_PREVIOUS_DATE_TO = 'PreviousDateTo';
	private const RETURN_PREVIOUS_CONTACT = 'PreviousContact';
	private const RETURN_DEAL_ID = 'DealId';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			self::RETURN_BOOKING_ID => null,
			self::RETURN_DATE_FROM => null,
			self::RETURN_DATE_TO => null,
			self::RETURN_CONTACT => null,
			self::RETURN_PREVIOUS_DATE_FROM => null,
			self::RETURN_PREVIOUS_DATE_TO => null,
			self::RETURN_PREVIOUS_CONTACT => null,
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
			self::RETURN_PREVIOUS_DATE_FROM => ['Type' => FieldType::DATETIME],
			self::RETURN_PREVIOUS_DATE_TO => ['Type' => FieldType::DATETIME],
			self::RETURN_PREVIOUS_CONTACT => [
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getContactSelectorSettings(),
			],
			self::RETURN_DEAL_ID => ['Type' => FieldType::INT],
		]);
	}

	public function execute(): int
	{
		$eventData = (array)$this->getRootActivity()->getRawPropertyValue(\CBPDocument::PARAM_TRIGGER_EVENT_DATA);
		$document = (array)($eventData[BookingTriggerEvent::PARAM_BOOKING] ?? []);
		$previousDocument = (array)($eventData[BookingTriggerEvent::PARAM_PREVIOUS_BOOKING] ?? []);

		$this->{self::RETURN_BOOKING_ID} = (int)($eventData[BookingTriggerEvent::PARAM_BOOKING_ID] ?? 0);
		$this->{self::RETURN_DATE_FROM} = $document[BookingDocument::FIELD_DATE_FROM] ?? null;
		$this->{self::RETURN_DATE_TO} = $document[BookingDocument::FIELD_DATE_TO] ?? null;
		$this->{self::RETURN_CONTACT} = $document[BookingDocument::FIELD_CONTACT] ?? null;
		$this->{self::RETURN_PREVIOUS_DATE_FROM} = $previousDocument[BookingDocument::FIELD_DATE_FROM] ?? null;
		$this->{self::RETURN_PREVIOUS_DATE_TO} = $previousDocument[BookingDocument::FIELD_DATE_TO] ?? null;
		$this->{self::RETURN_PREVIOUS_CONTACT} = $previousDocument[BookingDocument::FIELD_CONTACT] ?? null;
		$this->{self::RETURN_DEAL_ID} = (int)($document[BookingDocument::FIELD_DEAL_ID] ?? 0);

		return CBPActivityExecutionStatus::Closed;
	}

	public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		if ((int)$parameters->get(BookingTriggerEvent::PARAM_BOOKING_ID) <= 0)
		{
			return Result::createError(new Error(
				'the event carries no booking',
				BookingTriggerEvent::FILTER_REFUSAL_CODE_PREFIX . 'NO_BOOKING',
			));
		}

		return Result::createOk();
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
