<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Integration\Bizproc\Document\Task;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\ChangedTrigger;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

if (!CBPRuntime::getRuntime()->includeActivityFile('FieldChangedTrigger'))
{
	return;
}

class CBPTasksChangedTrigger extends CBPFieldChangedTrigger
{
	public const PARAM_REACTION_MODE = 'ReactionMode';
	public const MODE_FIELDS = 'fields';
	public const MODE_ANY = 'any';

	private const PARAM_DOCUMENT = 'Document';
	private const PARAM_FIELDS = 'Fields';
	private const EVENT_FIELD_INITIATOR_USER_ID = 'initiatorUserId';
	private const RETURN_PARAM_INITIATOR = 'Initiator';
	private const RETURN_PARAM_EVENT_DATE_TIME = 'EventDateTime';
	private const RETURN_PARAM_CHANGED_FIELDS = 'ChangedFields';
	private const RETURN_PARAM_RETURN_DOCUMENT = 'ReturnDocument';

	/** The property the ADDITIONAL_RESULT marker of the description points at. */
	private const RETURN_MAP = 'Return';

	/**
	 * The task fields the node watches: saved templates keep the codes, so an entry may be added but never
	 * renamed. Labels come from the task document, so the node declares no phrase of its own.
	 */
	private const TRACKED_FIELDS = [
		'TITLE',
		'DESCRIPTION',
		'IS_IMPORTANT',
		'STATUS',
		'RESPONSIBLE_ID',
		'ACCOMPLICES',
		'AUDITORS',
		'DEADLINE',
		'START_DATE_PLAN',
		'END_DATE_PLAN',
		'TIME_ESTIMATE',
		'GROUP_ID',
		'PARENT_ID',
		'MARK',
		'TAGS',
		'ALLOW_CHANGE_DEADLINE',
		'ALLOW_TIME_TRACKING',
		'TASK_CONTROL',
		'ADD_IN_REPORT',
	];

