<?php

declare(strict_types=1);

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanConditions;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanTrigger;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Internal\Service\RunScan\RunTooLong\RunDurationFormatter;
use Bitrix\Bizproc\Internal\Service\RunScan\RunTooLong\RunTooLongScanSource;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessRunTooLongTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowWaitType;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Процесс выполняется дольше N» ({@see ProcessRunTooLongTrigger}): starts the handler when a run of a source
 * template has been running for N, however it advances. The firings are found by the run scanner
 * ({@see RunTooLongScanSource}), not by an event of the engine; N is a part of the rules of the node, so the counting
 * of its subscription restarts when it changes.
 */
class CBPProcessRunTooLongTrigger extends BaseProcessControlTrigger implements RunScanTrigger
{
	private const DEFAULT_THRESHOLD = 1;
	private const DEFAULT_THRESHOLD_UNIT = RunScanConditions::UNIT_HOURS;

	/** A test run waits for a task: every field of the node gets a value. */
	private const TEST_DURATION_SECONDS = 4800;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessRunTooLongTrigger::PROPERTY_THRESHOLD] = self::DEFAULT_THRESHOLD;
		$this->arProperties[ProcessRunTooLongTrigger::PROPERTY_THRESHOLD_UNIT] = self::DEFAULT_THRESHOLD_UNIT;
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::RunTooLong;
	}

	public static function getRunScanSourceClass(): string
	{
		return RunTooLongScanSource::class;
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

		$value = $properties[ProcessRunTooLongTrigger::PROPERTY_THRESHOLD] ?? null;
		$unit = $properties[ProcessRunTooLongTrigger::PROPERTY_THRESHOLD_UNIT] ?? null;
		$errors = array_diff(
			RunScanConditions::validateThreshold($value, $unit),
			[RunScanConditions::ERROR_BELOW_MINIMUM],
		);
		if ($errors !== [])
		{
			throw new ArgumentException(
				'The threshold of the node is not readable: ' . implode(', ', $errors),
				ProcessRunTooLongTrigger::PROPERTY_THRESHOLD,
			);
		}

		return new RunScanConditions(RunScanConditions::toSeconds((int)$value, (string)$unit), []);
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessRunTooLongTrigger::FIELD_DURATION_SECONDS => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_FIELD_DURATION_SECONDS'),
				'Type' => FieldType::INT,
			],
			ProcessRunTooLongTrigger::FIELD_DURATION => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_FIELD_DURATION'),
				'Type' => FieldType::STRING,
			],
			ProcessRunTooLongTrigger::FIELD_CURRENT_WAIT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_FIELD_CURRENT_WAIT'),
				'Type' => FieldType::SELECT,
				'Options' => self::getWaitTypeOptions(),
			],
		];
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessRunTooLongTrigger::PROPERTY_THRESHOLD => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_PROPERTY_THRESHOLD'),
				'FieldName' => ProcessRunTooLongTrigger::PROPERTY_THRESHOLD,
				'Type' => FieldType::INT,
				'Required' => true,
				'Default' => self::DEFAULT_THRESHOLD,
			],
			ProcessRunTooLongTrigger::PROPERTY_THRESHOLD_UNIT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_PROPERTY_THRESHOLD_UNIT'),
				'FieldName' => ProcessRunTooLongTrigger::PROPERTY_THRESHOLD_UNIT,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => [
					RunScanConditions::UNIT_MINUTES
						=> (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_UNIT_MINUTES'),
					RunScanConditions::UNIT_HOURS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_UNIT_HOURS'),
					RunScanConditions::UNIT_DAYS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_UNIT_DAYS'),
				],
				'Default' => self::DEFAULT_THRESHOLD_UNIT,
			],
		];
	}

	protected static function validateOwnProperties(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		$codes = RunScanConditions::validateThreshold(
			$properties[ProcessRunTooLongTrigger::PROPERTY_THRESHOLD] ?? null,
			$properties[ProcessRunTooLongTrigger::PROPERTY_THRESHOLD_UNIT] ?? null,
		);

		$errors = [];
		foreach ($codes as $code)
		{
			$parameter =
				$code === RunScanConditions::ERROR_UNKNOWN_UNIT
					? ProcessRunTooLongTrigger::PROPERTY_THRESHOLD_UNIT
					: ProcessRunTooLongTrigger::PROPERTY_THRESHOLD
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
		$seconds = max(0, (int)($eventData[ProcessRunTooLongTrigger::FIELD_DURATION_SECONDS] ?? 0));
		$wait = $eventData[ProcessRunTooLongTrigger::FIELD_CURRENT_WAIT] ?? null;
		$wait = $wait instanceof WorkflowWaitType ? $wait : WorkflowWaitType::tryFrom((string)$wait);

		$this->arProperties[ProcessRunTooLongTrigger::FIELD_DURATION_SECONDS] = $seconds;
		$this->arProperties[ProcessRunTooLongTrigger::FIELD_DURATION] = (new RunDurationFormatter())->format($seconds);
		$this->arProperties[ProcessRunTooLongTrigger::FIELD_CURRENT_WAIT] = $wait?->value;
	}

	protected static function getOwnTestRunValues(): array
	{
		$duration = (new RunDurationFormatter())->format(self::TEST_DURATION_SECONDS);

		return [
			ProcessRunTooLongTrigger::FIELD_DURATION_SECONDS => self::TEST_DURATION_SECONDS,
			ProcessRunTooLongTrigger::FIELD_DURATION => $duration,
			ProcessRunTooLongTrigger::FIELD_CURRENT_WAIT => WorkflowWaitType::Task->value,
		];
	}

	private static function getThresholdErrorMessage(string $code): string
	{
		return (string)match ($code)
		{
			RunScanConditions::ERROR_NOT_INTEGER
				=> Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_ERROR_THRESHOLD_NOT_INTEGER'),
			RunScanConditions::ERROR_OUT_OF_RANGE
				=> Loc::getMessage(
					'BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_ERROR_THRESHOLD_OUT_OF_RANGE',
					['#MIN#' => RunScanConditions::MIN_VALUE, '#MAX#' => RunScanConditions::MAX_VALUE],
				),
			RunScanConditions::ERROR_UNKNOWN_UNIT
				=> Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_ERROR_THRESHOLD_UNKNOWN_UNIT'),
			RunScanConditions::ERROR_BELOW_MINIMUM
				=> Loc::getMessage(
					'BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_ERROR_THRESHOLD_BELOW_MINIMUM',
					[
						'#MINIMUM#' => (new RunDurationFormatter())->format(
							(new RunScanSettings())->getMinThresholdSeconds(),
						),
					],
				),
			default => $code,
		};
	}

	/**
	 * @return array<string, string>
	 */
	private static function getWaitTypeOptions(): array
	{
		return [
			WorkflowWaitType::None->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_WAIT_TYPE_NONE'),
			WorkflowWaitType::Task->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_WAIT_TYPE_TASK'),
			WorkflowWaitType::Timer->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_WAIT_TYPE_TIMER'),
			WorkflowWaitType::ExternalEvent->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_RUN_TOO_LONG_TRIGGER_WAIT_TYPE_EXTERNAL_EVENT'),
		];
	}
}
