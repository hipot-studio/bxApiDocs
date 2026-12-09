<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessErrorTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowFaultType;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Ошибка выполнения процесса»: starts the handler on the first unhandled error of a run of a source
 * template, the type of the error being one of the selected ones.
 */
class CBPProcessErrorTrigger extends BaseProcessControlTrigger
{
	public const ERROR_TYPE_NOT_SELECTED = 'process_error_type_not_selected';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessErrorTrigger::PROPERTY_ERROR_TYPES] = ProcessErrorTrigger::getErrorTypes();
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::RunFaulted;
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessErrorTrigger::FIELD_ERROR_TEXT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_FIELD_ERROR_TEXT'),
				'Type' => FieldType::TEXT,
			],
			ProcessErrorTrigger::FIELD_ERROR_NODE_TITLE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_FIELD_ERROR_NODE_TITLE'),
				'Type' => FieldType::STRING,
			],
			ProcessErrorTrigger::FIELD_ERROR_TYPE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_FIELD_ERROR_TYPE'),
				'Type' => FieldType::SELECT,
				'Options' => self::getErrorTypeOptions(),
			],
		];
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessErrorTrigger::PROPERTY_ERROR_TYPES => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_PROPERTY_ERROR_TYPES'),
				'FieldName' => ProcessErrorTrigger::PROPERTY_ERROR_TYPES,
				'Type' => FieldType::SELECT,
				'Required' => false,
				'Multiple' => true,
				'Options' => self::getErrorTypeOptions(),
				'Default' => ProcessErrorTrigger::getErrorTypes(),
			],
		];
	}

	/**
	 * The prefilter of the published node by the same rule as {@see self::checkOwnApplyRules()}: a known type of the
	 * error the node does not watch drops it before the run and the rights are looked at. An event without a known
	 * type is kept: the own rules refuse it later, with an entry. A node published without the condition watches
	 * every type, as the default of the condition does.
	 */
	public static function matchesEvent(array $properties, ProcessControlEvent $event): bool
	{
		$fault = $event->payload[ProcessControlTrigger::PAYLOAD_FAULT] ?? null;
		$type = is_array($fault) ? ($fault['type'] ?? null) : null;
		if (!is_string($type) || WorkflowFaultType::tryFrom($type) === null)
		{
			return true;
		}

		$selected
			= array_key_exists(ProcessErrorTrigger::PROPERTY_ERROR_TYPES, $properties)
				? self::normalizeErrorTypes($properties[ProcessErrorTrigger::PROPERTY_ERROR_TYPES])
				: ProcessErrorTrigger::getErrorTypes()
		;

		return self::isSelectedErrorType($fault, $selected);
	}

	/**
	 * Nothing selected means the node never starts, so is a type unknown to the node.
	 */
	protected function checkOwnApplyRules(TriggerParameters $parameters): Result
	{
		$fault = $parameters->get(ProcessControlTrigger::PAYLOAD_FAULT);
		$selected = self::normalizeErrorTypes($this->arProperties[ProcessErrorTrigger::PROPERTY_ERROR_TYPES] ?? []);

		if (!self::isSelectedErrorType($fault, $selected))
		{
			return Result::createError(
				new Error('the type of the error is not selected', self::ERROR_TYPE_NOT_SELECTED),
			);
		}

		return Result::createOk();
	}

	protected function applyOwnEventData(array $eventData): void
	{
		$fault = $eventData[ProcessControlTrigger::PAYLOAD_FAULT] ?? null;
		$fault = is_array($fault) ? $fault : [];

		$type = WorkflowFaultType::tryFrom((string)($fault['type'] ?? ''));
		$nodeTitle = '';
		if ($type !== null && $type !== WorkflowFaultType::Other)
		{
			$nodeTitle = (string)($fault['activityTitle'] ?? '') ?: (string)($fault['activityName'] ?? '');
		}

		$this->arProperties[ProcessErrorTrigger::FIELD_ERROR_TEXT] = (string)($fault['message'] ?? '');
		$this->arProperties[ProcessErrorTrigger::FIELD_ERROR_NODE_TITLE] = $nodeTitle;
		$this->arProperties[ProcessErrorTrigger::FIELD_ERROR_TYPE] = $type?->value;
	}

	protected static function getOwnTestRunValues(): array
	{
		return [
			ProcessErrorTrigger::FIELD_ERROR_TEXT
				=> (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_TEST_ERROR_TEXT'),
			ProcessErrorTrigger::FIELD_ERROR_NODE_TITLE
				=> (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_TEST_ERROR_NODE_TITLE'),
			ProcessErrorTrigger::FIELD_ERROR_TYPE => WorkflowFaultType::NodeError->value,
		];
	}

	/**
	 * @param list<string> $selected
	 */
	private static function isSelectedErrorType(mixed $fault, array $selected): bool
	{
		$type = is_array($fault) ? ($fault['type'] ?? null) : null;

		return is_string($type) && WorkflowFaultType::tryFrom($type) !== null && in_array($type, $selected, true);
	}

	/**
	 * @return list<string>
	 */
	private static function normalizeErrorTypes(mixed $value): array
	{
		$values = is_array($value) ? $value : [$value];

		return array_values(array_filter($values, 'is_string'));
	}

	/**
	 * @return array<string, string>
	 */
	private static function getErrorTypeOptions(): array
	{
		return [
			WorkflowFaultType::NodeError->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_ERROR_TYPE_NODE_ERROR'),
			WorkflowFaultType::StepLimit->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_ERROR_TYPE_STEP_LIMIT'),
			WorkflowFaultType::Other->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_ERROR_TRIGGER_ERROR_TYPE_OTHER'),
		];
	}
}
