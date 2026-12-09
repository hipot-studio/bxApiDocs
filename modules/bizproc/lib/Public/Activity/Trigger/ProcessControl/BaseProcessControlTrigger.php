<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl;

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Access\AccessController;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Result;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;

/**
 * The base of the process control trigger nodes. It owns the condition «Шаблоны», the check of the source
 * against it, the common fields of the run and their test values; a node adds its own condition, its own
 * check and its own fields.
 *
 * The fields come from the data of the event the foundation dispatches
 * ({@see \Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService}): plain values, ids and
 * timestamps, turned into the values of the field types here. A node of an event without a run declares none of
 * the fields of the run ({@see self::hasRunFields()}).
 */
abstract class BaseProcessControlTrigger extends BaseTrigger
{
	public const ERROR_OUT_OF_SCOPE = 'process_control_out_of_scope';
	public const REFUSAL_START_NOT_CLAIMED = 'start_not_claimed';

	private const WORKFLOW_URL_TEMPLATE = '/company/personal/bizproc/%s/';

	private const SCOPES = [
		ProcessControlTrigger::SCOPE_THIS,
		ProcessControlTrigger::SCOPE_LIST,
		ProcessControlTrigger::SCOPE_ANY,
	];

	private const COMMON_FIELD_TYPES = [
		ProcessControlTrigger::FIELD_WORKFLOW_ID => FieldType::STRING,
		ProcessControlTrigger::FIELD_WORKFLOW_URL => FieldType::STRING,
		ProcessControlTrigger::FIELD_WORKFLOW_STATUS => FieldType::INT,
		ProcessControlTrigger::FIELD_WORKFLOW_STATUS_NAME => FieldType::STRING,
		ProcessControlTrigger::FIELD_TEMPLATE_ID => FieldType::INT,
		ProcessControlTrigger::FIELD_TEMPLATE_NAME => FieldType::STRING,
		ProcessControlTrigger::FIELD_DOCUMENT_ID => FieldType::STRING,
		ProcessControlTrigger::FIELD_DOCUMENT_TYPE => FieldType::STRING,
		ProcessControlTrigger::FIELD_STARTED_BY => FieldType::USER,
		ProcessControlTrigger::FIELD_STARTED_AT => FieldType::DATETIME,
		ProcessControlTrigger::FIELD_EVENT_AT => FieldType::DATETIME,
	];

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			ProcessControlTrigger::PROPERTY_TEMPLATE_SCOPE => ProcessControlTrigger::SCOPE_THIS,
			ProcessControlTrigger::PROPERTY_TEMPLATE_IDS => [],
		];
		foreach (self::getCommonFieldTypes(static::hasRunFields()) as $fieldName => $type)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => ['Type' => $type]]);
		}
	}

	/**
	 * The kind of event of the foundation the node reacts to.
	 */
	abstract public static function getEventKind(): ProcessControlEventKind;

	final public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessControlTrigger::PROPERTY_TEMPLATE_SCOPE => [
				'Name' => (string)Loc::getMessage('BPPCT_TEMPLATE_SCOPE'),
				'FieldName' => ProcessControlTrigger::PROPERTY_TEMPLATE_SCOPE,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => [
					ProcessControlTrigger::SCOPE_THIS => (string)Loc::getMessage('BPPCT_TEMPLATE_SCOPE_THIS'),
					ProcessControlTrigger::SCOPE_LIST => (string)Loc::getMessage('BPPCT_TEMPLATE_SCOPE_LIST'),
					ProcessControlTrigger::SCOPE_ANY => (string)Loc::getMessage('BPPCT_TEMPLATE_SCOPE_ANY'),
				],
				'Default' => ProcessControlTrigger::SCOPE_THIS,
			],
			ProcessControlTrigger::PROPERTY_TEMPLATE_IDS => [
				'Name' => (string)Loc::getMessage('BPPCT_TEMPLATE_IDS'),
				'FieldName' => ProcessControlTrigger::PROPERTY_TEMPLATE_IDS,
				'Type' => FieldType::ENTITYSELECTOR,
				'Required' => false,
				'Multiple' => true,
				'AllowSelection' => false,
				'Settings' => [
					'entity' => [
						'id' => 'bizproc-template',
						'options' => ['editableNodesOnly' => true],
					],
				],
			],
			...static::getOwnPropertiesMap($documentType, $context),
		];
	}

	/**
	 * The condition «Шаблоны» is checked against the one who saves the node: a template he may not edit and
	 * «любой шаблон» of anyone but an administrator are errors, a template deleted since is skipped.
	 */
	final public static function validateProperties(
		$arTestProperties = [],
		?\CBPWorkflowTemplateUser $user = null,
	): array
	{
		$properties = is_array($arTestProperties) ? $arTestProperties : [];
		$errors = self::validateTemplateScope($properties, $user);

		return array_merge($errors, static::validateOwnProperties($properties, $user));
	}

	/**
	 * The source of the event is checked against the condition «Шаблоны» once more at the start, then the
	 * own conditions of the node are.
	 */
	final public function checkApplyRules(array $rules, TriggerParameters $parameters): Result
	{
		$sourceTemplateId = (int)$parameters->get(ProcessControlTrigger::FIELD_TEMPLATE_ID);
		if (!$this->isSourceInScope($sourceTemplateId))
		{
			return Result::createError(new Error('the source template is out of the scope', self::ERROR_OUT_OF_SCOPE));
		}

		return $this->checkOwnApplyRules($parameters);
	}

	final public function execute(): int
	{
		$eventData = $this->getEventData();
		$this->applyCommonEventData($eventData);
		$this->applyOwnEventData($eventData);

		return \CBPActivityExecutionStatus::Closed;
	}

	/**
	 * A test run publishes the test values of the fields, the run and the template being the test run itself
	 * and its template.
	 */
	public function executeWithPayload(ExecutionPayload $payload)
	{
		$testRun = $this->getTestRunContext();
		if ($testRun === null || !$testRun->isStartNode($this))
		{
			return parent::executeWithPayload($payload);
		}

		$values = self::withoutHiddenRunFields(array_merge($testRun->values, $this->getTestRunOwnRunValues()));
		$types = self::withoutHiddenRunFields($testRun->types);
		$this->setProperties($values);
		$this->setPropertiesTypes($types);

		return $this->completeWithoutExecution($payload, $values, $types);
	}

	final public static function getTestRunResolvedReturnNames(): array
	{
		return [
			...ProcessControlTrigger::getCommonFieldNames(static::hasRunFields()),
			...array_keys(static::getOwnTestRunValues()),
		];
	}

	final public static function resolveTestRunReturnValues(array $complexDocumentId, int $userId): array
	{
		$now = new DateTime();

		$common = [
			ProcessControlTrigger::FIELD_WORKFLOW_ID => '',
			ProcessControlTrigger::FIELD_WORKFLOW_URL => '',
			ProcessControlTrigger::FIELD_WORKFLOW_STATUS => \CBPWorkflowStatus::Running,
			ProcessControlTrigger::FIELD_WORKFLOW_STATUS_NAME => self::getStatusName(\CBPWorkflowStatus::Running),
			ProcessControlTrigger::FIELD_TEMPLATE_ID => 0,
			ProcessControlTrigger::FIELD_TEMPLATE_NAME => '',
			ProcessControlTrigger::FIELD_DOCUMENT_ID => (string)($complexDocumentId[2] ?? ''),
			ProcessControlTrigger::FIELD_DOCUMENT_TYPE => self::resolveTestRunDocumentType($complexDocumentId),
			ProcessControlTrigger::FIELD_STARTED_BY => $userId > 0 ? 'user_' . $userId : null,
			ProcessControlTrigger::FIELD_STARTED_AT => $now,
			ProcessControlTrigger::FIELD_EVENT_AT => clone $now,
		];

		return [
			...self::withoutHiddenRunFields($common),
			...static::getOwnTestRunValues(),
		];
	}

	/**
	 * The common fields of every node, for the RETURN of the description.
	 *
	 * @param bool $withRunFields false leaves out the fields of the run
	 *     ({@see ProcessControlTrigger::getRunFieldNames()})
	 * @return array<string, array{Name: string, Type: string}>
	 */
	final public static function getCommonReturn(bool $withRunFields = true): array
	{
		$names = [
			ProcessControlTrigger::FIELD_WORKFLOW_ID => Loc::getMessage('BPPCT_FIELD_WORKFLOW_ID'),
			ProcessControlTrigger::FIELD_WORKFLOW_URL => Loc::getMessage('BPPCT_FIELD_WORKFLOW_URL'),
			ProcessControlTrigger::FIELD_WORKFLOW_STATUS => Loc::getMessage('BPPCT_FIELD_WORKFLOW_STATUS'),
			ProcessControlTrigger::FIELD_WORKFLOW_STATUS_NAME => Loc::getMessage('BPPCT_FIELD_WORKFLOW_STATUS_NAME'),
			ProcessControlTrigger::FIELD_TEMPLATE_ID => Loc::getMessage('BPPCT_FIELD_TEMPLATE_ID'),
			ProcessControlTrigger::FIELD_TEMPLATE_NAME => Loc::getMessage('BPPCT_FIELD_TEMPLATE_NAME'),
			ProcessControlTrigger::FIELD_DOCUMENT_ID => Loc::getMessage('BPPCT_FIELD_DOCUMENT_ID'),
			ProcessControlTrigger::FIELD_DOCUMENT_TYPE => Loc::getMessage('BPPCT_FIELD_DOCUMENT_TYPE'),
			ProcessControlTrigger::FIELD_STARTED_BY => Loc::getMessage('BPPCT_FIELD_STARTED_BY'),
			ProcessControlTrigger::FIELD_STARTED_AT => Loc::getMessage('BPPCT_FIELD_STARTED_AT'),
			ProcessControlTrigger::FIELD_EVENT_AT => Loc::getMessage('BPPCT_FIELD_EVENT_AT'),
		];

		$return = [];
		foreach (self::getCommonFieldTypes($withRunFields) as $fieldName => $type)
		{
			$return[$fieldName] = [
				'Name' => (string)$names[$fieldName],
				'Type' => $type,
			];
		}

		return $return;
	}

	/**
	 * The prefilter of the foundation: whether the event may concern the node with these properties at all,
	 * asked before the exclusions, the marker and the rights are checked. False drops the node silently, so a
	 * node answers false only where its own rules ({@see self::checkOwnApplyRules()}) would refuse too.
	 *
	 * @param array $properties the properties of the published node
	 *     ({@see \Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription::$properties})
	 */
	public static function matchesEvent(array $properties, ProcessControlEvent $event): bool
	{
		return true;
	}

	/**
	 * Whether the event of the node has a run. A node without one returns false here, and neither the node nor its
	 * description ({@see ProcessControlTriggerDescription::apply()}) declares the fields of the run.
	 */
	public static function hasRunFields(): bool
	{
		return true;
	}

	/**
	 * The claim of the starts of an event, asked by the foundation once per class of node and event, after the
	 * rights and before anything is started, with the handlers whose nodes of the class are admitted. Every
	 * admitted node of the class of a refused handler is refused with the code the hook answers for the handler,
	 * an empty one being {@see self::getClaimRefusal()}, so one class may refuse with different codes. A handler
	 * not asked about is ignored; a failing hook refuses nobody.
	 *
	 * @param list<int> $handlerTemplateIds the admitted handlers, each once
	 * @return array<int, string> the codes of the refusals by the refused handlers; none by default
	 */
	public static function claimStarts(ProcessControlEvent $event, array $handlerTemplateIds): array
	{
		return [];
	}

	/**
	 * The starts of an event put off till later, asked by the foundation once per class of node and event, after
	 * the claim ({@see self::claimStarts()}), with the handlers whose nodes of the class are claimed. A deferred
	 * handler is not started now: its start is scheduled for the moment answered and, at that moment, checked
	 * once more - the handler is there and switched on, its publisher still has the right - and then started with
	 * the fields of the event. A handler not asked about, a moment that is no positive integer, and a failing hook
	 * defer nothing: those handlers are started at once.
	 *
	 * @param list<int> $handlerTemplateIds the claimed handlers, each once
	 * @return array<int, int> the moments of the starts, Unix time, by the deferred handlers; none by default
	 */
	public static function deferStarts(ProcessControlEvent $event, array $handlerTemplateIds): array
	{
		return [];
	}

	/**
	 * The code of the refusal of a handler {@see self::claimStarts()} refuses without a code of its own.
	 */
	public static function getClaimRefusal(): string
	{
		return self::REFUSAL_START_NOT_CLAIMED;
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [];
	}

	protected static function validateOwnProperties(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		return [];
	}

	protected function checkOwnApplyRules(TriggerParameters $parameters): Result
	{
		return Result::createOk();
	}

	protected function applyOwnEventData(array $eventData): void
	{
	}

	/**
	 * Test values of the own fields of the node.
	 *
	 * @return array<string, mixed>
	 */
	protected static function getOwnTestRunValues(): array
	{
		return [];
	}

	/**
	 * The link and the name of the status are built here and not carried by the event: the host and the
	 * language are the ones of the hit the handler runs in.
	 */
	private function applyCommonEventData(array $eventData): void
	{
		$status = (int)($eventData[ProcessControlTrigger::FIELD_WORKFLOW_STATUS] ?? 0);
		$startedBy = (int)($eventData[ProcessControlTrigger::FIELD_STARTED_BY] ?? 0);

		$workflowId = (string)($eventData[ProcessControlTrigger::FIELD_WORKFLOW_ID] ?? '');

		$values = [
			ProcessControlTrigger::FIELD_WORKFLOW_ID => $workflowId,
			ProcessControlTrigger::FIELD_WORKFLOW_URL => self::buildWorkflowUrl($workflowId),
			ProcessControlTrigger::FIELD_WORKFLOW_STATUS => $status,
			ProcessControlTrigger::FIELD_WORKFLOW_STATUS_NAME => self::getStatusName($status),
			ProcessControlTrigger::FIELD_TEMPLATE_ID
				=> (int)($eventData[ProcessControlTrigger::FIELD_TEMPLATE_ID] ?? 0),
			ProcessControlTrigger::FIELD_TEMPLATE_NAME
				=> (string)($eventData[ProcessControlTrigger::FIELD_TEMPLATE_NAME] ?? ''),
			ProcessControlTrigger::FIELD_DOCUMENT_ID
				=> (string)($eventData[ProcessControlTrigger::FIELD_DOCUMENT_ID] ?? ''),
			ProcessControlTrigger::FIELD_DOCUMENT_TYPE
				=> (string)($eventData[ProcessControlTrigger::FIELD_DOCUMENT_TYPE] ?? ''),
			ProcessControlTrigger::FIELD_STARTED_BY => $startedBy > 0 ? 'user_' . $startedBy : null,
			ProcessControlTrigger::FIELD_STARTED_AT
				=> self::toDateTime($eventData[ProcessControlTrigger::FIELD_STARTED_AT] ?? null),
			ProcessControlTrigger::FIELD_EVENT_AT
				=> self::toDateTime($eventData[ProcessControlTrigger::FIELD_EVENT_AT] ?? null),
		];

		foreach (self::withoutHiddenRunFields($values) as $fieldName => $value)
		{
			$this->arProperties[$fieldName] = $value;
		}
	}

	/**
	 * @return array<string, string> the types by the names of the common fields
	 */
	private static function getCommonFieldTypes(bool $withRunFields): array
	{
		return array_intersect_key(
			self::COMMON_FIELD_TYPES,
			array_flip(ProcessControlTrigger::getCommonFieldNames($withRunFields)),
		);
	}

	/**
	 * @param array<string, mixed> $values by the names of the fields
	 * @return array<string, mixed>
	 */
	private static function withoutHiddenRunFields(array $values): array
	{
		return static::hasRunFields()
			? $values
			: array_diff_key($values, array_flip(ProcessControlTrigger::getRunFieldNames()))
		;
	}

	private function isSourceInScope(int $sourceTemplateId): bool
	{
		if ($sourceTemplateId <= 0)
		{
			return false;
		}

		[$scope, $templateIds] = ProcessControlTrigger::readTemplateScope($this->arProperties);

		return match ($scope)
		{
			ProcessControlTrigger::SCOPE_ANY => true,
			ProcessControlTrigger::SCOPE_LIST => in_array($sourceTemplateId, $templateIds, true),
			default => $sourceTemplateId === $this->getOwnTemplateId(),
		};
	}

	/**
	 * At the check of the rules the node stands alone, bound only to the stub workflow of the handler.
	 */
	private function getOwnTemplateId(): int
	{
		return (int)$this->getWorkflowTemplateId() ?: (int)$this->workflow?->getTemplateId();
	}

	private static function validateTemplateScope(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		[$scope, $templateIds] = ProcessControlTrigger::readTemplateScope($properties);
		$userId = (int)$user?->getId();

		if (!in_array($scope, self::SCOPES, true))
		{
			return [
				self::makeError(
					ProcessControlTrigger::PROPERTY_TEMPLATE_SCOPE,
					'process_control_scope_unknown',
					Loc::getMessage('BPPCT_ERROR_SCOPE_UNKNOWN'),
				),
			];
		}

		if ($scope === ProcessControlTrigger::SCOPE_ANY)
		{
			return $userId > 0 && AccessController::getInstance($userId)->isAdmin()
				? []
				: [
					self::makeError(
						ProcessControlTrigger::PROPERTY_TEMPLATE_SCOPE,
						'process_control_any_scope_denied',
						Loc::getMessage('BPPCT_ERROR_ANY_SCOPE_DENIED'),
					),
				];
		}

		if ($scope === ProcessControlTrigger::SCOPE_THIS)
		{
			return [];
		}

		if ($templateIds === [])
		{
			return [
				self::makeError(
					ProcessControlTrigger::PROPERTY_TEMPLATE_IDS,
					'process_control_templates_empty',
					Loc::getMessage('BPPCT_ERROR_TEMPLATES_EMPTY'),
				),
			];
		}

		$accessService = new TemplateAccessService();
		$errors = [];
		foreach (self::findExistingTemplates($templateIds) as $templateId => $template)
		{
			if ($userId <= 0 || !$accessService->canEdit($templateId, $userId))
			{
				// the name is told only to a user who sees the template among the processes he starts anyway:
				// the start right of a template of another editor (a robot, a CRM process) does not show its name
				$message =
					$template['isNodes'] && $userId > 0 && $accessService->canManualStart($templateId, $userId)
						? Loc::getMessage(
							'BPPCT_ERROR_TEMPLATE_ACCESS_DENIED',
							['#TEMPLATE_NAME#' => $template['name'], '#TEMPLATE_ID#' => $templateId],
						)
						: Loc::getMessage('BPPCT_ERROR_TEMPLATE_ACCESS_DENIED_BY_ID', ['#TEMPLATE_ID#' => $templateId])
				;
				$errors[] = self::makeError(
					ProcessControlTrigger::PROPERTY_TEMPLATE_IDS,
					'process_control_template_access_denied',
					$message,
				);
			}
		}

		return $errors;
	}

	/**
	 * @param list<int> $templateIds
	 * @return array<int, array{name: string, isNodes: bool}> the existing ones by id, in the order of the input
	 */
	private static function findExistingTemplates(array $templateIds): array
	{
		$rows = WorkflowTemplateTable::query()
			->setSelect(['ID', 'NAME', 'TYPE'])
			->whereIn('ID', $templateIds)
			->exec()
		;

		$found = [];
		while ($row = $rows->fetch())
		{
			$found[(int)$row['ID']] = [
				'name' => (string)$row['NAME'],
				'isNodes' => $row['TYPE'] === WorkflowTemplateType::Nodes->value,
			];
		}

		$existing = [];
		foreach ($templateIds as $templateId)
		{
			if (isset($found[$templateId]))
			{
				$existing[$templateId] = $found[$templateId];
			}
		}

		return $existing;
	}

	private static function makeError(string $parameter, string $code, ?string $message): array
	{
		return [
			'code' => $code,
			'parameter' => $parameter,
			'message' => (string)$message,
		];
	}

	/**
	 * The run of a test is the test run itself, the template is its template.
	 */
	private function getTestRunOwnRunValues(): array
	{
		$workflowId = (string)$this->getWorkflowInstanceId();
		$templateId = $this->getOwnTemplateId();

		$values = [
			ProcessControlTrigger::FIELD_WORKFLOW_ID => $workflowId,
			ProcessControlTrigger::FIELD_WORKFLOW_URL => self::buildWorkflowUrl($workflowId),
			ProcessControlTrigger::FIELD_TEMPLATE_ID => $templateId,
		];

		$template = $templateId > 0
			? WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['NAME']])->fetch()
			: null;
		$values[ProcessControlTrigger::FIELD_TEMPLATE_NAME]
			= (string)($template['NAME'] ?? '')
			?: (string)Loc::getMessage('BPPCT_TEST_TEMPLATE_NAME');

		return $values;
	}

	private static function resolveTestRunDocumentType(array $complexDocumentId): string
	{
		try
		{
			$documentType = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentType($complexDocumentId);
		}
		catch (\Throwable)
		{
			$documentType = null;
		}

		return (string)($documentType[2] ?? Workflow::getComplexType()[2]);
	}

	private static function buildWorkflowUrl(string $workflowId): string
	{
		if ($workflowId === '')
		{
			return '';
		}

		return UrlManager::getInstance()->getHostUrl() . sprintf(self::WORKFLOW_URL_TEMPLATE, $workflowId);
	}

	private static function getStatusName(int $status): string
	{
		return (string)match ($status)
		{
			\CBPWorkflowStatus::Created => Loc::getMessage('BPPCT_STATUS_CREATED'),
			\CBPWorkflowStatus::Running => Loc::getMessage('BPPCT_STATUS_RUNNING'),
			\CBPWorkflowStatus::Completed => Loc::getMessage('BPPCT_STATUS_COMPLETED'),
			\CBPWorkflowStatus::Suspended => Loc::getMessage('BPPCT_STATUS_SUSPENDED'),
			\CBPWorkflowStatus::Terminated => Loc::getMessage('BPPCT_STATUS_TERMINATED'),
			default => '',
		};
	}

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
