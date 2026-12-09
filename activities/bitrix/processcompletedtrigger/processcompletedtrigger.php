<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\ProcessControl\RunDuration;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessCompletedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowFinishReason;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Процесс завершён»: starts the handler when a run of a source template ends in the ordinary way
 * (the reason «completed»), its duration meeting the condition «Длительность».
 */
class CBPProcessCompletedTrigger extends BaseProcessControlTrigger
{
	public const ERROR_NOT_COMPLETED = 'process_completed_not_completed';
	public const ERROR_CONDITION_INVALID = 'process_completed_condition_invalid';
	public const ERROR_DURATION_UNKNOWN = 'process_completed_duration_unknown';
	public const ERROR_DURATION_MISMATCH = 'process_completed_duration_mismatch';

	private const TEST_RUN_DURATION = 4800;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessCompletedTrigger::PROPERTY_DURATION_MODE] = ProcessCompletedTrigger::MODE_ANY;
		$this->arProperties[ProcessCompletedTrigger::PROPERTY_DURATION_VALUE] = null;
		$this->arProperties[ProcessCompletedTrigger::PROPERTY_DURATION_UNIT] = ProcessCompletedTrigger::UNIT_MINUTES;
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::RunFinished;
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessCompletedTrigger::FIELD_DURATION => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_FIELD_DURATION'),
				'Type' => FieldType::INT,
			],
			ProcessCompletedTrigger::FIELD_DURATION_TEXT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_FIELD_DURATION_TEXT'),
				'Type' => FieldType::STRING,
			],
		];
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		$visibility = [
			'Version' => 1,
			'Inputs' => [
				ProcessCompletedTrigger::PROPERTY_DURATION_MODE => [
					'Kind' => 'enum',
					'FieldName' => ProcessCompletedTrigger::PROPERTY_DURATION_MODE,
					'Default' => ProcessCompletedTrigger::MODE_ANY,
					'Allowed' => ProcessCompletedTrigger::getModes(),
				],
			],
			'When' => [
				'Property' => ProcessCompletedTrigger::PROPERTY_DURATION_MODE,
				'Op' => 'in',
				'Values' => [ProcessCompletedTrigger::MODE_MORE, ProcessCompletedTrigger::MODE_LESS],
			],
			'History' => false,
		];

		return [
			ProcessCompletedTrigger::PROPERTY_DURATION_MODE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_PROPERTY_DURATION_MODE'),
				'FieldName' => ProcessCompletedTrigger::PROPERTY_DURATION_MODE,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => [
					ProcessCompletedTrigger::MODE_ANY
						=> (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_MODE_ANY'),
					ProcessCompletedTrigger::MODE_MORE
						=> (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_MODE_MORE'),
					ProcessCompletedTrigger::MODE_LESS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_MODE_LESS'),
				],
				'Default' => ProcessCompletedTrigger::MODE_ANY,
			],
			ProcessCompletedTrigger::PROPERTY_DURATION_VALUE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_PROPERTY_DURATION_VALUE'),
				'Visibility' => $visibility,
				'FieldName' => ProcessCompletedTrigger::PROPERTY_DURATION_VALUE,
				'Type' => FieldType::INT,
			],
			ProcessCompletedTrigger::PROPERTY_DURATION_UNIT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_PROPERTY_DURATION_UNIT'),
				'Visibility' => $visibility,
				'FieldName' => ProcessCompletedTrigger::PROPERTY_DURATION_UNIT,
				'Type' => FieldType::SELECT,
				'Options' => [
					ProcessCompletedTrigger::UNIT_MINUTES
						=> (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_UNIT_MINUTES'),
					ProcessCompletedTrigger::UNIT_HOURS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_UNIT_HOURS'),
					ProcessCompletedTrigger::UNIT_DAYS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_COMPLETED_TRIGGER_UNIT_DAYS'),
				],
				'Default' => ProcessCompletedTrigger::UNIT_MINUTES,
			],
		];
	}

	protected static function validateOwnProperties(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		return self::validateCondition($properties);
	}

	/**
	 * The field of N is an integer one, and its extraction turns `5-1` or `5 0` into a number silently, so the
	 * condition would see a valid threshold the author never typed. The value is judged as typed before that.
	 */
	protected static function applyPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$errors,
	): bool
	{
		$typedErrors = self::validateTypedValue(is_array($currentValues) ? $currentValues : []);
		if ($typedErrors)
		{
			$errors = $typedErrors;

			return false;
		}

		return parent::applyPropertiesDialogValues(
			$documentType,
			$activityName,
			$workflowTemplate,
			$workflowParameters,
			$workflowVariables,
			$currentValues,
			$errors,
		);
	}

	private static function validateTypedValue(array $currentValues): array
	{
		$mode = self::readMode($currentValues);
		if ($mode !== ProcessCompletedTrigger::MODE_MORE && $mode !== ProcessCompletedTrigger::MODE_LESS)
		{
			return [];
		}

		$value = $currentValues[ProcessCompletedTrigger::PROPERTY_DURATION_VALUE] ?? null;
		if (!is_string($value) || $value === '' || RunDuration::normalizeValue($value) !== null)
		{
			return [];
		}

		return [
			self::makeConditionError(
				ProcessCompletedTrigger::PROPERTY_DURATION_VALUE,
				'process_completed_duration_invalid',
				'BIZPROC_PROCESS_COMPLETED_TRIGGER_ERROR_DURATION_INVALID',
			),
		];
	}

	/**
	 * Asked on every subscription of the source, so only the reason of the end and the validity of the condition
	 * are looked at, with no queries: the duration needs the start of the run, read by the foundation later
	 * and only for the admitted ones. A condition saved around the dialog is cut off before the rights check.
	 */
	public static function matchesEvent(array $properties, ProcessControlEvent $event): bool
	{
		return self::isCompleted($event->payload[ProcessControlTrigger::PAYLOAD_OUTCOME] ?? null)
			&& self::validateCondition($properties) === []
		;
	}

	protected function checkOwnApplyRules(TriggerParameters $parameters): Result
	{
		if (!self::isCompleted($parameters->get(ProcessControlTrigger::PAYLOAD_OUTCOME)))
		{
			return Result::createError(new Error('the run has not completed', self::ERROR_NOT_COMPLETED));
		}

		if (self::validateCondition($this->arProperties) !== [])
		{
			return Result::createError(
				new Error('the condition of the duration is invalid', self::ERROR_CONDITION_INVALID),
			);
		}

		$mode = self::readMode($this->arProperties);
		if ($mode === ProcessCompletedTrigger::MODE_ANY)
		{
			return Result::createOk();
		}

		$duration = RunDuration::calculate(
			$parameters->get(ProcessControlTrigger::FIELD_STARTED_AT),
			$parameters->get(ProcessControlTrigger::FIELD_EVENT_AT),
		);
		if ($duration === null)
		{
			return Result::createError(
				new Error('the duration of the run is unknown', self::ERROR_DURATION_UNKNOWN),
			);
		}

		$value = RunDuration::normalizeValue(
			$this->arProperties[ProcessCompletedTrigger::PROPERTY_DURATION_VALUE] ?? null,
		);
		if (!RunDuration::matches($mode, $value, (string)self::readUnit($this->arProperties), $duration))
		{
			return Result::createError(
				new Error('the duration of the run does not meet the condition', self::ERROR_DURATION_MISMATCH),
			);
		}

		return Result::createOk();
	}

	/**
	 * The mode of the condition does not change the fields: in the mode «любая» an unknown duration leaves them
	 * empty.
	 */
	protected function applyOwnEventData(array $eventData): void
	{
		$duration = RunDuration::calculate(
			$eventData[ProcessControlTrigger::FIELD_STARTED_AT] ?? null,
			$eventData[ProcessControlTrigger::FIELD_EVENT_AT] ?? null,
		);

		$this->arProperties[ProcessCompletedTrigger::FIELD_DURATION] = $duration;
		$this->arProperties[ProcessCompletedTrigger::FIELD_DURATION_TEXT]
			= $duration === null ? '' : RunDuration::format($duration)
		;
	}

	protected static function getOwnTestRunValues(): array
	{
		return [
			ProcessCompletedTrigger::FIELD_DURATION => self::TEST_RUN_DURATION,
			ProcessCompletedTrigger::FIELD_DURATION_TEXT => RunDuration::format(self::TEST_RUN_DURATION),
		];
	}

	/**
	 * The one check of the condition «Длительность» for the dialog and for the start: a condition saved around
	 * the dialog does not fire.
	 *
	 * @return list<array{code: string, parameter: string, message: string}>
	 */
	private static function validateCondition(array $properties): array
	{
		$mode = self::readMode($properties);
		if (!in_array($mode, ProcessCompletedTrigger::getModes(), true))
		{
			return [
				self::makeConditionError(
					ProcessCompletedTrigger::PROPERTY_DURATION_MODE,
					'process_completed_duration_mode_unknown',
					'BIZPROC_PROCESS_COMPLETED_TRIGGER_ERROR_MODE_UNKNOWN',
				),
			];
		}

		if ($mode === ProcessCompletedTrigger::MODE_ANY)
		{
			return [];
		}

		$errors = [];
		if (!in_array(self::readUnit($properties), ProcessCompletedTrigger::getUnits(), true))
		{
			$errors[] = self::makeConditionError(
				ProcessCompletedTrigger::PROPERTY_DURATION_UNIT,
				'process_completed_duration_unit_unknown',
				'BIZPROC_PROCESS_COMPLETED_TRIGGER_ERROR_UNIT_UNKNOWN',
			);
		}

		$value = $properties[ProcessCompletedTrigger::PROPERTY_DURATION_VALUE] ?? null;
		if ($value === null || $value === '')
		{
			$errors[] = self::makeConditionError(
				ProcessCompletedTrigger::PROPERTY_DURATION_VALUE,
				'process_completed_duration_empty',
				'BIZPROC_PROCESS_COMPLETED_TRIGGER_ERROR_DURATION_EMPTY',
			);
		}
		elseif (RunDuration::normalizeValue($value) === null)
		{
			$errors[] = self::makeConditionError(
				ProcessCompletedTrigger::PROPERTY_DURATION_VALUE,
				'process_completed_duration_invalid',
				'BIZPROC_PROCESS_COMPLETED_TRIGGER_ERROR_DURATION_INVALID',
			);
		}

		return $errors;
	}

	/**
	 * No mode is «любая»; a value that is not a string is no mode at all.
	 */
	private static function readMode(array $properties): ?string
	{
		$mode = $properties[ProcessCompletedTrigger::PROPERTY_DURATION_MODE] ?? null;
		if ($mode === null || $mode === '')
		{
			return ProcessCompletedTrigger::MODE_ANY;
		}

		return is_string($mode) ? $mode : null;
	}

	/**
	 * No unit is minutes; a value that is not a string is no unit at all.
	 */
	private static function readUnit(array $properties): ?string
	{
		$unit = $properties[ProcessCompletedTrigger::PROPERTY_DURATION_UNIT] ?? null;
		if ($unit === null || $unit === '')
		{
			return ProcessCompletedTrigger::UNIT_MINUTES;
		}

		return is_string($unit) ? $unit : null;
	}

	private static function isCompleted(mixed $outcome): bool
	{
		return is_array($outcome) && ($outcome['reason'] ?? null) === WorkflowFinishReason::Completed->value;
	}

	private static function makeConditionError(string $parameter, string $code, string $messageCode): array
	{
		return [
			'code' => $code,
			'parameter' => $parameter,
			'message' => (string)Loc::getMessage($messageCode),
		];
	}
}