	public function __construct($name)
	{
		parent::__construct($name);

		// One document type serves every task, so the document picker of the base has nothing to offer.
		unset($this->arProperties[self::PARAM_DOCUMENT]);

		$this->arProperties[self::PARAM_REACTION_MODE] = self::MODE_FIELDS;

		//return
		$this->arProperties[self::RETURN_PARAM_INITIATOR] = null;
		$this->arProperties[self::RETURN_PARAM_EVENT_DATE_TIME] = null;
		$this->arProperties[self::RETURN_PARAM_CHANGED_FIELDS] = null;
		$this->arProperties[self::RETURN_PARAM_RETURN_DOCUMENT] = null;

		$this->setPropertiesTypes([
			self::RETURN_PARAM_INITIATOR => [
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
		if (!class_exists(ChangedTrigger::class))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$eventData = $this->getEventData();
		$trackedFields = static::getTrackedFields('');

		$initiatorId = (int)($eventData[self::EVENT_FIELD_INITIATOR_USER_ID] ?? 0);
		// A field of the USER type reads a user as a string, not as a number.
		$this->{self::RETURN_PARAM_INITIATOR} = $initiatorId > 0 ? 'user_' . $initiatorId : null;

		$this->{self::RETURN_PARAM_EVENT_DATE_TIME} = self::createDateTimeValue(
			$eventData[ChangedTrigger::FIELD_EVENT_DATE_TIME] ?? null,
		);

		// The selection filters the start of the scenario, not the data the event carries.
		$this->{self::RETURN_PARAM_CHANGED_FIELDS} = self::normalizeFieldNames(
			$eventData[self::PARAM_FIELDS] ?? null,
			array_keys($trackedFields),
		);

		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = $this->resolveEventTaskDocumentId();

		// The runtime type carries the whole set, so an expression may address any code the event brought.
		$this->setPropertiesTypes([
			self::RETURN_PARAM_CHANGED_FIELDS => self::buildChangedFieldsType($trackedFields),
		]);

		return CBPActivityExecutionStatus::Closed;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$map = parent::getPropertiesMap($documentType, $context);
		unset($map[self::PARAM_DOCUMENT]);

		// Required drives the client validation only; for triggers the obligation lives in validateProperties().
		$map[self::PARAM_FIELDS]['Name'] = Loc::getMessage('TASKS_CHANGED_TRIGGER_PROPERTY_FIELDS') ?? '';
		$map[self::PARAM_FIELDS]['Required'] =
			self::readReactionModeFromContext($context) !== self::MODE_ANY
		;

		// The key order drives the row order of the form, so the mode selector goes above the field block.
		return [self::PARAM_REACTION_MODE => self::buildReactionModeProperty()] + $map;
	}

	/**
	 * The base makes Fields mandatory unconditionally and asks for a Document this node has no property for,
	 * so its check is replaced: here Fields is only mandatory outside the any-change mode.
	 */
	public static function validateProperties($arTestProperties = [], ?CBPWorkflowTemplateUser $user = null)
	{
		$errors = [];

		$reactionMode = self::normalizeReactionMode($arTestProperties[self::PARAM_REACTION_MODE] ?? null);
		if (
			$reactionMode !== self::MODE_ANY
			&& \CBPHelper::isEmptyValue($arTestProperties[self::PARAM_FIELDS] ?? null)
		)
		{
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => self::PARAM_FIELDS,
				'message' => self::getEmptyFieldsMessage(),
			];
		}

		// parent:: would restore both replaced checks, and BaseTrigger declares no validateProperties() of its own.
		return array_merge($errors, \CBPActivity::validateProperties($arTestProperties, $user));
	}

	/** In the any-change mode no field is singled out, so there is nothing to filter by. */
	public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		if ($this->getReactionMode() === self::MODE_ANY)
		{
			return Result::createOk();
		}

		return parent::checkApplyRules($rules, $parameters);
	}

	protected static function getModuleId(): ?string
	{
		return 'tasks';
	}

	/** Left to the base the document would be resolved from the Document property this node does not have. */
	protected function getDocumentComplexType(): array
	{
		return Task::resolveDocumentType();
	}

	/**
	 * The document parameter of the base is unused: one document type serves every task.
	 *
	 * @return array<string, string>
	 */
	protected static function getTrackedFields(string $document): array
	{
		if (!Loader::includeModule('tasks'))
		{
			return [];
		}

		$documentFields = Task::getDocumentFields(Task::resolveDocumentType()[2]);

		$trackedFields = [];
		foreach (self::TRACKED_FIELDS as $fieldName)
		{
			$trackedFields[$fieldName] = (string)($documentFields[$fieldName]['Name'] ?? $fieldName);
		}

		return $trackedFields;
	}

	/** The composition of the returns is only known once the node is set up. */
	protected static function preparePropertiesDialogValues(
		array $documentType,
		array $properties,
		array $currentValues,
	): array
	{
		$properties = parent::preparePropertiesDialogValues($documentType, $properties, $currentValues);

		$reactionMode = self::normalizeReactionMode($properties[self::PARAM_REACTION_MODE] ?? null);
		$properties[self::PARAM_REACTION_MODE] = $reactionMode;
		$properties[self::RETURN_MAP] = [
			self::RETURN_PARAM_CHANGED_FIELDS => self::buildChangedFieldsType(
				self::resolveChangedFieldsOptions($reactionMode, $properties[self::PARAM_FIELDS] ?? null),
			),
		];

		return $properties;
	}

	protected function reInitialize(): void
	{
		parent::reInitialize();

		// BaseTrigger has no setProperty(): the returns are assigned directly, and so they are cleared.
		$this->{self::RETURN_PARAM_INITIATOR} = null;
		$this->{self::RETURN_PARAM_EVENT_DATE_TIME} = null;
		$this->{self::RETURN_PARAM_CHANGED_FIELDS} = null;
		$this->{self::RETURN_PARAM_RETURN_DOCUMENT} = null;
	}

	/** The event carries no task id: the document of the process names it, and its id is kept as a string. */
	private function resolveEventTaskDocumentId(): ?array
	{
		$taskId = (int)($this->getDocumentId()[2] ?? 0);

		return $taskId > 0 ? Task::resolveDocumentId($taskId) : null;
	}

	private function getReactionMode(): string
	{
		return self::normalizeReactionMode($this->getRawProperty(self::PARAM_REACTION_MODE));
	}

	private static function buildReactionModeProperty(): array
	{
		return [
			'Name' => Loc::getMessage('TASKS_CHANGED_TRIGGER_PROPERTY_REACTION_MODE') ?? '',
			'FieldName' => self::PARAM_REACTION_MODE,
			'Type' => FieldType::SELECT,
			'Options' => [
				self::MODE_FIELDS => Loc::getMessage('TASKS_CHANGED_TRIGGER_PROPERTY_REACTION_MODE_FIELDS') ?? '',
				self::MODE_ANY => Loc::getMessage('TASKS_CHANGED_TRIGGER_PROPERTY_REACTION_MODE_ANY') ?? '',
			],
			'Multiple' => false,
			'Required' => true,
			'Default' => self::MODE_FIELDS,
			// a single select renders an own empty option unless this is set, and picking it resets the mode
			'Settings' => ['ShowEmptyValue' => false],
			'AllowSelection' => false,
		];
	}

	private static function buildChangedFieldsType(array $options): array
	{
		return [
			'Name' => Loc::getMessage('TASKS_CHANGED_TRIGGER_RETURN_FIELD_CHANGED_FIELDS') ?? '',
			'Type' => FieldType::SELECT,
			'Options' => $options,
			'Multiple' => true,
		];
	}

	/**
	 * The any-change mode narrows nothing: an expression still needs names for every code the node publishes.
	 *
	 * @return array<string, string>
	 */
	private static function resolveChangedFieldsOptions(string $reactionMode, mixed $fields): array
	{
		$trackedFields = static::getTrackedFields('');
		if ($reactionMode === self::MODE_ANY)
		{
			return $trackedFields;
		}

		return array_intersect_key(
			$trackedFields,
			array_flip(self::normalizeFieldNames($fields, array_keys($trackedFields))),
		);
	}

	/**
	 * @param list<string> $allowedNames
	 *
	 * @return list<string>
	 */
	private static function normalizeFieldNames(mixed $value, array $allowedNames): array
	{
		$names = [];
		foreach (\CBPHelper::flatten($value) as $name)
		{
			if (is_scalar($name) && in_array((string)$name, $allowedNames, true))
			{
				$names[] = (string)$name;
			}
		}

		return array_values(array_unique($names));
	}

	/**
	 * The context is nested when the form is built (CBPActivity::createConfigurator) and flat on save
	 * (BaseTrigger::applyPropertiesDialogValues).
	 */
	private static function readReactionModeFromContext(array $context): string
	{
		return self::normalizeReactionMode(
			$context['Properties'][self::PARAM_REACTION_MODE] ?? $context[self::PARAM_REACTION_MODE] ?? null,
		);
	}

	private static function normalizeReactionMode(mixed $mode): string
	{
		return in_array($mode, [self::MODE_FIELDS, self::MODE_ANY], true) ? $mode : self::MODE_FIELDS;
	}

	private static function getEmptyFieldsMessage(): string
	{
		return Loc::getMessage('TASKS_CHANGED_TRIGGER_PROPERTY_FIELDS_EMPTY') ?? '';
	}

	private static function createDateTimeValue(mixed $value): ?DateTime
	{
		// CBPHelper reads every datetime a dispatcher may send, including the offset a DateTime constructor drops.
		$timestamp = \CBPHelper::makeTimestamp($value);

		return $timestamp > 0 ? DateTime::createFromTimestamp($timestamp) : null;
	}
}
