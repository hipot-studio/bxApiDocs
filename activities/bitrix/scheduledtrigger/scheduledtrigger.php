<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Config\FieldsFrameworkFeature;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPScheduledTrigger extends \Bitrix\Bizproc\Activity\BaseTrigger
{
	public const PROPERTY_SCHEDULE_TYPE = 'ScheduleType';
	public const PROPERTY_RUN_AT = 'RunAt';
	public const PROPERTY_INTERVAL = 'Interval';
	public const PROPERTY_INTERVAL_TEXT = 'Interval_text';
	public const PROPERTY_WEEK_DAYS = 'WeekDays';
	public const PROPERTY_MONTH_DAY = 'MonthDay';
	public const PROPERTY_YEAR_MONTH = 'YearMonth';
	public const PROPERTY_SPREAD_START = 'SpreadStart';
	public const RETURN_PROPERTY_SCHEDULED_AT = 'ScheduledAt';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			self::PROPERTY_SCHEDULE_TYPE => \Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Once->value,
			self::PROPERTY_RUN_AT => null,
			self::PROPERTY_INTERVAL => 1,
			self::PROPERTY_WEEK_DAYS => [],
			self::PROPERTY_MONTH_DAY => null,
			self::PROPERTY_YEAR_MONTH => null,
			self::PROPERTY_SPREAD_START => 'N',
			self::RETURN_PROPERTY_SCHEDULED_AT => null,
		];

		$this->setPropertiesTypes([
			self::RETURN_PROPERTY_SCHEDULED_AT => [
				'Type' => FieldType::DATETIME,
			],
		]);
	}

	public function execute(): int
	{
		$context = $this->getEventData();

		$this->{self::RETURN_PROPERTY_SCHEDULED_AT} = $this->createScheduledAtValue($context['scheduledAt'] ?? null);

		return \CBPActivityExecutionStatus::Closed;
	}

	public static function getTestRunTimeReturnNames(): array
	{
		return [self::RETURN_PROPERTY_SCHEDULED_AT];
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$errors,
	): bool
	{
		$errors = [];
		$properties = [];
		$currentValues = is_array($currentValues) ? $currentValues : [];

		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$map = static::getPropertiesMap($documentType, $currentValues);
		$dependentSettingsErrors = [];
		if (FieldsFrameworkFeature::isEnabled())
		{
			$currentValues = static::applyDependentSettings($map, $currentValues, $dependentSettingsErrors);
		}

		$map[self::PROPERTY_INTERVAL_TEXT] = [
			'FieldName' => self::PROPERTY_INTERVAL_TEXT,
			'Type' => FieldType::STRING,
		];

		foreach ($map as $id => $property)
		{
			$value = $documentService->getFieldInputValue(
				$documentType,
				$property,
				$property['FieldName'],
				$currentValues,
				$errors,
			);

			if (!empty($errors))
			{
				array_push($errors, ...$dependentSettingsErrors);

				return false;
			}

			$properties[$id] = $value;
		}

		$user = new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser);
		$errors = [...static::validateProperties($properties, $user), ...$dependentSettingsErrors];
		if ($errors)
		{
			return false;
		}

		unset($properties[self::PROPERTY_INTERVAL_TEXT]);

		$currentActivity = &\CBPWorkflowTemplateLoader::findActivityByName($workflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$scheduleTypes = self::getScheduleTypes();
		$allowedScheduleTypes = [
			\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Once->value,
			...array_keys($scheduleTypes),
		];
		$scheduleInput = [
			'ScheduleType' => [
				'Kind' => 'enum',
				'FieldName' => self::PROPERTY_SCHEDULE_TYPE,
				'Default' => \Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Once->value,
				'Allowed' => $allowedScheduleTypes,
			],
		];

		return [
			self::PROPERTY_SCHEDULE_TYPE => [
				'Name' => Loc::getMessage('BPSCT_SCHEDULE_TYPE'),
				'FieldName' => self::PROPERTY_SCHEDULE_TYPE,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => $scheduleTypes,
			],
			self::PROPERTY_RUN_AT => [
				'Name' => Loc::getMessage('BPSCT_RUN_AT'),
				'FieldName' => self::PROPERTY_RUN_AT,
				'Type' => FieldType::DATETIME,
				'Required' => true,
				'Settings' => [
					'defaultDate' => (new \Bitrix\Main\Type\DateTime())
						->disableUserTime()
						->setTime(0, 0)
						->toString(),
				],
			],
			self::PROPERTY_INTERVAL => [
				'Name' => Loc::getMessage('BPSCT_INTERVAL'),
				'Visibility' => [
					'Inputs' => $scheduleInput,
					'When' => [
						'Property' => self::PROPERTY_SCHEDULE_TYPE,
						'Op' => 'in',
						'Values' => array_keys($scheduleTypes),
					],
					'History' => false,
				],
				'FieldName' => self::PROPERTY_INTERVAL,
				'Type' => FieldType::SELECT,
				'Options' => self::getIntervalOptions(),
			],
			self::PROPERTY_WEEK_DAYS => [
				'Name' => Loc::getMessage('BPSCT_WEEK_DAYS'),
				'Visibility' => [
					'Inputs' => $scheduleInput,
					'When' => [
						'Property' => self::PROPERTY_SCHEDULE_TYPE,
						'Op' => 'eq',
						'Value' => \Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Weekly->value,
					],
					'History' => false,
				],
				'FieldName' => self::PROPERTY_WEEK_DAYS,
				'Type' => FieldType::SELECT,
				'Multiple' => true,
				'Options' => \Bitrix\Bizproc\Calc\Libs\DateLib::getWeekDayFullNames(),
			],
			self::PROPERTY_YEAR_MONTH => [
				'Name' => Loc::getMessage('BPSCT_YEAR_MONTH'),
				'Visibility' => [
					'Inputs' => $scheduleInput,
					'When' => [
						'Property' => self::PROPERTY_SCHEDULE_TYPE,
						'Op' => 'eq',
						'Value' => \Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Yearly->value,
					],
					'History' => false,
				],
				'FieldName' => self::PROPERTY_YEAR_MONTH,
				'Type' => FieldType::SELECT,
				'Options' => \Bitrix\Bizproc\Calc\Libs\DateLib::getMonthFullNames(),
			],
			self::PROPERTY_MONTH_DAY => [
				'Name' => Loc::getMessage('BPSCT_MONTH_DAY'),
				'Visibility' => [
					'Inputs' => $scheduleInput,
					'When' => [
						'Property' => self::PROPERTY_SCHEDULE_TYPE,
						'Op' => 'in',
						'Values' => [
							\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Monthly->value,
							\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Yearly->value,
						],
					],
					'History' => false,
				],
				'FieldName' => self::PROPERTY_MONTH_DAY,
				'Type' => FieldType::INT,
			],
			self::PROPERTY_SPREAD_START => [
				'Name' => Loc::getMessage('BPSCT_SPREAD_START'),
				'Description' => Loc::getMessage('BPSCT_SPREAD_START_HINT'),
				'FieldName' => self::PROPERTY_SPREAD_START,
				'Type' => FieldType::BOOL,
				'Default' => 'N',
			],
		];
	}

	public static function validateProperties($arTestProperties = [], ?CBPWorkflowTemplateUser $user = null): array
	{
		$errors = [];

		$scheduleType = $arTestProperties[self::PROPERTY_SCHEDULE_TYPE] ?? null;

		if (!$scheduleType)
		{
			$errors[] = [
				'code' => self::PROPERTY_SCHEDULE_TYPE,
				'message' => Loc::getMessage('BPSCT_SCHEDULE_TYPE_EMPTY'),
			];
		}

		$runAt = $arTestProperties[self::PROPERTY_RUN_AT] ?? null;
		if (!$runAt)
		{
			$errors[] = [
				'code' => self::PROPERTY_RUN_AT,
				'message' => Loc::getMessage('BPSCT_RUN_AT_EMPTY'),
			];
		}

		$interval = $arTestProperties[self::PROPERTY_INTERVAL] ?? null;
		$intervalText = $arTestProperties[self::PROPERTY_INTERVAL_TEXT] ?? null;

		if (empty($interval) && empty($intervalText) || is_numeric($interval) && ($interval < 1 || $interval > 12))
		{
			$errors[] = [
				'code' => self::PROPERTY_INTERVAL,
				'message' => Loc::getMessage('BPSCT_INTERVAL_INVALID'),
			];
		}

		return array_merge($errors, parent::validateProperties($arTestProperties, $user));
	}

	public function createApplyRules(): array
	{
		$rules = parent::createApplyRules();
		$rules['TriggerName'] = $this->getName();

		return $rules;
	}

	public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		$expectedTriggerName = $rules['TriggerName'] ?? null;
		$triggerName = $parameters->get('triggerName');

		if ($expectedTriggerName !== $triggerName)
		{
			return Result::createError(new Error('scheduled trigger mismatch'));
		}

		return Result::createOk();
	}

	/**
	 * The queue may still hold messages stamped in the culture format by the previous version, so only a
	 * strict DATE_ATOM match is read as an absolute moment; anything else goes to the culture-format parser.
	 */
	private function createScheduledAtValue(mixed $value): ?\Bitrix\Main\Type\DateTime
	{
		if (!is_string($value) || $value === '')
		{
			return $this->createDateTimeValue($value);
		}

		$scheduledAt = \DateTimeImmutable::createFromFormat(DATE_ATOM, $value);
		if ($scheduledAt === false)
		{
			return $this->createDateTimeValue($value);
		}

		return \Bitrix\Main\Type\DateTime::createFromTimestamp($scheduledAt->getTimestamp());
	}

	private function createDateTimeValue(mixed $value): ?\Bitrix\Main\Type\DateTime
	{
		// CBPHelper reads every form a dispatcher may send, including the serialized bizproc datetime
		// whose trailing offset a plain DateTime constructor would drop.
		$timestamp = CBPHelper::makeTimestamp($value);

		return $timestamp > 0 ? \Bitrix\Main\Type\DateTime::createFromTimestamp($timestamp) : null;
	}

	/**
	 * @return array
	 */
	protected static function getScheduleTypes(): array
	{
		return [
			\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Hourly->value => Loc::getMessage('BPSCT_SCHEDULE_TYPE_HOURLY'),
			\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Daily->value => Loc::getMessage('BPSCT_SCHEDULE_TYPE_DAILY'),
			\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Weekly->value => Loc::getMessage('BPSCT_SCHEDULE_TYPE_WEEKLY'),
			\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Monthly->value => Loc::getMessage('BPSCT_SCHEDULE_TYPE_MONTHLY'),
			\Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduleType::Yearly->value => Loc::getMessage('BPSCT_SCHEDULE_TYPE_YEARLY'),
		];
	}

	private static function getIntervalOptions(): array
	{
		$options = [];
		for ($i = 1; $i <= 12; $i++)
		{
			$options[$i] = $i;
		}

		return $options;
	}
}
