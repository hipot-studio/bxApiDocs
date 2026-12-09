<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Integration\Bizproc\Document\Task;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\StatusChangedTrigger;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPTasksStatusChangedTrigger extends BaseTrigger
{
	private const PARAM_TITLE = 'Title';
	private const PARAM_STATUS = 'Status';
	private const RETURN_PARAM_INITIATOR = 'Initiator';
	private const RETURN_PARAM_PREVIOUS_STATUS = 'PreviousStatus';
	private const RETURN_PARAM_EVENT_DATE_TIME = 'EventDateTime';
	private const RETURN_PARAM_RETURN_DOCUMENT = 'ReturnDocument';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			self::PARAM_TITLE => '',
			self::PARAM_STATUS => null,

			//return
			self::RETURN_PARAM_INITIATOR => null,
			self::RETURN_PARAM_PREVIOUS_STATUS => null,
			self::RETURN_PARAM_EVENT_DATE_TIME => null,
			self::RETURN_PARAM_RETURN_DOCUMENT => null,
		];

		$this->setPropertiesTypes([
			self::PARAM_TITLE => [
				'Type' => FieldType::STRING,
			],
			self::RETURN_PARAM_INITIATOR => [
				'Type' => FieldType::USER,
			],
			self::RETURN_PARAM_PREVIOUS_STATUS => [
				'Type' => FieldType::SELECT,
				'Options' => self::getStatusOptions(),
			],
			self::RETURN_PARAM_EVENT_DATE_TIME => [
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
		if (!class_exists(StatusChangedTrigger::class))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$eventData = $this->getEventData();

		$initiatorId = (int)($eventData[StatusChangedTrigger::FIELD_INITIATOR_USER_ID] ?? 0);
		// A field of the USER type reads a user as a string, not as a number.
		$this->{self::RETURN_PARAM_INITIATOR} = $initiatorId > 0 ? 'user_' . $initiatorId : null;

		$previousStatus = (int)($eventData[StatusChangedTrigger::FIELD_PREVIOUS_STATUS] ?? 0);
		$this->{self::RETURN_PARAM_PREVIOUS_STATUS} = $previousStatus > 0 ? $previousStatus : null;

		$this->{self::RETURN_PARAM_EVENT_DATE_TIME} = self::createDateTimeValue(
			$eventData[StatusChangedTrigger::FIELD_EVENT_DATE_TIME] ?? null,
		);

		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = $this->resolveEventTaskDocumentId();

		return CBPActivityExecutionStatus::Closed;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			self::PARAM_STATUS => [
				'Name' => Loc::getMessage('TASKS_STATUS_CHANGED_TRIGGER_PROPERTY_STATUS') ?? '',
				'FieldName' => self::PARAM_STATUS,
				'Type' => FieldType::SELECT,
				'Options' => self::getStatusOptions(),
				'Multiple' => true,
				'Required' => true,
			],
		];
	}

	/** The required mark of the map has no check of its own, so an empty status is rejected here. */
	public static function validateProperties($testProperties = [], ?CBPWorkflowTemplateUser $user = null)
	{
		$errors = parent::validateProperties($testProperties, $user);

		foreach (static::getPropertiesMap([]) as $propertyKey => $property)
		{
			if (
				\CBPHelper::getBool($property['Required'] ?? null)
				&& \CBPHelper::isEmptyValue($testProperties[$propertyKey] ?? null)
			)
			{
				$errors[] = [
					'code' => 'NotExist',
					'parameter' => $property['FieldName'] ?? $propertyKey,
					'message' => Loc::getMessage('TASKS_STATUS_CHANGED_TRIGGER_PROPERTY_STATUS_EMPTY') ?? '',
				];
			}
		}

		return $errors;
	}

	/** An empty list is not "any status" but a refusal: the property is required. */
	public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		if (!class_exists(StatusChangedTrigger::class))
		{
			return Result::createError(new Error('the tasks status event dictionary is not available'));
		}

		$selectedStatuses = self::normalizeStatuses($this->getRawProperty(self::PARAM_STATUS));
		if ($selectedStatuses === [])
		{
			return Result::createError(
				new Error(Loc::getMessage('TASKS_STATUS_CHANGED_TRIGGER_PROPERTY_STATUS_EMPTY') ?? ''),
			);
		}

		$eventStatus = (int)$parameters->get(StatusChangedTrigger::FIELD_STATUS);
		if (!in_array($eventStatus, $selectedStatuses, true))
		{
			return Result::createError(
				new Error(Loc::getMessage('TASKS_STATUS_CHANGED_TRIGGER_PROPERTY_STATUS_INCORRECT') ?? ''),
			);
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
		$this->{self::RETURN_PARAM_INITIATOR} = null;
		$this->{self::RETURN_PARAM_PREVIOUS_STATUS} = null;
		$this->{self::RETURN_PARAM_EVENT_DATE_TIME} = null;
		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = null;
	}

	/** The event carries no task id: the document of the process names it, and its id is kept as a string. */
	private function resolveEventTaskDocumentId(): ?array
	{
		$taskId = (int)($this->getDocumentId()[2] ?? 0);

		return $taskId > 0 ? Task::resolveDocumentId($taskId) : null;
	}

	/** Options of both the status filter and the returned previous status. */
	private static function getStatusOptions(): array
	{
		return Loader::includeModule('tasks') ? Task::getStatusOptions() : [];
	}

	/** @return list<int> */
	private static function normalizeStatuses(mixed $value): array
	{
		$statuses = [];
		foreach (\CBPHelper::flatten($value) as $status)
		{
			if (is_scalar($status) && (int)$status > 0)
			{
				$statuses[] = (int)$status;
			}
		}

		return array_values(array_unique($statuses));
	}

	private static function createDateTimeValue(mixed $value): ?DateTime
	{
		// CBPHelper reads every datetime a dispatcher may send, including the offset a DateTime constructor drops.
		$timestamp = \CBPHelper::makeTimestamp($value);

		return $timestamp > 0 ? DateTime::createFromTimestamp($timestamp) : null;
	}
}
