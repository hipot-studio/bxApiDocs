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

class CBPBookingCanceledTrigger extends BaseTrigger
{
	private const PARAM_SOURCE_FILTER = 'SourceFilter';

	private const RETURN_BOOKING_ID = 'BookingId';
	private const RETURN_DATE_FROM = 'DateFrom';
	private const RETURN_DATE_TO = 'DateTo';
	private const RETURN_CONTACT = 'Contact';
	private const RETURN_SOURCE = 'Source';
	private const RETURN_DEAL_ID = 'DealId';

	/**
	 * Sources the dispatcher raises the event with, mirrored as literals on purpose: the designer asks a
	 * node for its settings without loading the module that owns it, so a booking class read from here
	 * would be missing. The unit test of the node holds the two lists together.
	 */
	private const SOURCE_CANCELED_BY_CLIENT = 'canceledByClient';
	private const SOURCE_REMOVED = 'removed';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			self::PARAM_SOURCE_FILTER => null,
			self::RETURN_BOOKING_ID => null,
			self::RETURN_DATE_FROM => null,
			self::RETURN_DATE_TO => null,
			self::RETURN_CONTACT => null,
			self::RETURN_SOURCE => null,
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
			self::RETURN_SOURCE => ['Type' => FieldType::SELECT, 'Options' => self::getSourceOptions()],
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
		$this->{self::RETURN_SOURCE} = (string)($eventData[BookingTriggerEvent::PARAM_SOURCE] ?? '');
		$this->{self::RETURN_DEAL_ID} = (int)($document[BookingDocument::FIELD_DEAL_ID] ?? 0);

		return CBPActivityExecutionStatus::Closed;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			self::PARAM_SOURCE_FILTER => [
				'Name' => Loc::getMessage('BOOKING_CANCELED_TRIGGER_PROPERTY_SOURCE') ?? '',
				'Description' => Loc::getMessage('BOOKING_CANCELED_TRIGGER_PROPERTY_SOURCE_DESCR') ?? '',
				'FieldName' => self::PARAM_SOURCE_FILTER,
				'Type' => FieldType::SELECT,
				'Options' => self::getSourceOptions(),
				'Multiple' => false,
				// An unset filter means any source, so the setting stays optional: made required, the
				// branch taking every cancellation would be unreachable from the interface.
				'Required' => false,
				'AllowSelection' => false,
			],
		];
	}

	/**
	 * The options of both the filter and the returned source: the printable value of the returned field is
	 * the label of the option the event carries.
	 */
	public static function getSourceOptions(): array
	{
		return [
			self::SOURCE_CANCELED_BY_CLIENT =>
				Loc::getMessage('BOOKING_CANCELED_TRIGGER_SOURCE_CANCELED_BY_CLIENT') ?? ''
			,
			self::SOURCE_REMOVED => Loc::getMessage('BOOKING_CANCELED_TRIGGER_SOURCE_REMOVED') ?? '',
		];
	}

	/**
	 * The filter of the node against the source the event carries. A node saved without the filter takes
	 * any cancellation; a filled one takes the picked source alone.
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

		$selected = \CBPHelper::flatten($this->getRawProperty(self::PARAM_SOURCE_FILTER));
		if (\CBPHelper::isEmptyValue($selected))
		{
			return Result::createOk();
		}

		$source = (string)$parameters->get(BookingTriggerEvent::PARAM_SOURCE);
		if (in_array($source, array_map('strval', $selected), true))
		{
			return Result::createOk();
		}

		return Result::createError(new Error(
			'the source of the cancellation is outside the filter',
			BookingTriggerEvent::FILTER_REFUSAL_CODE_PREFIX . 'SOURCE_NOT_MATCHED',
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
