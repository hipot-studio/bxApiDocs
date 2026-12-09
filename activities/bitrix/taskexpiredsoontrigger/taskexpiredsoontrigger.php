<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Integration\Bizproc\Document\Task;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\TaskExpiredSoonTrigger;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPTaskExpiredSoonTrigger extends BaseTrigger
{
	private const PARAM_TITLE = 'Title';
	private const PARAM_PERIOD = 'Period';
	private const PARAM_PERIOD_UNIT = 'PeriodUnit';
	private const RETURN_PARAM_TASK_DEADLINE = 'TASK_DEADLINE';
	private const RETURN_PARAM_RETURN_DOCUMENT = 'ReturnDocument';
	private const APPLY_RULE_TRIGGER_NAME = 'TriggerName';
	private const UNIT_HOUR = 'hour';
	private const UNIT_DAY = 'day';
	private const MIN_PERIOD = 1;
	private const MAX_PERIOD = [
		self::UNIT_HOUR => 48,
		self::UNIT_DAY => 30,
	];

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			self::PARAM_TITLE => '',
			self::PARAM_PERIOD => null,
			self::PARAM_PERIOD_UNIT => self::UNIT_HOUR,

			//return
			self::RETURN_PARAM_TASK_DEADLINE => null,
			self::RETURN_PARAM_RETURN_DOCUMENT => null,
		];

		$this->setPropertiesTypes([
			self::PARAM_TITLE => [
				'Type' => FieldType::STRING,
			],
			self::RETURN_PARAM_TASK_DEADLINE => [
				'Type' => FieldType::DATETIME,
			],
			self::RETURN_PARAM_RETURN_DOCUMENT => [
				'Type' => FieldType::DOCUMENT,
			],
		]);
	}

	public function execute(): int
	{
		// The activity file outlives a rollback of the tasks module in /bitrix/activities.
		if (!class_exists(TaskExpiredSoonTrigger::class))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$eventData = $this->getEventData();

		$taskId = (int)($eventData[TaskExpiredSoonTrigger::FIELD_TASK_ID] ?? 0);
		$this->{self::RETURN_PARAM_TASK_DEADLINE} = self::createDateTimeValue(
			$eventData[TaskExpiredSoonTrigger::FIELD_DEADLINE] ?? null,
		);

		// A document of a task that is not there is worse than none: the next node would find nothing and
		// report no error at all.
		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = $taskId > 0 ? Task::resolveDocumentId($taskId) : null;

		return CBPActivityExecutionStatus::Closed;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			self::PARAM_PERIOD => [
				'Name' => Loc::getMessage('TASK_EXPIRED_SOON_TRIGGER_PROPERTY_PERIOD') ?? '',
				'FieldName' => self::PARAM_PERIOD,
				'Type' => FieldType::SELECT,
				'Options' => self::getPeriodOptions(),
				// The very limits validateProperties() judges by: the renderer of the node narrows the
				// offered list to the chosen unit and must hold no second copy of them.
				'Settings' => [
					'MinValue' => self::MIN_PERIOD,
					'MaxValueByUnit' => self::MAX_PERIOD,
				],
				'Required' => true,
			],
			self::PARAM_PERIOD_UNIT => [
				'Name' => Loc::getMessage('TASK_EXPIRED_SOON_TRIGGER_PROPERTY_PERIOD_UNIT') ?? '',
				'FieldName' => self::PARAM_PERIOD_UNIT,
				'Type' => FieldType::SELECT,
				'Options' => self::getPeriodUnitOptions(),
				'Required' => true,
			],
		];
	}

	/**
	 * The Required mark of the map has no check of its own, and the allowed number depends on the unit
	 * chosen next to it, which no single list of offered values can express.
	 */
	public static function validateProperties($testProperties = [], ?CBPWorkflowTemplateUser $user = null): array
	{
		$errors = parent::validateProperties($testProperties, $user);

		$rawUnit = is_array($testProperties) ? ($testProperties[self::PARAM_PERIOD_UNIT] ?? null) : null;
		$unit = is_string($rawUnit) ? $rawUnit : '';

		if (!isset(self::MAX_PERIOD[$unit]))
		{
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => self::PARAM_PERIOD_UNIT,
				'message' => Loc::getMessage('TASK_EXPIRED_SOON_TRIGGER_PROPERTY_PERIOD_UNIT_EMPTY') ?? '',
			];

			return $errors;
		}

		$rawPeriod = is_array($testProperties) ? ($testProperties[self::PARAM_PERIOD] ?? null) : null;
		$period = is_scalar($rawPeriod) ? (int)$rawPeriod : 0;

		if ($period < self::MIN_PERIOD || $period > self::MAX_PERIOD[$unit])
		{
			$errors[] = [
				'code' => 'InvalidValue',
				'parameter' => self::PARAM_PERIOD,
				'message' => self::getPeriodRangeMessage($unit),
			];
		}

		return $errors;
	}

	/** The name of the node makes its row of the registry addressable: the schedule fires one node, not a code. */
	public function createApplyRules(): array
	{
		$rules = parent::createApplyRules();
		$rules[self::APPLY_RULE_TRIGGER_NAME] = $this->getName();

		return $rules;
	}

	/** Several nodes of one template share the trigger code, so every one but the addressed stands aside. */
	public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		if (!class_exists(TaskExpiredSoonTrigger::class))
		{
			return Result::createError(new Error('the tasks deadline event dictionary is not available'));
		}

		$expectedTriggerName = self::stringifyValue($rules[self::APPLY_RULE_TRIGGER_NAME] ?? null);
		$triggerName = self::stringifyValue($parameters->get(TaskExpiredSoonTrigger::FIELD_TRIGGER_NAME));

		if ($expectedTriggerName === '' || $expectedTriggerName !== $triggerName)
		{
			return Result::createError(new Error('task deadline trigger mismatch'));
		}

		return Result::createOk();
	}

	protected static function getModuleId(): ?string
	{
		return 'tasks';
	}

	/** Left to the default the row would land on the Workflow pseudo-document, where no task event finds it. */
	protected function getDocumentComplexType(): array
	{
		return Task::resolveDocumentType();
	}

	protected function reInitialize(): void
	{
		parent::reInitialize();

		// BaseTrigger has no setProperty(): the returns are assigned directly, and so they are cleared.
		$this->{self::RETURN_PARAM_TASK_DEADLINE} = null;
		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = null;
	}

	/** One list for both units: the pair is checked when the node is saved, not by the values offered. */
	private static function getPeriodOptions(): array
	{
		$options = [];
		for ($period = self::MIN_PERIOD; $period <= max(self::MAX_PERIOD); $period++)
		{
			$options[$period] = $period;
		}

		return $options;
	}

	private static function getPeriodUnitOptions(): array
	{
		return [
			self::UNIT_HOUR => Loc::getMessage('TASK_EXPIRED_SOON_TRIGGER_PROPERTY_PERIOD_UNIT_HOUR') ?? '',
			self::UNIT_DAY => Loc::getMessage('TASK_EXPIRED_SOON_TRIGGER_PROPERTY_PERIOD_UNIT_DAY') ?? '',
		];
	}

	private static function getPeriodRangeMessage(string $unit): string
	{
		$replace = [
			'#MIN#' => self::MIN_PERIOD,
			'#MAX#' => self::MAX_PERIOD[$unit],
		];

		$message =
			$unit === self::UNIT_DAY
				? Loc::getMessage('TASK_EXPIRED_SOON_TRIGGER_PROPERTY_PERIOD_DAYS_RANGE', $replace)
				: Loc::getMessage('TASK_EXPIRED_SOON_TRIGGER_PROPERTY_PERIOD_HOURS_RANGE', $replace)
		;

		return $message ?? '';
	}

	private static function createDateTimeValue(mixed $value): ?DateTime
	{
		// CBPHelper reads every datetime a dispatcher may send, including the offset a DateTime constructor drops.
		$timestamp = \CBPHelper::makeTimestamp($value);

		return $timestamp > 0 ? DateTime::createFromTimestamp($timestamp) : null;
	}

	private static function stringifyValue(mixed $value): string
	{
		return is_string($value) ? $value : '';
	}
}
