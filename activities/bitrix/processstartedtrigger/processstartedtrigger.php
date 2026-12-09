<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStartedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunStartType;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Процесс запущен»: starts the handler on every run created of a source template, the type of the start
 * and the user who started it being among the selected ones.
 */
class CBPProcessStartedTrigger extends BaseProcessControlTrigger
{
	public const TYPE_NOT_SELECTED = 'process_started_type_not_selected';
	public const USER_NOT_SELECTED = 'process_started_user_not_selected';
	public const ERROR_TYPES_EMPTY = 'process_started_types_empty';
	public const ERROR_TYPE_UNKNOWN = 'process_started_type_unknown';
	public const ERROR_STARTER_NOT_USER = 'process_started_starter_not_user';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessStartedTrigger::PROPERTY_RUN_START_TYPES]
			= ProcessStartedTrigger::getRunStartTypes();
		$this->arProperties[ProcessStartedTrigger::PROPERTY_STARTED_BY_USERS] = [];
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::RunStarted;
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessStartedTrigger::FIELD_RUN_START_TYPE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_FIELD_RUN_START_TYPE'),
				'Type' => FieldType::SELECT,
				'Options' => self::getRunStartTypeOptions(),
			],
			ProcessStartedTrigger::FIELD_PARENT_WORKFLOW_ID => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_FIELD_PARENT_WORKFLOW_ID'),
				'Type' => FieldType::STRING,
			],
		];
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessStartedTrigger::PROPERTY_RUN_START_TYPES => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_PROPERTY_RUN_START_TYPES'),
				'FieldName' => ProcessStartedTrigger::PROPERTY_RUN_START_TYPES,
				'Type' => FieldType::SELECT,
				'Required' => false,
				'Multiple' => true,
				'Options' => self::getRunStartTypeOptions(),
				'Default' => ProcessStartedTrigger::getRunStartTypes(),
			],
			ProcessStartedTrigger::PROPERTY_STARTED_BY_USERS => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_PROPERTY_STARTED_BY_USERS'),
				'FieldName' => ProcessStartedTrigger::PROPERTY_STARTED_BY_USERS,
				'Type' => FieldType::USER,
				'Required' => false,
				'Multiple' => true,
				'AllowSelection' => false,
				'Default' => [],
			],
		];
	}

	protected static function validateOwnProperties(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		return [
			...self::validateRunStartTypes($properties),
			...self::validateStartedByUsers($properties),
		];
	}

	/**
	 * A node without the condition «Тип запуска» keeps its default, every type; an empty choice or a value that
	 * is no type of the start is an error.
	 */
	private static function validateRunStartTypes(array $properties): array
	{
		if (!array_key_exists(ProcessStartedTrigger::PROPERTY_RUN_START_TYPES, $properties))
		{
			return [];
		}

		$values = self::normalizeValues($properties[ProcessStartedTrigger::PROPERTY_RUN_START_TYPES]);
		if ($values === [])
		{
			return [
				self::makeOwnError(
					ProcessStartedTrigger::PROPERTY_RUN_START_TYPES,
					self::ERROR_TYPES_EMPTY,
					Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_ERROR_TYPES_EMPTY'),
				),
			];
		}

		foreach ($values as $value)
		{
			if (!is_string($value) || WorkflowRunStartType::tryFrom($value) === null)
			{
				return [
					self::makeOwnError(
						ProcessStartedTrigger::PROPERTY_RUN_START_TYPES,
						self::ERROR_TYPE_UNKNOWN,
						Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_ERROR_TYPE_UNKNOWN'),
					),
				];
			}
		}

		return [];
	}

	/**
	 * «Кто запустил» takes the users of the form user_N only: a department, a group, a role of the document or an
	 * expression is not expanded at the start, so the condition with it would never match.
	 */
	private static function validateStartedByUsers(array $properties): array
	{
		$values = self::normalizeValues($properties[ProcessStartedTrigger::PROPERTY_STARTED_BY_USERS] ?? []);
		foreach ($values as $value)
		{
			if (self::toSelectedUserId($value) === null)
			{
				return [
					self::makeOwnError(
						ProcessStartedTrigger::PROPERTY_STARTED_BY_USERS,
						self::ERROR_STARTER_NOT_USER,
						Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_ERROR_STARTER_NOT_USER'),
					),
				];
			}
		}

		return [];
	}

	/**
	 * The prefilter of the published node by the same rules as {@see self::checkOwnApplyRules()}: a known type of
	 * the start the node does not watch, or a user it does not watch, drops it before the run and the rights are
	 * looked at. An event without a known type is kept for the type: the own rules refuse it later, with an entry.
	 * A node published without a condition has the default of the condition.
	 */
	public static function matchesEvent(array $properties, ProcessControlEvent $event): bool
	{
		$type = $event->payload[ProcessStartedTrigger::PAYLOAD_RUN_START_TYPE] ?? null;
		if (is_string($type) && WorkflowRunStartType::tryFrom($type) !== null)
		{
			$selectedTypes
				= array_key_exists(ProcessStartedTrigger::PROPERTY_RUN_START_TYPES, $properties)
					? self::normalizeValues($properties[ProcessStartedTrigger::PROPERTY_RUN_START_TYPES])
					: ProcessStartedTrigger::getRunStartTypes()
			;
			if (!self::isSelectedType($type, $selectedTypes))
			{
				return false;
			}
		}

		return self::isSelectedUser(
			$event->run?->startedBy,
			self::normalizeValues($properties[ProcessStartedTrigger::PROPERTY_STARTED_BY_USERS] ?? []),
		);
	}

	/**
	 * Nothing selected in «Тип запуска» means the node never starts, so is a type unknown to the node. Nobody
	 * selected in «Кто запустил» means any user and no user; somebody selected leaves out a start without a user.
	 */
	protected function checkOwnApplyRules(TriggerParameters $parameters): Result
	{
		$selectedTypes = self::normalizeValues(
			$this->arProperties[ProcessStartedTrigger::PROPERTY_RUN_START_TYPES] ?? [],
		);
		if (!self::isSelectedType($parameters->get(ProcessStartedTrigger::PAYLOAD_RUN_START_TYPE), $selectedTypes))
		{
			return Result::createError(new Error('the type of the start is not selected', self::TYPE_NOT_SELECTED));
		}

		$selectedUsers = self::normalizeValues(
			$this->arProperties[ProcessStartedTrigger::PROPERTY_STARTED_BY_USERS] ?? [],
		);
		if (!self::isSelectedUser($parameters->get(ProcessControlTrigger::FIELD_STARTED_BY), $selectedUsers))
		{
			return Result::createError(new Error('the user who started is not selected', self::USER_NOT_SELECTED));
		}

		return Result::createOk();
	}

	protected function applyOwnEventData(array $eventData): void
	{
		$type = $eventData[ProcessStartedTrigger::PAYLOAD_RUN_START_TYPE] ?? null;
		$parentWorkflowId = $eventData[ProcessStartedTrigger::PAYLOAD_PARENT_WORKFLOW_ID] ?? null;

		$this->arProperties[ProcessStartedTrigger::FIELD_RUN_START_TYPE]
			= is_string($type) ? WorkflowRunStartType::tryFrom($type)?->value : null;
		$this->arProperties[ProcessStartedTrigger::FIELD_PARENT_WORKFLOW_ID]
			= is_string($parentWorkflowId) ? $parentWorkflowId : '';
	}

	protected static function getOwnTestRunValues(): array
	{
		return [
			ProcessStartedTrigger::FIELD_RUN_START_TYPE => WorkflowRunStartType::Child->value,
			ProcessStartedTrigger::FIELD_PARENT_WORKFLOW_ID => '',
		];
	}

	/**
	 * A test run started from the node is a child of itself: the parent run is the test run.
	 */
	public function executeWithPayload(ExecutionPayload $payload)
	{
		$status = parent::executeWithPayload($payload);

		$testRun = $this->getTestRunContext();
		if ($testRun !== null && $testRun->isStartNode($this))
		{
			$this->arProperties[ProcessStartedTrigger::FIELD_PARENT_WORKFLOW_ID]
				= (string)$this->getWorkflowInstanceId();
		}

		return $status;
	}

	/**
	 * @param list<mixed> $selected
	 */
	private static function isSelectedType(mixed $type, array $selected): bool
	{
		return
			is_string($type)
			&& WorkflowRunStartType::tryFrom($type) !== null
			&& in_array($type, $selected, true)
		;
	}

	/**
	 * Groups and departments in the condition are not expanded: only the users of the form user_N are compared.
	 *
	 * @param list<mixed> $selected
	 */
	private static function isSelectedUser(mixed $startedBy, array $selected): bool
	{
		if ($selected === [])
		{
			return true;
		}

		$userId = self::toUserId($startedBy);
		if ($userId === null)
		{
			return false;
		}

		foreach ($selected as $value)
		{
			if (self::toSelectedUserId($value) === $userId)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return ?int the id of a user selected in «Кто запустил», null - the value is no user of the form user_N
	 */
	private static function toSelectedUserId(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^user_([0-9]+)$/D', $value, $matches) === 1)
		{
			$userId = (int)$matches[1];

			return $userId > 0 ? $userId : null;
		}

		return null;
	}

	private static function toUserId(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}

		if (is_string($value) && preg_match('/^(?:user_)?([0-9]+)$/D', $value, $matches) === 1)
		{
			$userId = (int)$matches[1];

			return $userId > 0 ? $userId : null;
		}

		return null;
	}

	/**
	 * @return list<mixed> the values of a condition without the empty ones
	 */
	private static function normalizeValues(mixed $value): array
	{
		$values = is_array($value) ? $value : [$value];

		return array_values(array_filter($values, static fn(mixed $item): bool => $item !== null && $item !== ''));
	}

	private static function makeOwnError(string $parameter, string $code, ?string $message): array
	{
		return [
			'code' => $code,
			'parameter' => $parameter,
			'message' => (string)$message,
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function getRunStartTypeOptions(): array
	{
		return [
			WorkflowRunStartType::Manual->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_RUN_START_TYPE_MANUAL'),
			WorkflowRunStartType::Event->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_RUN_START_TYPE_EVENT'),
			WorkflowRunStartType::Child->value
				=> (string)Loc::getMessage('BIZPROC_PROCESS_STARTED_TRIGGER_RUN_START_TYPE_CHILD'),
		];
	}
}
