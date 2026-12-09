<?php

declare(strict_types=1);

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanConditions;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanTrigger;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Internal\Service\RunScan\Stall\StallPayload;
use Bitrix\Bizproc\Internal\Service\RunScan\Stall\StallScanSource;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStallTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowWaitType;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Процесс не продвигается» ({@see ProcessStallTrigger}): starts the handler when a run of a source template
 * has not progressed for N. The firings are found by the run scanner ({@see StallScanSource}), not by an event of the
 * engine; the mode and N are a part of the rules of the node, so the counting of its subscription restarts when they
 * change.
 */
class CBPProcessStallTrigger extends BaseProcessControlTrigger implements RunScanTrigger
{
	private const DEFAULT_THRESHOLD = 1;
	private const DEFAULT_THRESHOLD_UNIT = RunScanConditions::UNIT_HOURS;

	/** A test run waits for a task: every field of the node gets a value. */
	private const TEST_IDLE_SECONDS = 4800;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessStallTrigger::PROPERTY_MODE] = ProcessStallTrigger::DEFAULT_MODE;
		$this->arProperties[ProcessStallTrigger::PROPERTY_THRESHOLD] = self::DEFAULT_THRESHOLD;
		$this->arProperties[ProcessStallTrigger::PROPERTY_THRESHOLD_UNIT] = self::DEFAULT_THRESHOLD_UNIT;
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::RunStalled;
	}

	public static function getRunScanSourceClass(): string
	{
		return StallScanSource::class;
	}

	/**
	 * The minimum of N is checked at the publication only: a node published before the minimum was raised keeps
	 * its subscription.
	 *
	 * @throws ArgumentException the rules carry no readable N
	 */
	public static function getRunScanConditions(array $applyRules): RunScanConditions
	{
		$properties =
			is_array($applyRules['Properties'] ?? null)
				? $applyRules['Properties']
				: $applyRules
		;

		$value = $properties[ProcessStallTrigger::PROPERTY_THRESHOLD] ?? null;
		$unit = $properties[ProcessStallTrigger::PROPERTY_THRESHOLD_UNIT] ?? null;
		$errors = array_diff(
			RunScanConditions::validateThreshold($value, $unit),
			[RunScanConditions::ERROR_BELOW_MINIMUM],
		);
		if ($errors !== [])
		{
			throw new ArgumentException(
				'The threshold of the node is not readable: ' . implode(', ', $errors),
				ProcessStallTrigger::PROPERTY_THRESHOLD,
			);
		}

		$mode = ProcessStallTrigger::normalizeMode($properties[ProcessStallTrigger::PROPERTY_MODE] ?? null);

		return new RunScanConditions(
			RunScanConditions::toSeconds((int)$value, (string)$unit),
			[ProcessStallTrigger::PROPERTY_MODE => $mode],
		);
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessStallTrigger::FIELD_LAST_PROGRESS_AT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_FIELD_LAST_PROGRESS_AT'),
				'Type' => FieldType::DATETIME,
			],
			ProcessStallTrigger::FIELD_IDLE_SECONDS => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_FIELD_IDLE_SECONDS'),
				'Type' => FieldType::INT,
			],
			ProcessStallTrigger::FIELD_IDLE_TEXT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_FIELD_IDLE_TEXT'),
				'Type' => FieldType::STRING,
			],
			ProcessStallTrigger::FIELD_WAIT_TYPE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_FIELD_WAIT_TYPE'),
				'Type' => FieldType::SELECT,
				'Options' => self::getWaitTypeOptions(),
			],
			ProcessStallTrigger::FIELD_TASK_ID => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_FIELD_TASK_ID'),
				'Type' => FieldType::INT,
			],
			ProcessStallTrigger::FIELD_TASK_NAME => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_FIELD_TASK_NAME'),
				'Type' => FieldType::STRING,
			],
		];
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessStallTrigger::PROPERTY_MODE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_PROPERTY_MODE'),
				'FieldName' => ProcessStallTrigger::PROPERTY_MODE,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => [
					ProcessStallTrigger::MODE_STALL
						=> (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_MODE_STALL'),
					ProcessStallTrigger::MODE_ANY
						=> (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_MODE_ANY'),
				],
				'Default' => ProcessStallTrigger::DEFAULT_MODE,
			],
			ProcessStallTrigger::PROPERTY_THRESHOLD => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_PROPERTY_THRESHOLD'),
				'FieldName' => ProcessStallTrigger::PROPERTY_THRESHOLD,
				'Type' => FieldType::INT,
				'Required' => true,
				'Default' => self::DEFAULT_THRESHOLD,
			],
			ProcessStallTrigger::PROPERTY_THRESHOLD_UNIT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_PROPERTY_THRESHOLD_UNIT'),
				'FieldName' => ProcessStallTrigger::PROPERTY_THRESHOLD_UNIT,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => [
					RunScanConditions::UNIT_MINUTES
						=> (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_UNIT_MINUTES'),
					RunScanConditions::UNIT_HOURS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_UNIT_HOURS'),
					RunScanConditions::UNIT_DAYS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_UNIT_DAYS'),
				],
				'Default' => self::DEFAULT_THRESHOLD_UNIT,
			],
		];
	}

	protected static function validateOwnProperties(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		$codes = RunScanConditions::validateThreshold(
			$properties[ProcessStallTrigger::PROPERTY_THRESHOLD] ?? null,
			$properties[ProcessStallTrigger::PROPERTY_THRESHOLD_UNIT] ?? null,
		);

		$errors = [];
		foreach ($codes as $code)
		{
			$parameter =
				$code === RunScanConditions::ERROR_UNKNOWN_UNIT
					? ProcessStallTrigger::PROPERTY_THRESHOLD_UNIT
					: ProcessStallTrigger::PROPERTY_THRESHOLD
			;
			$errors[] = [
				'code' => $code,
				'parameter' => $parameter,
				'message' => self::getThresholdErrorMessage($code),
			];
		}

		return $errors;
	}

	protected function applyOwnEventData(array $eventData): void
	{
		$waitType = $eventData[ProcessStallTrigger::FIELD_WAIT_TYPE] ?? null;
		$waitType = $waitType instanceof WorkflowWaitType ? $waitType : WorkflowWaitType::tryFrom((string)$waitType);
		$isTask = $waitType === WorkflowWaitType::Task;
		$taskId = (int)($eventData[ProcessStallTrigger::FIELD_TASK_ID] ?? 0);

		$this->arProperties[ProcessStallTrigger::FIELD_LAST_PROGRESS_AT]
			= self::toDateTime($eventData[ProcessStallTrigger::FIELD_LAST_PROGRESS_AT] ?? null);
		$this->arProperties[ProcessStallTrigger::FIELD_IDLE_SECONDS]
			= max(0, (int)($eventData[ProcessStallTrigger::FIELD_IDLE_SECONDS] ?? 0));
		$this->arProperties[ProcessStallTrigger::FIELD_IDLE_TEXT]
			= (string)($eventData[ProcessStallTrigger::FIELD_IDLE_TEXT] ?? '');
		$this->arProperties[ProcessStallTrigger::FIELD_WAIT_TYPE] = $waitType?->value;
		$this->arProperties[ProcessStallTrigger::FIELD_TASK_ID] = $isTask && $taskId > 0 ? $taskId : null;
		$this->arProperties[ProcessStallTrigger::FIELD_TASK_NAME]
			= $isTask ? (string)($eventData[ProcessStallTrigger::FIELD_TASK_NAME] ?? '') : '';
	}

	protected static function getOwnTestRunValues(): array
	{
		$now = new DateTime();
		$lastProgressAt = DateTime::createFromTimestamp($now->getTimestamp() - self::TEST_IDLE_SECONDS);

		$fields = new StallPayload(
			$lastProgressAt,
			$now,
			WorkflowWaitType::Task,
			0,
			(string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_TEST_TASK_NAME'),
		);

		// a test run publishes the values of the fields themselves, the moment as a moment
		return [
			...$fields->toPayload(),
			ProcessStallTrigger::FIELD_LAST_PROGRESS_AT => $lastProgressAt,
		];
	}

	private static function getThresholdErrorMessage(string $code): string
	{
		return (string)match ($code)
		{
			RunScanConditions::ERROR_NOT_INTEGER
				=> Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_ERROR_THRESHOLD_NOT_INTEGER'),
			RunScanConditions::ERROR_OUT_OF_RANGE
				=> Loc::getMessage(
					'BIZPROC_PROCESS_STALL_TRIGGER_ERROR_THRESHOLD_OUT_OF_RANGE',
					['#MIN#' => RunScanConditions::MIN_VALUE, '#MAX#' => RunScanConditions::MAX_VALUE],
				),
			RunScanConditions::ERROR_UNKNOWN_UNIT
				=> Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_ERROR_THRESHOLD_UNKNOWN_UNIT'),
			RunScanConditions::ERROR_BELOW_MINIMUM
				=> Loc::getMessage(
					'BIZPROC_PROCESS_STALL_TRIGGER_ERROR_THRESHOLD_BELOW_MINIMUM',
					['#MINIMUM#' => self::formatMinimum()],
				),
			default => $code,
		};
	}

	private static function formatMinimum(): string
	{
		return trim(\CBPHelper::formatTimePeriod((new RunScanSettings())->getMinThresholdSeconds()));
	}

	/**
	 * @return array<string, string>
	 */
	private static function getWaitTypeOptions(): array
	{
		return [
			WorkflowWaitType::None->value => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_WAIT_TYPE_NONE'),
			WorkflowWaitType::Task->value => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_WAIT_TYPE_TASK'),
			WorkflowWaitType::Timer->value => (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_WAIT_TYPE_TIMER'),
			WorkflowWaitType::ExternalEvent->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_STALL_TRIGGER_WAIT_TYPE_EXTERNAL_EVENT'),
		];
	}

	/**
	 * The moment comes as a Unix timestamp, the way the base hands its moments to the node.
	 */
	private static function toDateTime(mixed $value): ?DateTime
	{
		if ($value instanceof DateTime)
		{
			return $value;
		}

		$timestamp = filter_var($value, FILTER_VALIDATE_INT);

		return $timestamp !== false && $timestamp > 0 ? DateTime::createFromTimestamp($timestamp) : null;
	}
}
