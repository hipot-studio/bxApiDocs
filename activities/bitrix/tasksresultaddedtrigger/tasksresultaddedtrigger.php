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
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\ResultAddedTrigger;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPTasksResultAddedTrigger extends BaseTrigger
{
	private const PARAM_TITLE = 'Title';
	private const PARAM_ONLY_FIRST_RESULT = 'OnlyFirstResult';
	private const RETURN_PARAM_RESULT_TEXT = 'ResultText';
	private const RETURN_PARAM_AUTHOR = 'Author';
	private const RETURN_PARAM_EVENT_DATE_TIME = 'EventDateTime';
	private const RETURN_PARAM_RETURN_DOCUMENT = 'ReturnDocument';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			self::PARAM_TITLE => '',
			self::PARAM_ONLY_FIRST_RESULT => 'N',

			//return
			self::RETURN_PARAM_RESULT_TEXT => null,
			self::RETURN_PARAM_AUTHOR => null,
			self::RETURN_PARAM_EVENT_DATE_TIME => null,
			self::RETURN_PARAM_RETURN_DOCUMENT => null,
		];

		$this->setPropertiesTypes([
			self::PARAM_TITLE => [
				'Type' => FieldType::STRING,
			],
			self::RETURN_PARAM_RESULT_TEXT => [
				'Type' => FieldType::TEXT,
			],
			self::RETURN_PARAM_AUTHOR => [
				'Type' => FieldType::USER,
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
		if (!class_exists(ResultAddedTrigger::class))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$eventData = $this->getEventData();

		// A result made of files alone carries no text, and that is a valid event.
		$this->{self::RETURN_PARAM_RESULT_TEXT} = (string)($eventData[ResultAddedTrigger::FIELD_RESULT_TEXT] ?? '');

		$authorId = (int)($eventData[ResultAddedTrigger::FIELD_AUTHOR_ID] ?? 0);
		// A field of the USER type reads a user as a string, not as a number.
		$this->{self::RETURN_PARAM_AUTHOR} = $authorId > 0 ? 'user_' . $authorId : null;

		$this->{self::RETURN_PARAM_EVENT_DATE_TIME} = self::createDateTimeValue(
			$eventData[ResultAddedTrigger::FIELD_EVENT_DATE_TIME] ?? null,
		);

		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = $this->resolveEventTaskDocumentId();

		return CBPActivityExecutionStatus::Closed;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			self::PARAM_ONLY_FIRST_RESULT => [
				'Name' => Loc::getMessage('TASKS_RESULT_ADDED_TRIGGER_PROPERTY_ONLY_FIRST_RESULT') ?? '',
				'FieldName' => self::PARAM_ONLY_FIRST_RESULT,
				'Type' => FieldType::BOOL,
				'Multiple' => false,
				'Required' => false,
				'Default' => 'N',
				'AllowSelection' => false,
			],
		];
	}

	/**
	 * The apply rules are checked for every matching template, so the first-result flag comes with the event
	 * instead of being queried here.
	 */
	public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		if (!\CBPHelper::getBool($this->getRawProperty(self::PARAM_ONLY_FIRST_RESULT)))
		{
			return Result::createOk();
		}

		if (!class_exists(ResultAddedTrigger::class))
		{
			return Result::createError(new Error('the tasks result event dictionary is not available'));
		}

		$isFirstResult = $parameters->get(ResultAddedTrigger::FIELD_IS_FIRST_RESULT);
		if (!is_scalar($isFirstResult) || (string)$isFirstResult !== 'Y')
		{
			return Result::createError(
				new Error(Loc::getMessage('TASKS_RESULT_ADDED_TRIGGER_PROPERTY_ONLY_FIRST_RESULT_INCORRECT') ?? ''),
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
		$this->{self::RETURN_PARAM_RESULT_TEXT} = null;
		$this->{self::RETURN_PARAM_AUTHOR} = null;
		$this->{self::RETURN_PARAM_EVENT_DATE_TIME} = null;
		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = null;
	}

	/** The event carries no task id: the document of the process names it, and its id is kept as a string. */
	private function resolveEventTaskDocumentId(): ?array
	{
		$taskId = (int)($this->getDocumentId()[2] ?? 0);

		return $taskId > 0 ? Task::resolveDocumentId($taskId) : null;
	}

	private static function createDateTimeValue(mixed $value): ?DateTime
	{
		// CBPHelper reads every datetime a dispatcher may send, including the offset a DateTime constructor drops.
		$timestamp = \CBPHelper::makeTimestamp($value);

		return $timestamp > 0 ? DateTime::createFromTimestamp($timestamp) : null;
	}
}
