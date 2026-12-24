<?php

use Bitrix\Bizproc\Activity\Dto\ContentBlock;
use Bitrix\Bizproc\Activity\Dto\ContentBlockContext;
use Bitrix\Bizproc\Activity\Mixins\ErrorHandling;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\BaseType\Value\IterableValue;
use Bitrix\Bizproc\BaseType\Value\IterableValueCursor;
use Bitrix\Bizproc\BaseType\Value\UserIterator;
use Bitrix\Bizproc\BaseType\Value\UserIteratorCursor;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\AutoRejectAction;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\Button;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ButtonCollection;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ButtonDecision;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ButtonStyle;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ChainPlan;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\CompletionEvaluator;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\CompletionRule;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\Configuration;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\Deadline;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\DefaultButtons;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\FieldsMode;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\OverdueAction;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\OverdueActionType;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ReassignAction;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ReminderPlan;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ReminderSchedule;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ResponseField;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ResponseFieldCollection;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ResponseFieldDependency;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ResponseFieldOption;
use Bitrix\Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider;
use Bitrix\Bizproc\Internal\Service\TestRun\ActivityDecisionApplicator;
use Bitrix\Bizproc\Internal\Service\TestRun\TaskEventHandlers;
use Bitrix\Bizproc\Public\Activity\Interface\ActivityContentBlockProviderInterface;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPTaskNode extends CBPActivity implements
	IBPConfigurableActivity,
	ActivityContentBlockProviderInterface,
	IBPEventActivity,
	IBPActivityExternalEventListener
{
	use ErrorHandling;

	public const ACTIVITY = 'TaskNode';

	/** Prefix of the form controls, so a response field never collides with a field of the task form. */
	public const CONTROLS_PREFIX = 'bptn_';

	/** The one control every answer button posts; its value is the id of the pressed button. */
	public const CONTROL_BUTTON = 'bptn_button';

	/**
	 * Reminders of the task are published as an event of the module: bizproc has no way to send the
	 * notification of an existing task once more, and the delivery to the executor is a matter of the
	 * integration that shows the task (Q-3). Handler arguments: task id, list of user ids, workflow id.
	 */
	public const EVENT_REMINDER = 'OnTaskNodeReminder';

	/**
	 * The name every point of the reminder plan was subscribed under while the node kept a subscription per
	 * point ({@see self::cancelFormerPlanTimers()}).
	 */
	private const REMINDER_EVENT_SUFFIX = '_reminder';

	/** Q-2: the task is handed over once, and the second overdue finishes it. */
	private const MAX_REASSIGN_CYCLES = 1;

	private const PARAM_TASK_NAME = 'TaskName';
	private const PARAM_TASK_DESCRIPTION = 'TaskDescription';
	private const PARAM_USERS = 'Users';
	private const PARAM_COMPLETION_RULE = 'CompletionRule';
	private const PARAM_BUTTONS = 'Buttons';
	private const PARAM_FIELDS_MODE = 'FieldsMode';
	private const PARAM_RESPONSE_FIELDS = 'ResponseFields';
	private const PARAM_DELEGATION_TYPE = 'DelegationType';
	private const PARAM_DEADLINE_ENABLED = 'DeadlineEnabled';
	private const PARAM_DEADLINE = 'Deadline';
	private const PARAM_OVERDUE_ACTION = 'OverdueAction';
	private const PARAM_REMINDERS = 'Reminders';

	/**
	 * Name of a form control, not of a property of the template: the recipients of the overdue action are
	 * edited by the standard control of the executors and are merged into PARAM_OVERDUE_ACTION on save.
	 */
	private const FORM_FIELD_OVERDUE_USERS = 'OverdueActionUsers';

	/**
	 * What the executor form is built from (DTO-01). Kept in the task and not read from the template on
	 * purpose: the task is the contract with the executor and must not change under an open form when the
	 * template is edited.
	 */
	private const TASK_PARAM_BUTTONS = 'Buttons';
	private const TASK_PARAM_RESPONSE_FIELDS = 'ResponseFields';
	private const TASK_PARAM_COMPLETION_RULE = 'CompletionRule';

	private const RETURN_SELECTED_BUTTON_ID = 'SelectedButtonId';
	private const RETURN_SELECTED_BUTTON_TITLE = 'SelectedButtonTitle';
	private const RETURN_IS_TIMEOUT = 'IsTimeout';

	/**
	 * C-NOEXEC: the node left by its outcome of "no executors" without an answer of an executor on the step -
	 * nobody to ask, or the step could not be opened. The same button pressed by an executor keeps it off.
	 */
	private const RETURN_NO_EXECUTORS = 'NoExecutors';

	/** Which step of the chain the node ended on, and how many steps it walked; zeroes for an empty chain. */
	private const RETURN_CHAIN_STEP_INDEX = 'ChainStepIndex';
	private const RETURN_CHAIN_STEP_COUNT = 'ChainStepCount';

	/**
	 * The value of a response field becomes a return property of its own (DTO-01). The prefix keeps that
	 * namespace apart from the configuration: a field id is chosen by the author of the template, and
	 * without the prefix a field named `Users` would overwrite the executors of the node at runtime.
	 */
	private const RETURN_RESPONSE_FIELD_PREFIX = 'Response_';

	/**
	 * The property the ADDITIONAL_RESULT marker of the description points at: the returns of the response
	 * fields are only known once the node is set up, so the declared RETURN of the description carries the
	 * three fixed results and this map carries one entry per configured field.
	 */
	public const RETURN_RESPONSE_FIELDS_MAP = 'ResponseFieldsReturn';

	/**
	 * Types a response field may carry. The declaration of a field goes to the document service as it is,
	 * so this list is what keeps the author inside the types the executor form is able to render. A field
	 * of the list type carries the options of the list in DTO-01 and is refused without them.
	 */
	private const RESPONSE_FIELD_TYPES = [
		FieldType::STRING,
		FieldType::TEXT,
		FieldType::INT,
		FieldType::DOUBLE,
		FieldType::BOOL,
		FieldType::DATE,
		FieldType::DATETIME,
		FieldType::USER,
		FieldType::SELECT,
	];

	private const ERROR_CODE_EMPTY_CONFIGURATION = 'emptyConfiguration';
	private const ERROR_CODE_REQUIRED = 'required';
	private const ERROR_CODE_INVALID_VALUE = 'invalidValue';
	private const ERROR_CODE_LIMIT_EXCEEDED = 'limitExceeded';
	private const ERROR_CODE_DUPLICATE = 'duplicate';

	/**
	 * The results of a selection node the executors may be taken from, by the description of that node: a
	 * return of the type `user_iterator` is a chain, and a return marked `UserSourceKind = flat` is one list
	 * of employees. Either of them is the whole value of `Users` or none of it: an empty selection and a
	 * failed one must mean "no executors" and not the other values of the field (ADR §3).
	 */
	private const USER_SOURCE_ACTIVITY = 'GetUserNode';
	private const USER_SOURCE_KIND_KEY = 'UserSourceKind';
	private const USER_SOURCE_FLAT = 'flat';
	private const USER_SOURCE_CHAIN = 'chain';

	/** @var array<string, string>|null the marked results by their names, read once per request */
	private static ?array $userSourceReturns = null;

	/** The property the panel keeps the rules of the node in, and the outcome of "no executors" in them. */
	private const PARAM_RULES = 'Rules';
	private const OUTCOME_NO_EXECUTORS = '@noExecutors';

	private int $taskId = 0;

	/**
	 * The executors of the task by the id their answer arrives under, which is `ORIGINAL_USER_ID` of the
	 * row and not the person holding it ({@see self::executorIds()}).
	 *
	 * @var list<int>
	 */
	private array $taskUsers = [];

	/**
	 * The configuration the task was created with, in the wire shape of the properties
	 * ({@see Configuration::toArray()}). The document goes on living while the task is open, and the
	 * properties of the node are resolved against it anew on every read, so a field the task was named
	 * after and that somebody cleared since would leave the task unanswerable. Plain arrays and not an
	 * entity: the state travels inside the serialized workflow instance.
	 *
	 * Empty for a process started before this was kept - such a task falls back to reading the properties.
	 */
	private array $taskConfiguration = [];

	/**
	 * The answers accepted so far, as `userId => ['button' => string, 'values' => array]`. Plain arrays and
	 * not entities: the state travels inside the serialized workflow instance and must survive a portal that
	 * was updated while the task was open - an answer of an older form carries the values it always did.
	 *
	 * The values are kept for the first answer by a button alone: it is the one that wins for the button, and
	 * the whole tree of the activities is rewritten on every step of the process while the task is open.
	 *
	 * @var array<int, array{button: string, values?: array}>
	 */
	private array $answers = [];

	private bool $isInEventActivityMode = false;

	/** Status the task is closed with, or false while it is still running. */
	private int|false $taskStatus = false;

	/** The one subscription of the node that is alive: the timer it is waiting for right now. */
	private int $timerSubscriptionId = 0;

	/**
	 * The deadline of the task as a moment in time. A deadline set by a duration is counted once, when the
	 * task is created, so the node has to keep it: every point of the reminder plan is counted back from it
	 * and there is nothing else to count from later.
	 */
	private ?int $deadlineAt = null;

	/**
	 * What the living subscription was taken for. A moment before the deadline is a point of the reminder
	 * plan, the deadline itself is the deadline - this is the whole of how the node tells its timers apart
	 * ({@see self::onTimer()}), and it holds no matter when the agent really managed to fire.
	 */
	private ?int $nextTimerAt = null;

	/**
	 * Subscriptions of a process serialized while the node kept one per point of the plan. Nothing writes
	 * into it any more, it is only emptied ({@see self::cancelFormerPlanTimers()}).
	 *
	 * @var array<string, int>|list<int>
	 */
	private array $reminderSubscriptionIds = [];

	/** Q-2: how many times the task was handed over to other executors by the deadline. */
	private int $reassignCount = 0;

	/**
	 * The chain the executors name: the value is one object for the whole instance of the process, so the
	 * steps it gave this node are the steps every other holder of it reads ({@see IterableValue::cursor()}).
	 * Null for a node whose executors are not a chain.
	 */
	private ?UserIterator $chain = null;

	/**
	 * The steps this node walked, one task each: the executors the tasks were given, in the order of the
	 * walk ({@see self::takeNextChainStep()}).
	 *
	 * @var list<list<int>>
	 */
	private array $chainSteps = [];

	/** The step the open task belongs to, counted from zero. */
	private int $chainStepIndex = 0;

	/**
	 * The walk of the node over the chain value of the process itself, not over a copy: the steps it takes are
	 * kept by that value. A step this node skipped moves it on as well, so it runs ahead of the steps walked:
	 * the cursor is of the chain, the steps walked are of the node. Null for a node whose executors are not
	 * a chain.
	 */
	private ?UserIteratorCursor $chainCursor = null;

	/**
	 * The node has nobody to ask and is over without a task: its outcome is "no executors" and the rules
	 * choose the exit of it, the way they do after an answer ({@see self::closeWithoutExecutors()}).
	 */
	private bool $isClosedWithoutTask = false;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = self::defaultProperties();

		$this->setPropertiesTypes([
			self::RETURN_SELECTED_BUTTON_ID => ['Type' => FieldType::STRING],
			self::RETURN_SELECTED_BUTTON_TITLE => ['Type' => FieldType::STRING],
			self::RETURN_IS_TIMEOUT => ['Type' => FieldType::BOOL],
			self::RETURN_NO_EXECUTORS => ['Type' => FieldType::BOOL],
			self::RETURN_CHAIN_STEP_INDEX => ['Type' => FieldType::INT],
			self::RETURN_CHAIN_STEP_COUNT => ['Type' => FieldType::INT],
		]);
	}

	/**
	 * Configuration properties (DTO-01) plus the return properties known in advance. The one declaration
	 * of the set: the runtime reads the configuration by the very same keys ({@see self::readConfiguration()}).
	 */
	private static function defaultProperties(): array
	{
		return [
			'Title' => '',
			self::PARAM_TASK_NAME => '',
			self::PARAM_TASK_DESCRIPTION => '',
			self::PARAM_USERS => [],
			self::PARAM_COMPLETION_RULE => CompletionRule::Any->value,
			self::PARAM_BUTTONS => DefaultButtons::toArray(),
			self::PARAM_FIELDS_MODE => FieldsMode::None->value,
			self::PARAM_RESPONSE_FIELDS => null,
			self::PARAM_DELEGATION_TYPE => CBPTaskDelegationType::Subordinate,
			self::PARAM_DEADLINE_ENABLED => false,
			self::PARAM_DEADLINE => null,
			self::PARAM_OVERDUE_ACTION => null,
			self::PARAM_REMINDERS => null,
			self::RETURN_SELECTED_BUTTON_ID => '',
			self::RETURN_SELECTED_BUTTON_TITLE => '',
			self::RETURN_IS_TIMEOUT => false,
			self::RETURN_NO_EXECUTORS => false,
			self::RETURN_CHAIN_STEP_INDEX => 0,
			self::RETURN_CHAIN_STEP_COUNT => 0,
			self::RETURN_RESPONSE_FIELDS_MAP => [],
		];
	}

	/**
	 * @return list<string>
	 */
	private static function configurationPropertyIds(): array
	{
		return [
			self::PARAM_TASK_NAME,
			self::PARAM_TASK_DESCRIPTION,
			self::PARAM_USERS,
			self::PARAM_COMPLETION_RULE,
			self::PARAM_BUTTONS,
			self::PARAM_FIELDS_MODE,
			self::PARAM_RESPONSE_FIELDS,
			self::PARAM_DELEGATION_TYPE,
			self::PARAM_DEADLINE_ENABLED,
			self::PARAM_DEADLINE,
			self::PARAM_OVERDUE_ACTION,
			self::PARAM_REMINDERS,
		];
	}

	protected function reInitialize()
	{
		parent::reInitialize();

		$this->answers = [];
		$this->taskConfiguration = [];
		$this->timerSubscriptionId = 0;
		$this->deadlineAt = null;
		$this->nextTimerAt = null;
		$this->reminderSubscriptionIds = [];
		$this->reassignCount = 0;
		$this->chain = null;
		$this->chainSteps = [];
		$this->chainStepIndex = 0;
		$this->chainCursor = null;
		$this->isClosedWithoutTask = false;
		$this->{self::RETURN_SELECTED_BUTTON_ID} = '';
		$this->{self::RETURN_SELECTED_BUTTON_TITLE} = '';
		$this->{self::RETURN_IS_TIMEOUT} = false;
		$this->{self::RETURN_NO_EXECUTORS} = false;
		$this->{self::RETURN_CHAIN_STEP_INDEX} = 0;
		$this->{self::RETURN_CHAIN_STEP_COUNT} = 0;

		foreach (array_keys($this->arProperties) as $propertyId)
		{
			if (str_starts_with((string)$propertyId, self::RETURN_RESPONSE_FIELD_PREFIX))
			{
				unset($this->arProperties[$propertyId]);
			}
		}
	}

	public function execute()
	{
		if ($this->isInEventActivityMode)
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$this->subscribe($this);
		$this->isInEventActivityMode = false;

		if ($this->taskId > 0)
		{
			return CBPActivityExecutionStatus::Executing;
		}

		// no task and nobody to ask is the outcome of "no executors": the node is over and the rules choose
		// its exit. No task for any other reason - the configuration did not parse, the task service refused
		// the task - is a fault: the rules must not run on an outcome nobody had
		if ($this->isClosedWithoutTask)
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$this->faultWithoutOutcome();

		return CBPActivityExecutionStatus::Executing;
	}

	public function subscribe(IBPActivityExternalEventListener $eventHandler): void
	{
		$this->isInEventActivityMode = true;
		// the exit of the node is chosen by its rules once its own logic is over, exactly as a complex node
		// chooses it ({@see self::onDeadEndReached()}); a rule that chose none ends the branch
		$this->outputPortId = -1;

		$chain = null;
		$config = $this->readConfiguration($chain);
		if ($config === null)
		{
			return;
		}

		if ($config->isChain)
		{
			$this->chain = $chain;
			$this->chainSteps = [];
			$this->chainStepIndex = 0;
			$this->chainCursor = $chain?->cursor();
			if ($chain !== null)
			{
				$this->writeToTrackingService(
					Loc::getMessage('BIZPROC_TASK_NODE_TRACK_CHAIN_STARTED', ['#LIMIT#' => $this->chainLimit()])
				);
			}

			// the first step is computed now and not when the selection ran: who is absent is read today
			$executors = $this->takeNextChainStep();
		}
		else
		{
			// the list is resolved before the task: nobody to ask is an outcome of its own, and not a task
			// the service is asked to create for nobody
			$executors = CBPHelper::extractUsers($config->users, $this->getRootActivity()->getDocumentId(), false);
		}

		if (empty($executors))
		{
			$this->closeWithoutExecutors($config);

			return;
		}

		if (!$this->startStep($config, 0, $executors))
		{
			return;
		}

		$this->workflow->addEventHandler($this->name, $eventHandler);
	}

	public function unsubscribe(IBPActivityExternalEventListener $eventHandler): void
	{
		$this->cancelTimers();

		if ($this->taskId > 0)
		{
			/** @var CBPTaskService $taskService */
			$taskService = $this->workflow->getService('TaskService');

			if ($this->taskStatus === false)
			{
				$taskService->deleteTask($this->taskId);
			}
			else
			{
				// the update closes the user rows still waiting: one outcome of the task for everybody
				$taskService::update($this->taskId, ['STATUS' => $this->taskStatus]);
			}
		}

		$this->workflow->removeEventHandler($this->name, $eventHandler);

		$this->taskId = 0;
		$this->taskUsers = [];
		$this->taskConfiguration = [];
		$this->taskStatus = false;
	}

	/**
	 * The next step of the chain for this node, taken by {@see IterableValueCursor::next()} of the cursor over
	 * the value of the process ({@see IterableValue::cursor()}): a step is computed when the node asks for it,
	 * and the value keeps it, so whoever reads the chain later sees the step this node was given. An employee
	 * this node has already asked is not asked again, and a step left with nobody after that is skipped. The
	 * node walks no more steps than the bound of the chain.
	 *
	 * @return list<int>|null the executors of the step, null when the chain has no step left for the node
	 */
	private function takeNextChainStep(): ?array
	{
		if ($this->chain === null)
		{
			return null;
		}

		$asked = [];
		foreach ($this->chainSteps as $step)
		{
			$asked += array_fill_keys($step, true);
		}

		while (count($this->chainSteps) < $this->chainLimit())
		{
			$step = $this->chainCursor?->next();
			if ($step === null)
			{
				return null;
			}

			$stepNumber = count($this->chainSteps) + 1;
			if ($step->fromReserve)
			{
				$this->writeToTrackingService(
					Loc::getMessage('BIZPROC_TASK_NODE_TRACK_CHAIN_STEP_RESERVE', ['#STEP#' => $stepNumber])
				);
			}
			if ($step->filteredOut > 0)
			{
				$this->writeToTrackingService(
					Loc::getMessage(
						'BIZPROC_TASK_NODE_TRACK_CHAIN_STEP_FILTERED',
						['#STEP#' => $stepNumber, '#COUNT#' => $step->filteredOut],
					)
				);
			}

			$executors = [];
			foreach ($step->userIds as $userId)
			{
				$userId = (int)$userId;
				if ($userId > 0 && !isset($asked[$userId]))
				{
					$executors[$userId] = $userId;
				}
			}

			if ($executors === [])
			{
				$this->writeToTrackingService(Loc::getMessage('BIZPROC_TASK_NODE_TRACK_CHAIN_STEP_REPEATED'));

				continue;
			}

			$executors = array_values($executors);
			$droppedCount = count($executors) - ChainPlan::MAX_STEP_USERS;
			if ($droppedCount > 0)
			{
				$this->writeToTrackingService(
					Loc::getMessage(
						'BIZPROC_TASK_NODE_TRACK_CHAIN_STEP_USERS_DROPPED',
						[
							'#STEP#' => $stepNumber,
							'#LIMIT#' => ChainPlan::MAX_STEP_USERS,
							'#DROPPED#' => $droppedCount,
						],
					)
				);
				$executors = array_slice($executors, 0, ChainPlan::MAX_STEP_USERS);
			}

			$this->chainSteps[] = $executors;

			return $executors;
		}

		return null;
	}

	/**
	 * How many steps the node walks: the bound of the chain itself when its rules name one, and never more
	 * than the ceiling of the node - every step is a task of its own ({@see ChainPlan::MAX_STEPS}).
	 */
	private function chainLimit(): int
	{
		$maxSteps = (int)($this->chain?->rules()['maxSteps'] ?? 0);

		return $maxSteps > 0 ? min($maxSteps, ChainPlan::MAX_STEPS) : ChainPlan::MAX_STEPS;
	}

	/**
	 * The chain the resolved executors are: one value of the type `user_iterator` and nothing else. A list
	 * of employees, whatever node it came from, is no chain.
	 */
	private static function chainOf(mixed $users): ?UserIterator
	{
		if ($users instanceof UserIterator)
		{
			return $users;
		}

		if (is_array($users) && count($users) === 1)
		{
			$value = reset($users);

			return $value instanceof UserIterator ? $value : null;
		}

		return null;
	}

	/**
	 * Opens a step: its own task for its own executors, its own deadline counted from this very moment and
	 * its own tally of the answers. A node whose executors are not a chain is the one step that is the whole
	 * node. A step the task service refused is a fault of the node, in any mode and on any step: the journal
	 * gets the error, and the rules do not run ({@see self::faultWithoutOutcome()}).
	 *
	 * @param list<int> $executors executors of the step, already resolved
	 */
	private function startStep(Configuration $config, int $index, array $executors): bool
	{
		$this->chainStepIndex = $index;
		$this->answers = [];
		$this->reassignCount = 0;

		$deadlineAt = self::resolveDeadline($config);
		if (!$this->createTask($config, $deadlineAt, $executors))
		{
			$this->trackError(Loc::getMessage('BIZPROC_TASK_NODE_ERROR_TASK_NOT_CREATED'));

			return false;
		}

		$this->taskConfiguration = $config->toArray();
		$this->planTimers($deadlineAt, $config->reminders);
		$this->trackStepStartedOverdue($deadlineAt);

		return true;
	}

	/**
	 * A date is the limit of the whole chain, so a step that begins after it is overdue from its first
	 * moment: its timer is planned in the past and the journal says so without waiting for that timer.
	 */
	private function trackStepStartedOverdue(?int $deadlineAt): void
	{
		if ($this->chainSteps === [] || $deadlineAt === null || $deadlineAt > time())
		{
			return;
		}

		$this->writeToTrackingService(
			Loc::getMessage('BIZPROC_TASK_NODE_TRACK_CHAIN_STEP_OVERDUE', ['#STEP#' => $this->chainStepIndex + 1])
		);
	}

	/**
	 * Nobody to ask: the executors of the node or the steps of its chain named nobody at all - a selection
	 * before the node found nobody or failed. The node creates no task, its outcome is "no executors"
	 * without a button, and its rules choose the exit of that outcome; the counters of the chain stay zeroes
	 * and tell the reader exactly that.
	 */
	private function closeWithoutExecutors(Configuration $config): void
	{
		$this->writeToTrackingService(Loc::getMessage('BIZPROC_TASK_NODE_TRACK_CHAIN_EMPTY'));
		$this->writeReturnProperties($config, null, [], false, noExecutors: true);
		$this->isClosedWithoutTask = true;
	}

	/**
	 * The node ends without an outcome: the configuration did not parse - the executors are a value of the
	 * document in the general case - or the task service refused the task of the node or of a step of its
	 * chain. Such a node ends as a fault, its rules do not run and the engine leads the process by no port
	 * of it at all ({@see \Bitrix\Bizproc\Public\Activity\Mixins\ChildFlowTraversal::onEvent()}).
	 *
	 * The fault itself is finished by the engine, from the queue: it is what cancels the node, journals the
	 * incident and closes the node with the result of a fault ({@see \CBPWorkflow::faultActivity()}).
	 */
	private function faultWithoutOutcome(): void
	{
		$message = (string)Loc::getMessage('BIZPROC_TASK_NODE_ERROR_NO_OUTCOME');

		$this->trackError($message);
		$this->workflow->faultActivity($this, new Exception($message));
	}

	/**
	 * The exit of the node: the rules run after the logic of the node is over, and the rule whose output
	 * matched the outcome leaves the node by that output, exactly as a complex node does
	 * ({@see \Bitrix\Bizproc\Public\Activity\BaseComplexActivity::onDeadEndReached()}). A rule that reached
	 * its end without an output leaves the port as it is, so a node no rule chose an exit for ends the branch.
	 */
	protected function onDeadEndReached(CBPActivity $lastActivity): array
	{
		$outputNames = $this->getRawProperty(UnifiedPanelDescriptorProvider::OUTPUT_NAMES_PROPERTY);
		$nameWithPort = static::createOutputName($lastActivity->getName(), $lastActivity->getOutputPortId());
		if (is_array($outputNames) && isset($outputNames[$nameWithPort]))
		{
			$this->outputPortId = (int)$outputNames[$nameWithPort];
		}

		return [];
	}

	/**
	 * The timers of the task, as one subscription at a time. The node takes the nearest point of the
	 * reminder plan and, when that one fires, the next one, until only the deadline is left - so it never
	 * has to be told which timer came: it remembers what it subscribed to ({@see self::onTimer()}).
	 *
	 * Reminders are counted back from the deadline, so a task without one has none of them even when the
	 * plan is configured, and neither has one nobody delivers ({@see self::hasReminderSubscribers()}).
	 */
	private function planTimers(?int $deadlineAt, ?ReminderPlan $reminders): void
	{
		$this->deadlineAt = $deadlineAt;
		$this->nextTimerAt = null;

		if ($deadlineAt === null)
		{
			return;
		}

		$this->subscribeOnNextTimer($reminders);
	}

	/**
	 * The next link of the chain, taken from inside the agent that has just fired. That agent leaves
	 * `b_agent` only after its body returns and both subscriptions carry the same name, so the one that
	 * fired has to be dropped first - otherwise `CAgent::AddAgent()` refuses the name that is still taken
	 * and the chain ends short of the deadline.
	 */
	private function rescheduleTimer(): void
	{
		if ($this->deadlineAt === null)
		{
			return;
		}

		$this->dropTimerSubscription();
		$this->subscribeOnNextTimer($this->configurationOfTask()?->reminders);
	}

	private function subscribeOnNextTimer(?ReminderPlan $reminders): void
	{
		$timerAt = $this->nextTimerMoment($reminders);

		$this->timerSubscriptionId = (int)$this->getSchedulerService()->subscribeOnTime(
			$this->workflow->getInstanceId(),
			$this->name,
			$timerAt,
		);
		$this->nextTimerAt = $timerAt;
	}

	/**
	 * The nearest point of the plan still ahead of the timer that was just served, or the deadline when
	 * there is none left. A process that woke up late is already past several points of its plan, and they
	 * collapse into the single one it is standing on.
	 */
	private function nextTimerMoment(?ReminderPlan $reminders): int
	{
		$deadlineAt = (int)$this->deadlineAt;

		if (!$this->hasReminderSubscribers())
		{
			return $deadlineAt;
		}

		$servedUntil = max(time(), (int)$this->nextTimerAt);

		return ReminderSchedule::timestamps($reminders, $deadlineAt, $servedUntil)[0] ?? $deadlineAt;
	}

	private function cancelTimers(): void
	{
		$this->dropTimerSubscription();
		$this->deadlineAt = null;
		$this->nextTimerAt = null;

		$this->cancelFormerPlanTimers();
	}

	private function dropTimerSubscription(): void
	{
		if ($this->timerSubscriptionId > 0)
		{
			// an agent that already fired removed itself, and dropping its id once more changes nothing
			$this->getSchedulerService()->unSubscribeOnTime($this->timerSubscriptionId);
			$this->timerSubscriptionId = 0;
		}
	}

	/**
	 * A process serialized while the node kept a subscription per point of the plan: as a map by the event
	 * name of the point, or - earlier still - as a plain list under the single name of the whole plan. Such
	 * a process finishes its task without leaving those agents and those listeners behind.
	 */
	private function cancelFormerPlanTimers(): void
	{
		if ($this->reminderSubscriptionIds === [])
		{
			return;
		}

		$schedulerService = $this->getSchedulerService();
		foreach ($this->reminderSubscriptionIds as $eventName => $subscriptionId)
		{
			$schedulerService->unSubscribeOnTime($subscriptionId);
			$this->workflow->removeEventHandler(
				is_int($eventName) ? $this->sharedReminderEventName() : $eventName,
				$this,
			);
		}
		$this->reminderSubscriptionIds = [];
	}

	private function getSchedulerService(): CBPSchedulerService
	{
		/** @var CBPSchedulerService $schedulerService */
		$schedulerService = $this->workflow->getService('SchedulerService');

		return $schedulerService;
	}

	/**
	 * Is there anybody to deliver a reminder to the executor ({@see self::EVENT_REMINDER})? Asked of the
	 * handlers of the event and not of a setting, so the planning starts by itself once an integration
	 * subscribes - and stays off while the event goes nowhere.
	 */
	private function hasReminderSubscribers(): bool
	{
		return TaskEventHandlers::ofActivity(self::EVENT_REMINDER, $this) !== [];
	}

	/**
	 * The name the whole plan was subscribed under before every point of it got one of its own: a process
	 * serialized back then keeps its ids as a plain list and its listener under this very name.
	 */
	private function sharedReminderEventName(): string
	{
		return $this->name . self::REMINDER_EVENT_SUFFIX;
	}

	/**
	 * The deadline as a moment in time. A duration counts from the creation of the task; a date arrives
	 * resolved from the template and can be anything the author wrote there, so an unreadable one means no
	 * deadline at all instead of a task that expires at once.
	 */
	private static function resolveDeadline(Configuration $config): ?int
	{
		return $config->deadlineEnabled ? self::resolveDeadlineMoment($config->deadline) : null;
	}

	private static function resolveDeadlineMoment(?Deadline $deadline): ?int
	{
		if ($deadline === null)
		{
			return null;
		}

		if ($deadline->duration !== null)
		{
			return time() + $deadline->duration->toSeconds();
		}

		$timestamp = (int)MakeTimeStamp((string)$deadline->date);

		return $timestamp > 0 ? $timestamp : null;
	}

	/** The deadline as the task itself keeps it: the list of tasks and the counters read this very field. */
	private static function overdueDate(?int $deadlineAt): ?DateTime
	{
		return $deadlineAt === null ? null : DateTime::createFromTimestamp($deadlineAt);
	}

	public function cancel()
	{
		if (!$this->isInEventActivityMode && $this->taskId > 0)
		{
			$this->unsubscribe($this);
		}

		return CBPActivityExecutionStatus::Closed;
	}

	/**
	 * The runtime reads the configuration through the same single point the settings panel does, so a node
	 * that cannot be saved cannot be executed either. Property values arrive resolved, with the bizproc
	 * expressions of the template already calculated.
	 *
	 * @param UserIterator|null $chain the chain the executors resolved to, if they did
	 */
	private function readConfiguration(?UserIterator &$chain = null): ?Configuration
	{
		$properties = [];
		foreach (self::configurationPropertyIds() as $propertyId)
		{
			$properties[$propertyId] = $this->{$propertyId};
		}

		// the executors are validated as the template names them when they resolved to a chain or to nobody:
		// the chain is recognized by the type of its value, whatever named it, and the result of an empty or
		// failed selection is nobody - the outcome of "no executors" (ADR §3), not a node nobody configured
		$templateUsers = $this->getRawProperty(self::PARAM_USERS);
		$resolvedUsers = $properties[self::PARAM_USERS];
		$chain = self::chainOf($resolvedUsers);
		$isResolvedToNobody = $chain === null && !self::holdsValue($resolvedUsers) && self::holdsValue($templateUsers);
		if ($chain !== null || $isResolvedToNobody)
		{
			$properties[self::PARAM_USERS] = $templateUsers;
		}

		$config = $this->parseConfiguration($properties);
		if ($config === null || ($chain === null && !$isResolvedToNobody))
		{
			return $config;
		}

		// the executors of a chain are the chain itself: the users of the template are kept for the task to be
		// read again by, and nobody is nobody
		return new Configuration(...array_replace(
			get_object_vars($config),
			$chain !== null ? ['isChain' => true] : ['users' => []],
		));
	}

	/** Is there anything at all in the value: a non-blank string or number, at any depth of the arrays. */
	private static function holdsValue(mixed $value): bool
	{
		if (is_array($value))
		{
			foreach ($value as $item)
			{
				if (self::holdsValue($item))
				{
					return true;
				}
			}

			return false;
		}

		return (is_string($value) && trim($value) !== '') || is_int($value) || is_float($value);
	}

	/**
	 * The configuration every event of an existing task is answered by: the one the task was created with
	 * and not the one the template resolves to now. The properties of the node are read against the
	 * document anew on every read, so a task named after a field that was cleared since would go on being
	 * created, shown and answered in the form while the node itself refused every answer and every timer.
	 *
	 * A task of a process started before the configuration was kept has none: it is read as it always was.
	 */
	private function configurationOfTask(): ?Configuration
	{
		return $this->taskConfiguration === []
			? $this->readConfiguration()
			: $this->parseConfiguration($this->taskConfiguration)
		;
	}

	private function parseConfiguration(array $properties): ?Configuration
	{
		$isSubstituted = ActivityDecisionApplicator::isSubstitution($this);
		if ($isSubstituted)
		{
			$properties[self::PARAM_DELEGATION_TYPE] = CBPTaskDelegationType::None;
		}
		$errors = [];
		$config = self::validateAndParseConfig($properties, $errors);
		if ($config !== null && $isSubstituted)
		{
			$config = new Configuration(...array_replace(
				get_object_vars($config),
				['delegationType' => CBPTaskDelegationType::ExactlyNone],
			));
		}
		if ($config === null)
		{
			$this->trackError(
				implode(" \n", array_map(static fn(Error $error) => $error->getMessage(), $errors))
			);
		}

		return $config;
	}

	/**
	 * @param list<int> $executors executors of the task, already resolved: of the step of the chain, or of the
	 *                             whole node
	 */
	private function createTask(Configuration $config, ?int $deadlineAt, array $executors): bool
	{
		$documentId = $this->getRootActivity()->getDocumentId();
		$documentService = CBPRuntime::getRuntime()->getDocumentService();

		$users = $executors;
		if (!$users)
		{
			$this->trackError(Loc::getMessage('BIZPROC_TASK_NODE_ERROR_NO_EXECUTORS'));

			return false;
		}

		/** @var CBPTaskService $taskService */
		$taskService = $this->workflow->getService('TaskService');
		$this->taskId = (int)$taskService->createTask([
			'USERS' => $users,
			'WORKFLOW_ID' => $this->getWorkflowInstanceId(),
			'ACTIVITY' => self::ACTIVITY,
			'ACTIVITY_NAME' => $this->name,
			'OVERDUE_DATE' => self::overdueDate($deadlineAt),
			'NAME' => $config->taskName,
			'DESCRIPTION' => $config->taskDescription,
			'PARAMETERS' => $this->buildTaskParameters($config, $documentId, $documentService),
			'IS_INLINE' => self::isAnsweredInline($config) ? 'Y' : 'N',
			'DELEGATION_TYPE' => $config->delegationType,
			'DOCUMENT_NAME' => $documentService->getDocumentName($documentId),
		]);
		$this->taskUsers = array_map('intval', $users);

		// a task that was refused is no task at all: the journal of a step that never opened is written by
		// the outcome of an unwalked chain, and of a node that never started - by the fault of that node
		if ($this->taskId <= 0)
		{
			return false;
		}

		$this->writeToTrackingService($this->taskCreatedNote($config));

		return true;
	}

	/**
	 * An answer with no fields to fill is given right from the list of tasks, whatever the buttons are: the
	 * list posts the button it was given, and a status alone names the one button of its colour (C-ANSWER).
	 */
	private static function isAnsweredInline(Configuration $config): bool
	{
		return $config->fieldsMode === FieldsMode::None;
	}

	/**
	 * The journal line of a task that has just been created: a step of the chain says which one of how many
	 * it is, an ordinary task names its executors and nothing else.
	 */
	private function taskCreatedNote(Configuration $config): string
	{
		$mentions = '{=user:user_' . implode('}, {=user:user_', $this->taskUsers) . '}';

		if ($this->chainSteps === [])
		{
			return (string)Loc::getMessage('BIZPROC_TASK_NODE_TRACK_TASK_CREATED', ['#USERS#' => $mentions]);
		}

		return (string)Loc::getMessage(
			'BIZPROC_TASK_NODE_TRACK_CHAIN_STEP_STARTED',
			['#STEP#' => $this->chainStepIndex + 1, '#USERS#' => $mentions],
		);
	}

	private function buildTaskParameters(Configuration $config, $documentId, $documentService): array
	{
		$documentType = $this->getDocumentType();

		return [
			'DOCUMENT_ID' => $documentId,
			'DOCUMENT_TYPE' => $documentType,
			'DOCUMENT_URL' => $documentService->getDocumentAdminPage($documentId),
			self::TASK_PARAM_BUTTONS => array_map(
				static fn(Button $button) => $button->toArray(),
				$config->buttons->inDisplayOrder(),
			),
			self::TASK_PARAM_RESPONSE_FIELDS => $config->fieldsMode === FieldsMode::Custom
				? ($config->responseFields?->toArray() ?? [])
				: []
			,
			self::TASK_PARAM_COMPLETION_RULE => $config->completionRule->value,
		];
	}

	public function onExternalEvent($eventParameters = [])
	{
		if ($this->executionStatus === CBPActivityExecutionStatus::Closed || $this->taskId <= 0)
		{
			return;
		}

		// the timers of the task arrive as agent events of the scheduler, exactly as a legacy timeout does
		if (($eventParameters['SchedulerService'] ?? null) === 'OnAgent')
		{
			$this->onTimer();

			return;
		}

		$userId = (int)($eventParameters['USER_ID'] ?? 0);
		$realUserId = (int)($eventParameters['REAL_USER_ID'] ?? 0) ?: $userId;
		if ($userId <= 0 || !in_array($userId, $this->taskUsers, true))
		{
			return;
		}

		// one answer per executor: the repeated one neither wins nor changes the tally
		if (isset($this->answers[$realUserId]))
		{
			return;
		}

		$config = $this->configurationOfTask();
		if ($config === null)
		{
			return;
		}

		$buttonId = $eventParameters['BUTTON_ID'] ?? null;
		$button = is_string($buttonId) && $buttonId !== ''
			? $config->buttons->findById($buttonId)
			: null
		;
		if ($button === null && $buttonId === null)
		{
			// an event of a status alone names the one button of that meaning, and no button when there are
			// several of it: the answer cannot tell which of them was pressed
			$decision = self::decisionOfUserStatus((int)($eventParameters['USER_STATUS'] ?? -1));
			$button = $decision === null ? null : $config->buttons->findSingleByDecision($decision);
		}
		if ($button === null)
		{
			return;
		}

		$values = is_array($eventParameters['RESPONSE'] ?? null) ? $eventParameters['RESPONSE'] : [];

		// the form refuses such an answer before it becomes an event (PostTaskForm); an event that arrived
		// regardless answers nothing, and the status of the executor stays waiting
		if (self::findUnfilledRequiredFields($config->responseFields, $button, $values))
		{
			return;
		}

		if (!self::isValidResponseValues($config->responseFields, $values))
		{
			return;
		}

		/** @var CBPTaskService $taskService */
		$taskService = $this->workflow->getService('TaskService');
		$taskService->markCompleted($this->taskId, $realUserId, $button->decision()->userStatus());

		// the values of a button are decided by its first answer, so a later one by the same button is the button
		$this->answers[$realUserId] = $this->firstAnswerByButton($button->id) === null
			? ['button' => $button->id, 'values' => $values]
			: ['button' => $button->id]
		;
		$this->writeToTrackingService(
			Loc::getMessage(
				'BIZPROC_TASK_NODE_TRACK_ANSWER',
				[
					'#PERSON#' => '{=user:user_' . $realUserId . '}',
					'#BUTTON#' => $button->title,
				],
			),
			$realUserId
		);

		$evaluator = new CompletionEvaluator($config->completionRule, $config->buttons);
		$outcome = $evaluator->onAnswer(
			$this->answeredButtonIds(),
			$button->id,
			$evaluator->needsActiveCount() ? $this->countActiveExecutors() : 0,
		);

		$winner = $outcome->buttonId === null ? null : $config->buttons->findById($outcome->buttonId);
		if ($winner !== null)
		{
			$this->advanceOrClose($config, $winner);
		}
	}

	/**
	 * The deadline has come (P3.T1/P3.T2). The configured action decides what happens: the task is either
	 * handed over to other executors, or finished by the button the author chose as its overdue exit. The
	 * timer of a task that is already closed never gets here - the guards of onExternalEvent() hold the
	 * single outcome of the node (ERR-010).
	 */
	private function onDeadline(): void
	{
		$config = $this->configurationOfTask();
		if ($config === null)
		{
			return;
		}

		if (
			$config->overdueAction instanceof ReassignAction
			&& $this->reassignCount < self::MAX_REASSIGN_CYCLES
		)
		{
			$this->reassign($config, $config->overdueAction);

			return;
		}

		$this->autoReject($config);
	}

	/**
	 * The task is finished as if the overdue exit button had been pressed: the same outcome for the rules,
	 * the same return properties, and the status of the whole task is Timeout, which closes the rows of the
	 * executors that never answered (IsTimeout keeps the fact for the rules and the journal). In a chain the
	 * button goes on by its meaning, exactly as the answer of an executor would.
	 *
	 * A task that was already handed over has no exit button of its own for its second overdue (Q-2): the
	 * strongest button of the node is the one it leaves by.
	 */
	private function autoReject(Configuration $config): void
	{
		$button = $config->overdueAction instanceof AutoRejectAction
			? $config->buttons->findById($config->overdueAction->buttonId)
			: null
		;
		$button ??= $config->buttons->inDisplayOrder()[0] ?? null;

		if ($button === null)
		{
			$this->trackError(Loc::getMessage('BIZPROC_TASK_NODE_ERROR_OVERDUE_NO_BUTTON'));

			return;
		}

		$this->writeToTrackingService(
			Loc::getMessage('BIZPROC_TASK_NODE_TRACK_OVERDUE', ['#BUTTON#' => $button->title])
		);

		$this->advanceOrClose($config, $button, isTimeout: true);
	}

	/**
	 * The overdue task goes to other executors (P3.T2). The ones that already answered keep their rows and
	 * their answers, the ones that were still waiting are replaced, and the new deadline - when there is one
	 * - rebuilds both the timer of the deadline and the whole reminder plan (AC-037/AC-039).
	 */
	private function reassign(Configuration $config, ReassignAction $action): void
	{
		$users = array_map(
			'intval',
			CBPHelper::extractUsers($action->users, $this->getRootActivity()->getDocumentId(), false),
		);

		if (!$users)
		{
			// ERR-011: an unreachable recipient must not cost the task - it stays with the executors it has
			$this->trackError(Loc::getMessage('BIZPROC_TASK_NODE_ERROR_REASSIGN_NO_USERS'));

			return;
		}

		$deadlineAt = self::resolveDeadlineMoment($action->newDeadline);
		$executorIds = array_values(array_unique([...array_keys($this->answers), ...$users]));

		/** @var CBPTaskService $taskService */
		$taskService = $this->workflow->getService('TaskService');
		// the task service adds a row in status waiting for every new executor and removes the rows of the
		// ones that are gone, so the answers already accepted are kept by keeping their authors on the list
		$taskService::update($this->taskId, [
			'USERS' => $executorIds,
			'OVERDUE_DATE' => self::overdueDate($deadlineAt),
		]);

		// a recipient that already holds a delegated row keeps it together with the original id of the
		// executor it came from, and that id is the one his answer arrives under, so the list of the
		// executors is re-read from the task instead of being assumed to be the one just written
		$this->taskUsers = $this->executorIds();
		++$this->reassignCount;

		$this->cancelTimers();

		$this->writeToTrackingService(
			Loc::getMessage(
				'BIZPROC_TASK_NODE_TRACK_REASSIGNED',
				['#USERS#' => '{=user:user_' . implode('}, {=user:user_', $users) . '}'],
			)
		);

		// the executors that were still waiting are gone with the reassignment, so the answers already
		// accepted can decide the task without a new one: the rule is asked again over the composition the
		// task has now, and the count of it is the rows the update has just left (ALG-01)
		$outcome = (new CompletionEvaluator($config->completionRule, $config->buttons))
			->onCompositionChange($this->answeredButtonIds(), count($executorIds))
		;

		$winner = $outcome->buttonId === null ? null : $config->buttons->findById($outcome->buttonId);
		if ($winner !== null)
		{
			$this->advanceOrClose($config, $winner);

			return;
		}

		$this->planTimers($deadlineAt, $config->reminders);
	}

	/**
	 * Which timer of the node has come. The node holds one subscription at a time and knows what it took it
	 * for, so a timer set before the deadline is a point of the reminder plan however late or early its
	 * agent fired, and a repeat of a locked instance stays what it was subscribed as. A process serialized
	 * before the node kept its deadline has nothing written down: its timer is the deadline it was
	 * subscribed as, and the task finishes instead of waiting forever.
	 */
	private function onTimer(): void
	{
		if ($this->deadlineAt === null || $this->nextTimerAt === null || $this->nextTimerAt >= $this->deadlineAt)
		{
			$this->onDeadline();

			return;
		}

		$this->onReminder();
		$this->rescheduleTimer();
	}

	/**
	 * A point of the reminder plan has come (P3.T3). Only the executors that can still answer are reminded:
	 * the ones that already gave their answer have nothing left to do with the task.
	 */
	private function onReminder(): void
	{
		if ($this->executionStatus === CBPActivityExecutionStatus::Closed || $this->taskId <= 0)
		{
			return;
		}

		$recipients = $this->waitingExecutorIds();
		if ($recipients === [])
		{
			return;
		}

		foreach (TaskEventHandlers::ofActivity(self::EVENT_REMINDER, $this) as $event)
		{
			ExecuteModuleEventEx($event, [$this->taskId, $recipients, $this->getWorkflowInstanceId()]);
		}

		$this->writeToTrackingService(
			Loc::getMessage(
				'BIZPROC_TASK_NODE_TRACK_REMINDER',
				['#USERS#' => '{=user:user_' . implode('}, {=user:user_', $recipients) . '}'],
			)
		);
	}

	/**
	 * The step is over: the winning button becomes the return properties and the task is closed for
	 * everybody with the status of its meaning. Outside a chain the step is the whole node, so this is its
	 * single terminal transition; it is reached once - the answer of an executor whose row is no longer
	 * waiting never gets here ({@see \Bitrix\Bizproc\Api\Service\TaskService::doTask()}), and the workflow
	 * itself is serialized by its advisory lock.
	 */
	private function closeStep(Configuration $config, Button $winner, bool $isTimeout): void
	{
		$this->writeReturnProperties($config, $winner, $this->winningValues($winner->id), $isTimeout);
		$this->writeToTrackingService(
			Loc::getMessage('BIZPROC_TASK_NODE_TRACK_RESULT', ['#BUTTON#' => $winner->title])
		);

		// the overdue task closes as Timeout, and the rows of the executors that never answered close with it
		$this->taskStatus = $isTimeout ? CBPTaskStatus::Timeout : $winner->decision()->taskStatus();
		$this->unsubscribe($this);
	}

	/**
	 * What happens after the step is closed: a step of a chain closed by a button that says yes asks the chain
	 * for the step that follows, computed right now; any other answer, and a yes with no step left, ends the
	 * node, and its rules choose the exit by that button. A step that had to open and could not is a fault.
	 */
	private function advanceOrClose(Configuration $config, Button $winner, bool $isTimeout = false): void
	{
		$this->closeStep($config, $winner, $isTimeout);

		$executors = $winner->decision() === ButtonDecision::Yes ? $this->takeNextChainStep() : null;
		if ($executors !== null)
		{
			if (!$this->startStep($config, count($this->chainSteps) - 1, $executors))
			{
				$this->faultWithoutOutcome();

				return;
			}

			// the handler went away with the task of the closed step, and the new one needs its own
			$this->workflow->addEventHandler($this->name, $this);

			return;
		}

		$this->workflow->closeActivity($this);
	}

	private function writeReturnProperties(
		Configuration $config,
		?Button $button,
		array $values,
		bool $isTimeout,
		bool $noExecutors = false,
	): void
	{
		$this->{self::RETURN_SELECTED_BUTTON_ID} = $button?->id ?? '';
		$this->{self::RETURN_SELECTED_BUTTON_TITLE} = $button?->title ?? '';
		$this->{self::RETURN_IS_TIMEOUT} = $isTimeout;
		$this->{self::RETURN_NO_EXECUTORS} = $noExecutors;

		// the configuration a task was created with is read again from the users of the template, so a node
		// already walking a chain is told by the chain it holds
		if ($config->isChain || $this->chain !== null)
		{
			// the count is of the steps walked; a chain that gave nothing ended on no step at all, and its
			// counters say so with a pair of zeroes
			$stepCount = count($this->chainSteps);
			$this->{self::RETURN_CHAIN_STEP_INDEX} = $stepCount === 0 ? 0 : $this->chainStepIndex + 1;
			$this->{self::RETURN_CHAIN_STEP_COUNT} = $stepCount;
		}

		// the returns of the response fields exist only for the node they were configured in, so their types
		// are registered here and not in the constructor: without them a consumer reads every value as a string
		$types = [];
		foreach ($config->responseFields?->getAll() ?? [] as $field)
		{
			$propertyId = self::RETURN_RESPONSE_FIELD_PREFIX . $field->id;

			$this->arProperties[$propertyId] = $values[$field->id] ?? $field->default;
			// the options travel with the type: without them a consumer prints the id of the chosen option
			$types[$propertyId] = self::describeResponseFieldReturn($field);
		}

		$this->setPropertiesTypes($types);
	}

	/**
	 * Returns of the response fields in the shape the ADDITIONAL_RESULT marker of the description expects:
	 * the editor reads this very map, so the nodes that follow see one output per configured field.
	 *
	 * @return array<string, array>
	 */
	private static function buildResponseFieldsReturn(Configuration $config): array
	{
		$map = [];
		foreach ($config->responseFields?->getAll() ?? [] as $field)
		{
			$map[self::RETURN_RESPONSE_FIELD_PREFIX . $field->id] = [
				'Name' => $field->title,
			] + self::describeResponseFieldReturn($field);
		}

		return $map;
	}

	/**
	 * The type of the value a response field returns. The options of a list belong to the type as well:
	 * the value of the field is the id of an option, and every consumer of the return - the editor, the
	 * following nodes, the printing of the value - needs them to show its title.
	 */
	private static function describeResponseFieldReturn(ResponseField $field): array
	{
		$description = [
			'Type' => $field->type,
			'Multiple' => $field->multiple,
		];

		if ($field->options !== [])
		{
			$description['Options'] = array_map(
				static fn(ResponseFieldOption $option) => $option->toArray(),
				$field->options,
			);
		}

		return $description;
	}

	/**
	 * Values of the answer that won. Several executors can press the same button, and the first of them
	 * is the answer of the task: it is the one that decided the outcome for `any` and the earliest one
	 * for every other rule.
	 */
	private function winningValues(string $buttonId): array
	{
		return $this->firstAnswerByButton($buttonId)['values'] ?? [];
	}

	/**
	 * @return array{button: string, values?: array}|null
	 */
	private function firstAnswerByButton(string $buttonId): ?array
	{
		foreach ($this->answers as $answer)
		{
			if (($answer['button'] ?? null) === $buttonId)
			{
				return $answer;
			}
		}

		return null;
	}

	/**
	 * @return array<int, string>
	 */
	private function answeredButtonIds(): array
	{
		return array_map(static fn(array $answer) => (string)($answer['button'] ?? ''), $this->answers);
	}

	/**
	 * `active` of ALG-01: the executors that can still answer plus the ones that already did. Read from
	 * the task and not from the list the node started with, because delegation and reassignment change it.
	 */
	protected function countActiveExecutors(): int
	{
		// counted in the database and not by the ids: a task of a thousand executors is answered a thousand
		// times, and reading the rows that are left on every answer costs the square of that.
		// where() and not a filter array: CSQLWhere widens `= 0` of an integer column into
		// `(STATUS IS NULL OR STATUS = 0)`, which keeps the optimizer away from the column
		$waiting = TaskUserTable::getCount(
			Query::filter()
				->where('TASK_ID', $this->taskId)
				->where('STATUS', CBPTaskUserStatus::Waiting)
		);

		return $waiting + count($this->answers);
	}

	/**
	 * The executors that can still answer: they decide the outcome and they are the ones a reminder is
	 * addressed to. Read from the task, because delegation and reassignment change the list.
	 *
	 * @return list<int>
	 */
	protected function waitingExecutorIds(): array
	{
		$users =
			TaskUserTable::query()
				->setSelect(['USER_ID'])
				->where('TASK_ID', $this->taskId)
				->where('STATUS', CBPTaskUserStatus::Waiting)
				->fetchAll()
		;

		return array_map(static fn(array $row) => (int)$row['USER_ID'], $users);
	}

	/**
	 * The executors of the task by the id their answer arrives under. A row of the task carries two: its
	 * `USER_ID` is the person who really presses the button and its `ORIGINAL_USER_ID` the executor the
	 * task was given to, and a row the module delegated has them different - the task form posts the
	 * second one ({@see \CBPDocument::postTaskForm()}), which is why the node recognizes an answer by it.
	 *
	 * @return list<int>
	 */
	protected function executorIds(): array
	{
		$rows =
			TaskUserTable::query()
				->setSelect(['USER_ID', 'ORIGINAL_USER_ID'])
				->where('TASK_ID', $this->taskId)
				->fetchAll()
		;

		$executorIds = [];
		foreach ($rows as $row)
		{
			$executorIds[] = (int)$row['ORIGINAL_USER_ID'] ?: (int)$row['USER_ID'];
		}

		return array_values(array_unique($executorIds));
	}

	/** The meaning a status of the answer carries; a status no colour gives names no button. */
	private static function decisionOfUserStatus(int $userStatus): ?ButtonDecision
	{
		foreach (ButtonDecision::cases() as $decision)
		{
			if ($decision->userStatus() === $userStatus)
			{
				return $decision;
			}
		}

		return null;
	}

	/**
	 * The contract of the executor form (C-ANSWER): every button in the order the author put them in
	 * (AC-011), each posting its id and carrying the status of its colour, and the response fields as bizproc
	 * properties. The single source of both the real form and the preview of the settings panel.
	 */
	public static function getTaskControls($task, $userId = 0)
	{
		$responseFields = self::taskResponseFields($task);

		$buttons = [];
		foreach (self::taskButtons($task)->inDisplayOrder() as $button)
		{
			$buttons[] = [
				'TYPE' => 'submit',
				'TARGET_USER_STATUS' => $button->decision()->userStatus(),
				'NAME' => self::CONTROL_BUTTON,
				'VALUE' => $button->id,
				'TEXT' => $button->title,
				// the colour the author chose: every button of the node posts the same control, so the surface
				// has nothing but this to tell two buttons of one meaning apart
				'STYLE' => $button->style->value,
				// the fields the answer by THIS button cannot be given without: one name serves all the
				// buttons of the node, so a surface cannot derive the verdict from the name it posts
				'REQUIRED_FIELDS' => array_map(
					static fn(ResponseField $field) => self::CONTROLS_PREFIX . $field->id,
					$responseFields->requiredForButton($button->id),
				),
			];
		}

		$fields = [];
		foreach ($responseFields as $field)
		{
			$property = FieldType::normalizeProperty(
				$field->toArray() + [
					// the mark of the form alone: the exact verdict is per button (REQUIRED_FIELDS of the
					// button above) and is made again when the answer arrives (PostTaskForm)
					'Required' => $field->requiredForButtons !== [],
				]
			);
			$property['FieldId'] = self::CONTROLS_PREFIX . $field->id;

			// CTL-01: the dependency is added after the normalization, so it reaches the client beside the
			// name of the control and never the markup of the field; the client is given the address of the
			// parent control in the DOM and not the inner id of the parent field
			if ($field->dependency !== null)
			{
				$property['DependsOn'] = [
					'FieldId' => self::CONTROLS_PREFIX . $field->dependency->fieldId,
					'Map' => $field->dependency->map,
				];
			}

			$fields[] = $property;
		}

		return [
			'BUTTONS' => $buttons,
			'FIELDS' => $fields,
		];
	}

	/**
	 * The legacy rendering of the task form, kept for the surfaces that build the page themselves
	 * (the task detail page, the admin list): the same fields and the same buttons as the controls above.
	 */
	public static function ShowTaskForm($task, $userId, $userName = '', $request = null)
	{
		$documentService = CBPRuntime::getRuntime()->getDocumentService();
		$documentType = $task['PARAMETERS']['DOCUMENT_TYPE'] ?? [];
		$isMobile = defined('BX_MOBILE');

		$form = '';
		foreach (self::taskResponseFields($task) as $field)
		{
			$fieldName = self::CONTROLS_PREFIX . $field->id;
			$property = FieldType::normalizeProperty($field->toArray());

			$nameHtml =
				$field->requiredForButtons !== []
					? sprintf(
						'<span class="required">*</span><span class="adm-required-field">%s:</span>',
						htmlspecialcharsbx($field->title),
					)
					: htmlspecialcharsbx($field->title) . ':'
			;

			$descriptionHtml =
				$field->description !== ''
					? sprintf(
						'<br/><span class="bizproc-field-description">%s</span>',
						htmlspecialcharsbx($field->description),
					)
					: ''
			;

			$controlHtml = $documentService->getFieldInputControl(
				$documentType,
				$property,
				['task_form1', $fieldName],
				$request === null ? $field->default : ($request[$fieldName] ?? null),
				false,
				true,
			);

			$rowHtml = $isMobile
				? '
					<tr>
						<td valign="top" colspan="2" class="bizproc-field-name">%s%s</td>
					</tr>
					<tr>
						<td valign="top" colspan="2" class="bizproc-field-value">%s</td>
					</tr>
				'
				: '
					<tr>
						<td valign="top" width="30%%" align="right" class="bizproc-field-name">%s%s</td>
						<td valign="top" width="70%%" class="bizproc-field-value">%s</td>
					</tr>
				'
			;

			$form .= sprintf($rowHtml, $nameHtml, $descriptionHtml, $controlHtml);
		}

		// a button and not an input: the caption of the answer is the title the author gave it, while the
		// value posted stays the id of the button - an input would show that id to the executor
		$buttons = '';
		foreach (self::taskButtons($task)->inDisplayOrder() as $button)
		{
			$buttons .= sprintf(
				'<button type="submit" name="%s" value="%s">%s</button>',
				htmlspecialcharsbx(self::CONTROL_BUTTON),
				htmlspecialcharsbx($button->id),
				htmlspecialcharsbx($button->title),
			);
		}

		return [$form, $buttons];
	}

	/**
	 * The gate of every answer (P2.T2): the pressed button and the values of the fields are read here, the
	 * fields mandatory for that button are checked here, and only a complete answer becomes an external
	 * event. A refused answer returns the errors bound to their fields and touches neither the status of
	 * the executor nor the form the values were typed into (AC-018/AC-019).
	 */
	public static function PostTaskForm($task, $userId, $request, &$errors, $userName = '', $realUserId = null)
	{
		self::$errors = new ErrorCollection();
		$errors = [];

		try
		{
			$userId = (int)$userId;
			if ($userId <= 0)
			{
				throw new CBPArgumentNullException('userId');
			}

			$request = is_array($request) ? $request : [];

			$button = self::resolveAnsweredButton(self::taskButtons($task), $request);
			if ($button === null)
			{
				// a status alone names a button only while it is the one button of its colour
				throw new CBPArgumentException(
					Loc::getMessage(
						self::isStatusAnswer($request)
							? 'BIZPROC_TASK_NODE_ERROR_ANSWER_AMBIGUOUS'
							: 'BIZPROC_TASK_NODE_ERROR_NO_ACTION'
					)
				);
			}

			$fields = self::taskResponseFields($task);
			$values = self::extractResponseValues($task, $fields, $request);

			foreach (self::findUnfilledRequiredFields($fields, $button, $values) as $field)
			{
				self::$errors->setError(
					new Error(
						Loc::getMessage('BIZPROC_TASK_NODE_ERROR_FIELD_REQUIRED', ['#FIELD#' => $field->title]),
						0,
						self::CONTROLS_PREFIX . $field->id,
					)
				);
			}

			if (!self::isValidResponseValues($fields, $values))
			{
				foreach (self::findViolatedDependencies($fields, $values) as $field)
				{
					self::$errors->setError(
						new Error(
							Loc::getMessage('BIZPROC_TASK_NODE_ERROR_FIELD_DEPENDENCY', ['#FIELD#' => $field->title]),
							0,
							self::CONTROLS_PREFIX . $field->id,
						)
					);
				}
			}

			if (static::hasErrors())
			{
				foreach (static::getErrors() as $error)
				{
					$errors[] = [
						'code' => $error->getCode(),
						'message' => $error->getMessage(),
						'file' => null,
						'customData' => $error->getCustomData(),
					];
				}

				return false;
			}

			CBPRuntime::sendExternalEvent(
				$task['WORKFLOW_ID'],
				$task['ACTIVITY_NAME'],
				[
					'USER_ID' => $userId,
					'REAL_USER_ID' => $realUserId ?? $userId,
					'USER_NAME' => $userName,
					'USER_STATUS' => $button->decision()->userStatus(),
					'BUTTON_ID' => $button->id,
					'RESPONSE' => $values,
				],
			);

			return true;
		}
		catch (Exception $e)
		{
			$errors[] = [
				'code' => $e->getCode(),
				'message' => $e->getMessage(),
				'file' => $e->getFile() . ' [' . $e->getLine() . ']',
			];
		}

		return false;
	}

	/**
	 * Which button was pressed (C-ANSWER). Every surface posts the id of the button in the one control of the
	 * node; an answer carrying the status of the task row alone - an older client, a mixed group action -
	 * names the one button of that colour and no button when there are several of it.
	 */
	private static function resolveAnsweredButton(ButtonCollection $buttons, array $request): ?Button
	{
		$buttonId = self::answeredButtonId($request);
		if ($buttonId !== null)
		{
			return $buttons->findById($buttonId);
		}

		$userStatus = $request['INLINE_USER_STATUS'] ?? null;
		$decision = is_numeric($userStatus) ? self::decisionOfUserStatus((int)$userStatus) : null;

		return $decision === null ? null : $buttons->findSingleByDecision($decision);
	}

	private static function answeredButtonId(array $request): ?string
	{
		$buttonId = $request[self::CONTROL_BUTTON] ?? ($request['fields'][self::CONTROL_BUTTON] ?? null);

		return is_string($buttonId) && $buttonId !== '' ? $buttonId : null;
	}

	/** The answer names the button by the status of the task row alone, not by the id of the button. */
	private static function isStatusAnswer(array $request): bool
	{
		return self::answeredButtonId($request) === null && is_numeric($request['INLINE_USER_STATUS'] ?? null);
	}

	/**
	 * Values of the response fields, by field id. A request of the modern surfaces carries them already
	 * separated in `fields`, a posted form carries them flat under the prefixed control names; both are
	 * turned into the internal representation of the field type, and a value the type itself rejects
	 * becomes an error of that very field.
	 *
	 * @return array<string, mixed>
	 */
	private static function extractResponseValues(
		array $task,
		ResponseFieldCollection $fields,
		array $request,
	): array
	{
		if (count($fields) === 0)
		{
			return [];
		}

		$documentService = CBPRuntime::getRuntime()->getDocumentService();
		$documentType = $task['PARAMETERS']['DOCUMENT_TYPE'] ?? [];
		$separatedValues = is_array($request['fields'] ?? null) ? $request['fields'] : null;

		$values = [];
		foreach ($fields as $field)
		{
			$property = FieldType::normalizeProperty($field->toArray());

			if ($separatedValues !== null)
			{
				$value = $separatedValues[$field->id] ?? null;
				if ($field->type === FieldType::SELECT && !self::isValidSelectResponse($field, $value))
				{
					self::$errors->setError(
						new Error(
							Loc::getMessage('BIZPROC_TASK_NODE_ERROR_FIELD_SELECT_INVALID', ['#FIELD#' => $field->title]),
							self::ERROR_CODE_INVALID_VALUE,
							self::CONTROLS_PREFIX . $field->id,
						)
					);

					continue;
				}

				$fieldTypeObject = $documentService->getFieldTypeObject($documentType, $property);
				if (!$fieldTypeObject)
				{
					continue;
				}

				$fieldTypeObject->setDocumentId($task['PARAMETERS']['DOCUMENT_ID'] ?? null);
				$values[$field->id] = $fieldTypeObject->internalizeValue(
					$task['ACTIVITY_NAME'],
					$value,
				);

				continue;
			}

			$fieldErrors = [];
			$values[$field->id] = $documentService->getFieldInputValue(
				$documentType,
				$property,
				self::CONTROLS_PREFIX . $field->id,
				$request,
				$fieldErrors,
			);

			$fieldError = reset($fieldErrors);
			if ($fieldError)
			{
				self::$errors->setError(
					new Error(
						$fieldError['message'],
						$fieldError['code'],
						self::CONTROLS_PREFIX . $field->id,
					)
				);
			}
		}

		return $values;
	}

	private static function isValidSelectResponse(ResponseField $field, mixed $value): bool
	{
		if ($value === null || $value === '' || $value === [])
		{
			return true;
		}

		if (is_array($value) && (!$field->multiple || !array_is_list($value)))
		{
			return false;
		}

		$optionIds = self::optionIdsOf($field);
		foreach (is_array($value) ? $value : [$value] as $optionId)
		{
			if (
				!(is_string($optionId) || is_int($optionId))
				|| ($optionId !== '' && !in_array((string)$optionId, $optionIds, true))
			)
			{
				return false;
			}
		}

		return true;
	}

	private static function isValidResponseValues(?ResponseFieldCollection $fields, array $values): bool
	{
		$fieldIds = [];
		foreach ($fields ?? [] as $field)
		{
			$fieldIds[$field->id] = true;
			if ($field->type === FieldType::SELECT && !self::isValidSelectResponse($field, $values[$field->id] ?? null))
			{
				return false;
			}
		}

		if (array_diff_key($values, $fieldIds) !== [])
		{
			return false;
		}

		return self::findViolatedDependencies($fields, $values) === [];
	}

	/**
	 * Fields the answer by this button cannot be given without (AC-018). One rule for both the refusal of
	 * the form and the guard of the runtime, so an answer can never be accepted on softer terms than the
	 * ones the executor was shown.
	 *
	 * @return list<ResponseField>
	 */
	private static function findUnfilledRequiredFields(
		?ResponseFieldCollection $fields,
		Button $button,
		array $values,
	): array
	{
		$unfilled = [];
		foreach ($fields?->requiredForButton($button->id) ?? [] as $field)
		{
			if (CBPHelper::isEmptyValue($values[$field->id] ?? null))
			{
				$unfilled[] = $field;
			}
		}

		return $unfilled;
	}

	/**
	 * Fields whose value does not fit what the parent of the dependency holds. The form of the slider
	 * filters the options by the very same rule, but an answer reaches the node past it as well - the
	 * legacy page, the inline answer of the list of tasks, the REST - so the verdict is made here again.
	 * A parent with no value allows nothing, and several values of the parent allow the union of their
	 * sets.
	 *
	 * @return list<ResponseField>
	 */
	private static function findViolatedDependencies(?ResponseFieldCollection $fields, array $values): array
	{
		$violated = [];
		foreach ($fields ?? [] as $field)
		{
			$dependency = $field->dependency;
			if ($dependency === null)
			{
				continue;
			}

			$fieldValues = self::answeredValues($values[$field->id] ?? null);
			if ($fieldValues === [])
			{
				continue;
			}

			$allowed = $dependency->allowedOptionIds(self::answeredValues($values[$dependency->fieldId] ?? null));
			if (array_diff($fieldValues, $allowed) !== [])
			{
				$violated[] = $field;
			}
		}

		return $violated;
	}

	/**
	 * The answer of one field as a plain list of option ids: a field of the list type answers with one
	 * value or with several, and an empty value of either shape is no answer at all.
	 *
	 * @return list<string>
	 */
	private static function answeredValues(mixed $value): array
	{
		$values = [];
		foreach (is_array($value) ? $value : [$value] as $item)
		{
			if (is_scalar($item) && (string)$item !== '')
			{
				$values[] = (string)$item;
			}
		}

		return $values;
	}

	private static function taskButtons(array $task): ButtonCollection
	{
		$buttons = new ButtonCollection();
		foreach ((array)($task['PARAMETERS'][self::TASK_PARAM_BUTTONS] ?? []) as $rawButton)
		{
			$button = Button::tryFromArray($rawButton);
			if ($button !== null)
			{
				$buttons->add($button);
			}
		}

		return $buttons;
	}

	private static function taskResponseFields(array $task): ResponseFieldCollection
	{
		$fields = new ResponseFieldCollection();
		foreach ((array)($task['PARAMETERS'][self::TASK_PARAM_RESPONSE_FIELDS] ?? []) as $rawField)
		{
			$field = ResponseField::tryFromArray($rawField);
			if ($field !== null)
			{
				$fields->add($field);
			}
		}

		return $fields;
	}

	/**
	 * The only point that turns activity properties into the typed configuration: the settings panel
	 * (getPropertiesDialogValues), the template validation (validateProperties) and the runtime read
	 * the very same rules. Errors accumulate instead of stopping at the first one, and every error
	 * carries the property it belongs to in customData['parameter'] so the panel can highlight the field.
	 */
	public static function validateAndParseConfig(array $properties, array &$errors): ?Configuration
	{
		if (empty($properties))
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_EMPTY_CONFIGURATION',
				self::ERROR_CODE_EMPTY_CONFIGURATION,
			);

			return null;
		}

		$taskName = trim((string)($properties[self::PARAM_TASK_NAME] ?? ''));
		if ($taskName === '')
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_TASK_NAME_EMPTY',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_TASK_NAME,
			);
		}

		$users = self::extractUserList($properties[self::PARAM_USERS] ?? null);
		if (!$users)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_USERS_EMPTY',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_USERS,
			);
		}
		elseif (self::hasUserSourceNotAlone($users))
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_USER_SOURCE_NOT_ALONE',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_USERS,
			);
		}

		$completionRule = CompletionRule::tryFrom(
			(string)($properties[self::PARAM_COMPLETION_RULE] ?? '') ?: CompletionRule::Any->value
		);
		if ($completionRule === null)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_COMPLETION_RULE_INVALID',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_COMPLETION_RULE,
			);
		}

		$buttons = self::parseButtons($properties[self::PARAM_BUTTONS] ?? null, $errors);

		$fieldsMode = FieldsMode::tryFrom(
			(string)($properties[self::PARAM_FIELDS_MODE] ?? '') ?: FieldsMode::None->value
		);
		if ($fieldsMode === null)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_FIELDS_MODE_INVALID',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_FIELDS_MODE,
			);
		}

		$responseFields = $fieldsMode === FieldsMode::Custom
			? self::parseResponseFields($properties[self::PARAM_RESPONSE_FIELDS] ?? null, $errors)
			: new ResponseFieldCollection()
		;

		$delegationType = (int)($properties[self::PARAM_DELEGATION_TYPE] ?? CBPTaskDelegationType::Subordinate);
		if (!in_array($delegationType, Configuration::ALLOWED_DELEGATION_TYPES, true))
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_DELEGATION_TYPE_INVALID',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_DELEGATION_TYPE,
			);
		}

		$deadlineEnabled = CBPHelper::getBool($properties[self::PARAM_DEADLINE_ENABLED] ?? false);
		$deadline = null;
		$overdueAction = null;

		if ($deadlineEnabled)
		{
			$deadline = self::parseDeadline($properties[self::PARAM_DEADLINE] ?? null, $errors);
			$overdueAction = self::parseOverdueAction(
				$properties[self::PARAM_OVERDUE_ACTION] ?? null,
				$buttons,
				$errors,
			);
		}

		$reminders = self::parseReminders($properties[self::PARAM_REMINDERS] ?? null, $errors);

		if (!empty($errors))
		{
			return null;
		}

		return new Configuration(
			taskName: $taskName,
			users: $users,
			buttons: $buttons,
			completionRule: $completionRule,
			fieldsMode: $fieldsMode,
			responseFields: $responseFields,
			taskDescription: (string)($properties[self::PARAM_TASK_DESCRIPTION] ?? ''),
			delegationType: $delegationType,
			deadlineEnabled: $deadlineEnabled,
			deadline: $deadline,
			overdueAction: $overdueAction,
			reminders: $reminders,
			isChain: self::isChainReference($users),
		);
	}

	/**
	 * Cheap badge of the node card: counts of buttons and response fields.
	 *
	 * Unlike validateAndParseConfig(), performs no validation on purpose: the canvas label runs per
	 * node on every diagram render and must degrade gracefully on partially invalid data.
	 */
	public static function getContentBlock(array $properties, ?ContentBlockContext $context = null): ?ContentBlock
	{
		$buttonsCount = count(self::extractStructureItems($properties[self::PARAM_BUTTONS] ?? null));
		$fieldsCount = ($properties[self::PARAM_FIELDS_MODE] ?? null) === FieldsMode::Custom->value
			? count(self::extractStructureItems($properties[self::PARAM_RESPONSE_FIELDS] ?? null))
			: 0
		;

		$parts = [];
		if (self::isChainReference($properties[self::PARAM_USERS] ?? null))
		{
			$parts[] = Loc::getMessage('BIZPROC_TASK_NODE_CONTENT_BLOCK_SEQUENTIAL');
		}
		if ($buttonsCount > 0)
		{
			$parts[] = Loc::getMessagePlural(
				'BIZPROC_TASK_NODE_CONTENT_BLOCK_BUTTONS',
				$buttonsCount,
				['#count#' => $buttonsCount],
			);
		}
		if ($fieldsCount > 0)
		{
			$parts[] = Loc::getMessagePlural(
				'BIZPROC_TASK_NODE_CONTENT_BLOCK_FIELDS',
				$fieldsCount,
				['#count#' => $fieldsCount],
			);
		}

		if ($parts === [])
		{
			return null;
		}

		return new ContentBlock(implode(' · ', $parts));
	}

	public static function validateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$parsingErrors = [];
		self::validateAndParseConfig(is_array($arTestProperties) ? $arTestProperties : [], $parsingErrors);

		return array_merge(
			self::toLegacyErrors($parsingErrors),
			parent::validateProperties($arTestProperties, $user),
		);
	}

	/**
	 * What the author writes is checked against the node itself: the colours of the buttons are three
	 * meanings and nothing else, and every «Выход» of the rules names the outcomes it is taken by - buttons
	 * of this very node or "no executors" - each outcome in one «Выход» of an input at most, so one outcome
	 * never has two exits (C-OUTCOMES). The rules of every input are a chain of their own, run only for the
	 * process that entered the node through that input, exactly as the rules of a complex node: one outcome
	 * may lead to different exits from different inputs. The result of an employee selection - the employees
	 * found or the chain - is the whole value of the executors (C-SRC), the same rule
	 * {@see self::validateAndParseConfig()} keeps for the publication. Asked by the editor on save ({@see
	 * \Bitrix\BizprocDesigner\Internal\Service\Activity\AuthoredPropertiesValidator}).
	 *
	 * @return list<array{code: string, message: string, parameter: string}>
	 */
	public static function validateAuthoredProperties(array $properties, CBPWorkflowTemplateUser $user): array
	{
		$errors = [];
		if (self::hasUserSourceNotAlone(self::extractUserList($properties[self::PARAM_USERS] ?? null)))
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_USER_SOURCE_NOT_ALONE',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_USERS,
			);
		}

		$buttons = self::parseButtons($properties[self::PARAM_BUTTONS] ?? null, $errors);
		if ($buttons === null)
		{
			return self::toLegacyErrors($errors);
		}

		$titles = [self::OUTCOME_NO_EXECUTORS => (string)Loc::getMessage('BIZPROC_TASK_NODE_OUTCOME_NO_EXECUTORS')];
		foreach ($buttons as $button)
		{
			$titles[$button->id] = $button->title;
		}

		foreach (self::splitRulesByInput(self::decodeStructure($properties[self::PARAM_RULES] ?? null)) as $rulesOfInput)
		{
			self::validateOutcomesOfInput($rulesOfInput, $titles, $errors);
		}

		return self::toLegacyErrors($errors);
	}

	/**
	 * The containers of the rules, one per input of the node, in the shape the panel saves them:
	 * `[inputPortId => ['portId' => ..., 'ruleCards' => [...]]]`. A value that is one container itself, or
	 * anything else of an unknown shape, is read as the rules of a single input.
	 *
	 * @return list<array>
	 */
	private static function splitRulesByInput(mixed $rules): array
	{
		if (!is_array($rules) || $rules === [])
		{
			return [];
		}

		if (array_key_exists('ruleCards', $rules) || array_key_exists('portId', $rules))
		{
			return [$rules];
		}

		$containers = [];
		foreach ($rules as $container)
		{
			if (!is_array($container) || !array_key_exists('ruleCards', $container))
			{
				return [$rules];
			}

			$containers[] = $container;
		}

		return $containers;
	}

	/**
	 * C-OUTCOMES within the rules of one input: every «Выход» names a known outcome, and none is named twice.
	 *
	 * @param array<string, string> $titles titles of the outcomes, by id
	 * @param list<Error> $errors
	 */
	private static function validateOutcomesOfInput(array $rulesOfInput, array $titles, array &$errors): void
	{
		$taken = [];
		foreach (self::findOutputExpressions($rulesOfInput) as $output)
		{
			$outcomes = is_array($output['outcomes'] ?? null) ? array_values($output['outcomes']) : [];
			if ($outcomes === [])
			{
				$errors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_OUTCOME_EMPTY',
					self::ERROR_CODE_REQUIRED,
					self::PARAM_RULES,
				);

				continue;
			}

			foreach ($outcomes as $outcome)
			{
				if (!is_string($outcome) || !isset($titles[$outcome]))
				{
					$errors[] = self::makeError(
						'BIZPROC_TASK_NODE_ERROR_OUTCOME_UNKNOWN',
						self::ERROR_CODE_INVALID_VALUE,
						self::PARAM_RULES,
					);

					continue;
				}

				if (isset($taken[$outcome]))
				{
					$errors[] = self::makeError(
						'BIZPROC_TASK_NODE_ERROR_OUTCOME_DUPLICATE',
						self::ERROR_CODE_DUPLICATE,
						self::PARAM_RULES,
						['#OUTCOME#' => $titles[$outcome]],
					);

					continue;
				}

				$taken[$outcome] = true;
			}
		}
	}

	/**
	 * The expressions of every «Выход» of the rules, wherever a construction of that type stands in them.
	 *
	 * @return list<array>
	 */
	private static function findOutputExpressions(mixed $rules): array
	{
		if (!is_array($rules))
		{
			return [];
		}

		if (($rules['type'] ?? null) === 'output')
		{
			return [is_array($rules['expression'] ?? null) ? $rules['expression'] : []];
		}

		$expressions = [];
		foreach ($rules as $item)
		{
			if (is_array($item))
			{
				array_push($expressions, ...self::findOutputExpressions($item));
			}
		}

		return $expressions;
	}

	public static function getPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = '',
	): PropertiesDialog
	{
		$dialog = new PropertiesDialog(__FILE__, [
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $arWorkflowTemplate,
			'workflowParameters' => $arWorkflowParameters,
			'workflowVariables' => $arWorkflowVariables,
			'currentValues' => $arCurrentValues,
			'formName' => $formName,
			'siteId' => $siteId,
		]);

		$dialog->setMap(static::getPropertiesMap(is_array($documentType) ? $documentType : []));
		$dialog->setRuntimeData(['taskNodeSettings' => self::getRendererSettings()]);

		if (!is_array($arCurrentValues) && !self::hasSavedButtons($arWorkflowTemplate, (string)$activityName))
		{
			$dialog->setCurrentValues(
				[self::PARAM_BUTTONS => Json::encode(DefaultButtons::toArray())] + $dialog->getCurrentValues()
			);
		}

		return $dialog;
	}

	/**
	 * C-DEFAULTS: only a block without the key gets the buttons by default in the dialog (a block of another
	 * channel, an old draft). An empty list is the choice of the author and is kept: the save refuses it.
	 * Not done by `Default` of the map - that one replaces an empty string as well.
	 */
	private static function hasSavedButtons(mixed $workflowTemplate, string $activityName): bool
	{
		$activity = is_array($workflowTemplate)
			? CBPWorkflowTemplateLoader::findActivityByName($workflowTemplate, $activityName)
			: null
		;

		$properties = $activity['Properties'] ?? null;

		return is_array($properties) && array_key_exists(self::PARAM_BUTTONS, $properties);
	}

	/**
	 * Recipients of the overdue action are edited by the standard control of a USER property: the dialog
	 * renders it and the constructor of the node adopts the rendered node.
	 *
	 * @internal called from properties_dialog.php
	 */
	public static function getOverdueRecipientsField(): array
	{
		return [
			'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_OVERDUE_RECIPIENTS'),
			'FieldName' => self::FORM_FIELD_OVERDUE_USERS,
			'Type' => FieldType::USER,
			'Multiple' => true,
		];
	}

	private static function getRendererSettings(): array
	{
		return [
			// every limit the save refuses a configuration by: the constructors offer exactly as much
			// as the activity accepts, instead of letting the author learn about a limit on save
			'buttonsLimit' => ButtonCollection::MAX_BUTTONS,
			'responseFieldsLimit' => ResponseFieldCollection::MAX_FIELDS,
			'responseFieldOptionsLimit' => ResponseField::MAX_OPTIONS,
			'remindersLimit' => ReminderPlan::MAX_OFFSETS,
			'buttonStyles' => ButtonStyle::values(),
			'responseFieldTypes' => self::RESPONSE_FIELD_TYPES,
			'delegationTypes' => CBPTaskDelegationType::getSelectList(),
		];
	}

	/**
	 * @internal called from properties_dialog.php
	 */
	public static function getOverdueRecipientsValue(PropertiesDialog $dialog): mixed
	{
		// a form redrawn after a failed save keeps what the user typed, the saved node has the structure only
		$submitted = $dialog->getCurrentValue(self::FORM_FIELD_OVERDUE_USERS);
		if ($submitted !== null)
		{
			return $submitted;
		}

		return self::decodeStructure($dialog->getCurrentValue(self::PARAM_OVERDUE_ACTION))['Users'] ?? [];
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$errors,
	): bool
	{
		$errors = [];
		$properties = [];

		$documentService = CBPRuntime::getRuntime()->getDocumentService();
		foreach (static::getPropertiesMap(is_array($documentType) ? $documentType : []) as $id => $property)
		{
			$properties[$id] = $documentService->getFieldInputValue(
				$documentType,
				$property,
				$property['FieldName'],
				$arCurrentValues,
				$errors,
			);

			if (!empty($errors))
			{
				return false;
			}
		}

		// no control of the recipients in the request means an unmounted constructor: keep what it sent
		if (is_array($arCurrentValues) && array_key_exists(self::FORM_FIELD_OVERDUE_USERS, $arCurrentValues))
		{
			$recipients = $documentService->getFieldInputValue(
				$documentType,
				self::getOverdueRecipientsField(),
				self::FORM_FIELD_OVERDUE_USERS,
				$arCurrentValues,
				$errors,
			);

			if (!empty($errors))
			{
				return false;
			}

			$properties[self::PARAM_OVERDUE_ACTION] = self::withOverdueRecipients(
				$properties[self::PARAM_OVERDUE_ACTION] ?? null,
				self::extractUserList($recipients),
			);
		}

		// the form keeps the mode in a hidden input a re-render may reset to the saved value, so on this path
		// the mode follows the response fields themselves (C-FIELDSMODE-DERIVED)
		$properties[self::PARAM_FIELDS_MODE] = self::fieldsModeOfResponseFields(
			$properties[self::PARAM_RESPONSE_FIELDS] ?? null,
		)->value;

		$parsingErrors = [];
		$config = self::validateAndParseConfig($properties, $parsingErrors);
		if ($config === null)
		{
			$errors = self::toLegacyErrors($parsingErrors);

			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$savedProperties = is_array($currentActivity['Properties'] ?? null) ? $currentActivity['Properties'] : [];
		// the parsed configuration replaces the properties it owns and keeps the service ones (Title, comment)
		$currentActivity['Properties'] = array_merge($savedProperties, $config->toArray());
		$currentActivity['Properties'][self::RETURN_RESPONSE_FIELDS_MAP] = self::buildResponseFieldsReturn($config);

		return true;
	}

	/**
	 * Only an empty value or an empty list means "no fields". Any other value, a broken one included, goes to
	 * the parser in the custom mode, so a structure the form never sends is refused instead of dropped silently.
	 */
	private static function fieldsModeOfResponseFields(mixed $rawResponseFields): FieldsMode
	{
		if (self::isBlankValue($rawResponseFields))
		{
			return FieldsMode::None;
		}

		return self::decodeStructure($rawResponseFields) === [] ? FieldsMode::None : FieldsMode::Custom;
	}

	/**
	 * @param list<string> $users
	 */
	private static function withOverdueRecipients(mixed $rawAction, array $users): array
	{
		$action = self::decodeStructure($rawAction);
		$action = is_array($action) ? $action : [];
		$action['Users'] = $users;

		return $action;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$map = [
			self::PARAM_TASK_NAME => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_TASK_NAME'),
				'Type' => FieldType::STRING,
			],
			self::PARAM_TASK_DESCRIPTION => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_TASK_DESCRIPTION'),
				'Type' => FieldType::TEXT,
				'Sensitive' => true,
			],
			self::PARAM_USERS => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_USERS'),
				'Type' => FieldType::USER,
				'Multiple' => true,
			],
			self::PARAM_COMPLETION_RULE => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_COMPLETION_RULE'),
				'Type' => FieldType::SELECT,
				'Options' => self::getCompletionRuleOptions(),
				'AllowSelection' => false,
			],
			self::PARAM_BUTTONS => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_BUTTONS'),
				'Type' => FieldType::CUSTOM,
				'CustomType' => 'taskNode',
				'Options' => ['taskNodeSettings' => self::getRendererSettings()],
			],
			self::PARAM_FIELDS_MODE => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_FIELDS_MODE'),
				'Type' => FieldType::SELECT,
				'Options' => self::getFieldsModeOptions(),
				'AllowSelection' => false,
				// the mode follows the response fields constructor, the author never picks it
				'Hidden' => true,
			],
			self::PARAM_RESPONSE_FIELDS => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_RESPONSE_FIELDS'),
				'Type' => FieldType::CUSTOM,
			],
			self::PARAM_DELEGATION_TYPE => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_DELEGATION_TYPE'),
				'Type' => FieldType::SELECT,
				'Options' => CBPTaskDelegationType::getSelectList(),
				'AllowSelection' => false,
			],
			self::PARAM_DEADLINE_ENABLED => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_DEADLINE_ENABLED'),
				'Type' => FieldType::BOOL,
				'AllowSelection' => false,
			],
			self::PARAM_DEADLINE => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_DEADLINE'),
				'Type' => FieldType::CUSTOM,
			],
			self::PARAM_OVERDUE_ACTION => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_OVERDUE_ACTION'),
				'Type' => FieldType::CUSTOM,
			],
			// The constructor moves this standard USER control into its reassignment section.
			self::FORM_FIELD_OVERDUE_USERS => self::getOverdueRecipientsField() + [
				'Getter' => static function($dialog, $property, $currentActivity) {
					$action = self::decodeStructure($currentActivity['Properties'][self::PARAM_OVERDUE_ACTION] ?? null);

					return is_array($action) ? ($action['Users'] ?? []) : [];
				},
			],
			self::PARAM_REMINDERS => [
				'Name' => Loc::getMessage('BIZPROC_TASK_NODE_PROPERTY_REMINDERS'),
				'Type' => FieldType::CUSTOM,
			],
		];

		$order = [
			self::PARAM_TASK_NAME,
			self::PARAM_TASK_DESCRIPTION,
			self::PARAM_USERS,
			self::PARAM_COMPLETION_RULE,
			self::PARAM_BUTTONS,
			self::PARAM_RESPONSE_FIELDS,
			self::PARAM_FIELDS_MODE,
			self::PARAM_DEADLINE_ENABLED,
			self::PARAM_DEADLINE,
			self::PARAM_OVERDUE_ACTION,
			self::FORM_FIELD_OVERDUE_USERS,
			self::PARAM_REMINDERS,
			self::PARAM_DELEGATION_TYPE,
		];
		$map = array_replace(array_fill_keys($order, []), $map);

		foreach ($map as $id => $property)
		{
			$map[$id]['FieldName'] = $id;

			if ($property['Type'] === FieldType::CUSTOM)
			{
				$map[$id]['CustomType'] = 'taskNode';
				$map[$id]['Getter'] = self::makeStructureGetter($id);
			}
		}

		return $map;
	}

	/**
	 * Structured properties travel through the form as JSON, the way PARAM_BLOCKS of
	 * SetupTemplateActivity does: the panel edits an object, the template keeps a plain array.
	 */
	private static function makeStructureGetter(string $propertyId): callable
	{
		return static function($dialog, $property, $currentActivity) use ($propertyId)
		{
			$properties = $currentActivity['Properties'] ?? null;

			// C-DEFAULTS of the form by map, the same as hasSavedButtons() of the dialog: the old dialog
			// calls the getter for a saved key only, so it is not affected.
			$isSaved = is_array($properties) && array_key_exists($propertyId, $properties);
			if ($propertyId === self::PARAM_BUTTONS && !$isSaved)
			{
				return Json::encode(DefaultButtons::toArray());
			}

			$value = $properties[$propertyId] ?? null;

			return is_array($value) ? Json::encode($value) : $value;
		};
	}

	private static function parseButtons(mixed $rawButtons, array &$errors): ?ButtonCollection
	{
		$buttons = self::decodeStructure($rawButtons);
		if (!is_array($buttons) || $buttons === [])
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_BUTTONS_EMPTY',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_BUTTONS,
			);

			return null;
		}

		// the list is refused as a whole: an unbounded one is not worth walking to the end
		if (count($buttons) > ButtonCollection::MAX_BUTTONS)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_BUTTONS_LIMIT',
				self::ERROR_CODE_LIMIT_EXCEEDED,
				self::PARAM_BUTTONS,
				['#limit#' => ButtonCollection::MAX_BUTTONS],
			);

			return null;
		}

		$buttonErrors = [];
		$collection = new ButtonCollection();
		$usedIds = [];

		foreach (array_values($buttons) as $index => $rawButton)
		{
			$position = $index + 1;

			if (is_array($rawButton) && ButtonStyle::tryFrom((string)($rawButton['Style'] ?? '')) === null)
			{
				$buttonErrors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_BUTTON_STYLE_INVALID',
					self::ERROR_CODE_INVALID_VALUE,
					self::PARAM_BUTTONS,
					['#position#' => $position],
				);

				continue;
			}

			$button = Button::tryFromArray($rawButton);
			if ($button === null)
			{
				$buttonErrors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_BUTTON_INVALID',
					self::ERROR_CODE_INVALID_VALUE,
					self::PARAM_BUTTONS,
					['#position#' => $position],
				);

				continue;
			}

			if (isset($usedIds[$button->id]))
			{
				$buttonErrors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_BUTTON_ID_DUPLICATE',
					self::ERROR_CODE_DUPLICATE,
					self::PARAM_BUTTONS,
					['#position#' => $position],
				);

				continue;
			}

			$usedIds[$button->id] = true;
			$collection->add($button);
		}

		if (!empty($buttonErrors))
		{
			$errors = array_merge($errors, $buttonErrors);

			return null;
		}

		return $collection;
	}

	private static function parseResponseFields(mixed $rawFields, array &$errors): ?ResponseFieldCollection
	{
		$fields = self::decodeStructure($rawFields);
		// a set value that is not a list (a JSON scalar, broken JSON) came in a wrong format, it was not left out
		if (!is_array($fields) && !self::isBlankValue($rawFields))
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELDS_FORMAT',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_RESPONSE_FIELDS,
			);

			return null;
		}

		if (!is_array($fields) || $fields === [])
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELDS_EMPTY',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_RESPONSE_FIELDS,
			);

			return null;
		}

		// the list is refused as a whole: an unbounded one is not worth walking to the end
		if (count($fields) > ResponseFieldCollection::MAX_FIELDS)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELDS_LIMIT',
				self::ERROR_CODE_LIMIT_EXCEEDED,
				self::PARAM_RESPONSE_FIELDS,
				['#limit#' => ResponseFieldCollection::MAX_FIELDS],
			);

			return null;
		}

		$fieldErrors = [];
		$collection = new ResponseFieldCollection();
		$usedIds = [];

		foreach (array_values($fields) as $index => $rawField)
		{
			$position = $index + 1;

			$field = ResponseField::tryFromArray($rawField);
			if ($field === null)
			{
				$fieldErrors[] = self::makeError(
					self::rejectedFieldMessageId($rawField),
					self::ERROR_CODE_INVALID_VALUE,
					self::PARAM_RESPONSE_FIELDS,
					['#position#' => $position],
				);

				continue;
			}

			// the declaration goes to the document service as it is, so a type the executor form cannot
			// render is refused here and not at the moment the task is drawn
			if (!in_array($field->type, self::RESPONSE_FIELD_TYPES, true))
			{
				$fieldErrors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_TYPE_INVALID',
					self::ERROR_CODE_INVALID_VALUE,
					self::PARAM_RESPONSE_FIELDS,
					['#position#' => $position],
				);

				continue;
			}

			if (isset($usedIds[$field->id]))
			{
				$fieldErrors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_ID_DUPLICATE',
					self::ERROR_CODE_DUPLICATE,
					self::PARAM_RESPONSE_FIELDS,
					['#position#' => $position],
				);

				continue;
			}

			$optionsError = self::validateFieldOptions($field, $position);
			if ($optionsError !== null)
			{
				$fieldErrors[] = $optionsError;

				continue;
			}

			$usedIds[$field->id] = true;
			$collection->add($field);
		}

		if (empty($fieldErrors))
		{
			self::validateDependencies($collection, $fieldErrors);
		}

		if (!empty($fieldErrors))
		{
			$errors = array_merge($errors, $fieldErrors);

			return null;
		}

		return $collection;
	}

	/**
	 * Does `Users` name the chain of a selection node: its whole value is one reference to a result of the
	 * type `user_iterator` ({@see self::userSourceReturns()}).
	 */
	private static function isChainReference(mixed $users): bool
	{
		$values = self::extractStringList($users);

		return count($values) === 1 && self::userSourceKindOf($values[0]) === self::USER_SOURCE_CHAIN;
	}

	/**
	 * A result of a selection node stands among other values of `Users`, or a value carries one inside other
	 * text: an empty or failed selection would then fall back to the rest of the field instead of being the
	 * outcome of "no executors".
	 *
	 * @param list<string> $users
	 */
	private static function hasUserSourceNotAlone(array $users): bool
	{
		foreach ($users as $user)
		{
			if (!preg_match_all('/\{=[^{}:]+:([A-Za-z0-9_]+)\}/', $user, $matches))
			{
				continue;
			}

			$sourceCount = count(array_filter(
				$matches[1],
				static fn(string $returnName) => isset(self::userSourceReturns()[$returnName]),
			));
			if ($sourceCount === 0)
			{
				continue;
			}

			if (count($users) > 1 || self::userSourceKindOf($user) === null)
			{
				return true;
			}
		}

		return false;
	}

	/** The kind of the selection result the value is the reference to, null for any other value. */
	private static function userSourceKindOf(string $value): ?string
	{
		if (!preg_match('/^\{=[^{}:]+:([A-Za-z0-9_]+)\}$/', trim($value), $matches))
		{
			return null;
		}

		return self::userSourceReturns()[$matches[1]] ?? null;
	}

	/**
	 * The results that are a source of the executors, by their names: a chain by the type `user_iterator` of
	 * the return, one list of employees by its mark `UserSourceKind = flat`. A reference names a node and a
	 * result of it and not the type of the node, so the results are recognized by their names; the name of
	 * the chain is held unique by a test of the descriptions of all the activities.
	 *
	 * @return array<string, string> the kind of the value, by the name of the result
	 */
	private static function userSourceReturns(): array
	{
		if (self::$userSourceReturns !== null)
		{
			return self::$userSourceReturns;
		}

		$returns = CBPRuntime::getRuntime()->getActivityDescription(self::USER_SOURCE_ACTIVITY)['RETURN'] ?? [];
		$kinds = [];
		foreach (is_array($returns) ? $returns : [] as $name => $return)
		{
			if (!is_array($return))
			{
				continue;
			}

			if (($return['TYPE'] ?? $return['Type'] ?? null) === FieldType::USER_ITERATOR)
			{
				$kinds[(string)$name] = self::USER_SOURCE_CHAIN;
			}
			elseif (($return[self::USER_SOURCE_KIND_KEY] ?? null) === self::USER_SOURCE_FLAT)
			{
				$kinds[(string)$name] = self::USER_SOURCE_FLAT;
			}
		}

		return self::$userSourceReturns = $kinds;
	}

	/**
	 * A dependency is only as good as the node it is saved with: the parent must be a list of this very
	 * node, and the map must speak of the options both fields have now. Chains are out of the scope of
	 * the first version, so a parent with a dependency of its own is refused as well.
	 */
	private static function validateDependencies(ResponseFieldCollection $fields, array &$errors): void
	{
		$byId = [];
		foreach ($fields as $field)
		{
			$byId[$field->id] = $field;
		}

		$position = 0;
		foreach ($fields as $field)
		{
			$position++;

			$dependency = $field->dependency;
			if ($dependency === null)
			{
				continue;
			}

			$messageId = self::violatedDependencyRule($field, $byId);
			if ($messageId !== null)
			{
				$errors[] = self::makeError(
					$messageId,
					self::ERROR_CODE_INVALID_VALUE,
					self::PARAM_RESPONSE_FIELDS,
					['#position#' => $position],
					$field->id,
				);
			}
		}
	}

	/**
	 * @param array<string, ResponseField> $fieldsById
	 */
	private static function violatedDependencyRule(ResponseField $field, array $fieldsById): ?string
	{
		if ($field->type !== FieldType::SELECT)
		{
			return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_DEPENDENCY_CHILD_TYPE';
		}

		$dependency = $field->dependency;

		if ($dependency->fieldId === $field->id)
		{
			return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_DEPENDENCY_SELF';
		}

		$parent = $fieldsById[$dependency->fieldId] ?? null;
		if ($parent === null)
		{
			return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_DEPENDENCY_PARENT_MISSING';
		}

		if ($parent->type !== FieldType::SELECT)
		{
			return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_DEPENDENCY_PARENT_TYPE';
		}

		if ($parent->dependency !== null)
		{
			return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_DEPENDENCY_CHAIN';
		}

		$parentOptionIds = self::optionIdsOf($parent);
		$ownOptionIds = self::optionIdsOf($field);

		foreach ($dependency->map as $parentOptionId => $optionIds)
		{
			if (
				!in_array((string)$parentOptionId, $parentOptionIds, true)
				|| array_diff($optionIds, $ownOptionIds) !== []
			)
			{
				return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_DEPENDENCY_MAP_INVALID';
			}
		}

		return null;
	}

	/**
	 * @return list<string>
	 */
	private static function optionIdsOf(ResponseField $field): array
	{
		return array_map(static fn(ResponseFieldOption $option) => $option->id, $field->options);
	}

	/**
	 * A field the DTO refused names the part of the card that is wrong: the options and the dependency
	 * are edited apart from the field itself.
	 */
	private static function rejectedFieldMessageId(mixed $rawField): string
	{
		if (is_array($rawField))
		{
			if (isset($rawField['Options']) && self::hasInvalidOption($rawField['Options']))
			{
				return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_OPTION_INVALID';
			}

			if (isset($rawField['DependsOn']) && ResponseFieldDependency::tryFromArray($rawField['DependsOn']) === null)
			{
				return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_DEPENDENCY_INVALID';
			}
		}

		return 'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_INVALID';
	}

	private static function hasInvalidOption(mixed $rawOptions): bool
	{
		if (!is_array($rawOptions))
		{
			return true;
		}

		foreach ($rawOptions as $rawOption)
		{
			if (ResponseFieldOption::tryFromArray($rawOption) === null)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The options are what the list type is renderable and checkable by: Select lets any value through
	 * while they are empty, and a field of another type has nowhere to draw them.
	 */
	private static function validateFieldOptions(ResponseField $field, int $position): ?Error
	{
		$isSelect = $field->type === FieldType::SELECT;

		if ($isSelect && $field->options === [])
		{
			return self::makeError(
				'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_OPTIONS_EMPTY',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_RESPONSE_FIELDS,
				['#position#' => $position],
				$field->id,
			);
		}

		if (!$isSelect && $field->options !== [])
		{
			return self::makeError(
				'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_OPTIONS_NOT_ALLOWED',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_RESPONSE_FIELDS,
				['#position#' => $position],
				$field->id,
			);
		}

		if (count($field->options) > ResponseField::MAX_OPTIONS)
		{
			return self::makeError(
				'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_OPTIONS_LIMIT',
				self::ERROR_CODE_LIMIT_EXCEEDED,
				self::PARAM_RESPONSE_FIELDS,
				['#position#' => $position, '#limit#' => ResponseField::MAX_OPTIONS],
				$field->id,
			);
		}

		$usedOptionIds = [];
		foreach ($field->options as $option)
		{
			if (isset($usedOptionIds[$option->id]))
			{
				return self::makeError(
					'BIZPROC_TASK_NODE_ERROR_RESPONSE_FIELD_OPTION_ID_DUPLICATE',
					self::ERROR_CODE_DUPLICATE,
					self::PARAM_RESPONSE_FIELDS,
					['#position#' => $position],
					$field->id,
				);
			}

			$usedOptionIds[$option->id] = true;
		}

		return null;
	}

	private static function parseDeadline(mixed $rawDeadline, array &$errors): ?Deadline
	{
		$deadline = Deadline::tryFromArray(self::decodeStructure($rawDeadline));
		if ($deadline === null)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_DEADLINE_INVALID',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_DEADLINE,
			);
		}

		return $deadline;
	}

	/**
	 * An overdue action is mandatory for a task with a deadline and is never half-configured:
	 * auto-rejection needs an existing button as the exit, reassignment needs recipients
	 * (AC-035/AC-036).
	 */
	private static function parseOverdueAction(
		mixed $rawAction,
		?ButtonCollection $buttons,
		array &$errors,
	): ?OverdueAction
	{
		$action = self::decodeStructure($rawAction);
		$type = is_array($action) ? OverdueActionType::tryFrom((string)($action['Type'] ?? '')) : null;

		if ($type === null)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_OVERDUE_ACTION_EMPTY',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_OVERDUE_ACTION,
			);

			return null;
		}

		if ($type === OverdueActionType::AutoReject)
		{
			$buttonId = $action['ButtonId'] ?? null;
			// an unparsed button list already produced its own error: do not blame the exit button for it
			$isKnownButton = is_string($buttonId) && $buttonId !== ''
				&& ($buttons === null || $buttons->findById($buttonId) !== null)
			;

			if (!$isKnownButton)
			{
				$errors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_OVERDUE_BUTTON_UNKNOWN',
					self::ERROR_CODE_INVALID_VALUE,
					self::PARAM_OVERDUE_ACTION,
				);

				return null;
			}

			return new AutoRejectAction($buttonId);
		}

		$users = self::extractUserList($action['Users'] ?? null);
		if (!$users)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_OVERDUE_USERS_EMPTY',
				self::ERROR_CODE_REQUIRED,
				self::PARAM_OVERDUE_ACTION,
			);

			return null;
		}

		$newDeadline = null;
		if (!empty($action['NewDeadline']))
		{
			$newDeadline = Deadline::tryFromArray($action['NewDeadline']);
			if ($newDeadline === null)
			{
				$errors[] = self::makeError(
					'BIZPROC_TASK_NODE_ERROR_OVERDUE_DEADLINE_INVALID',
					self::ERROR_CODE_INVALID_VALUE,
					self::PARAM_OVERDUE_ACTION,
				);

				return null;
			}
		}

		return new ReassignAction($users, $newDeadline);
	}

	private static function parseReminders(mixed $rawReminders, array &$errors): ?ReminderPlan
	{
		$reminders = self::decodeStructure($rawReminders);
		if (empty($reminders))
		{
			return new ReminderPlan();
		}

		if (is_array($reminders) && count($reminders) > ReminderPlan::MAX_OFFSETS)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_REMINDERS_LIMIT',
				self::ERROR_CODE_LIMIT_EXCEEDED,
				self::PARAM_REMINDERS,
				['#limit#' => ReminderPlan::MAX_OFFSETS],
			);

			return null;
		}

		$plan = ReminderPlan::tryFromArray($reminders);
		if ($plan === null)
		{
			$errors[] = self::makeError(
				'BIZPROC_TASK_NODE_ERROR_REMINDERS_INVALID',
				self::ERROR_CODE_INVALID_VALUE,
				self::PARAM_REMINDERS,
			);
		}

		return $plan;
	}

	private static function isBlankValue(mixed $value): bool
	{
		return $value === null || (is_string($value) && trim($value) === '');
	}

	/**
	 * Structured properties come from the form as a JSON string and from the template as an array.
	 * Broken JSON degrades to "not set", so the caller reports the missing setting instead of the
	 * transport detail. The response fields are the exception: they tell a set but unreadable value from an
	 * empty one by the raw value (see parseResponseFields()).
	 */
	private static function decodeStructure(mixed $value): mixed
	{
		if (!is_string($value))
		{
			return $value;
		}

		if ($value === '' || !Json::validate($value))
		{
			return null;
		}

		try
		{
			return Json::decode($value);
		}
		catch (ArgumentException)
		{
			return null;
		}
	}

	/**
	 * @return list<array>
	 */
	private static function extractStructureItems(mixed $value): array
	{
		$items = self::decodeStructure($value);
		if (!is_array($items))
		{
			return [];
		}

		return array_values(array_filter($items, static fn($item) => is_array($item)));
	}

	/**
	 * Values of a multiple string property: the steps of the chain arrive this way, one string per step.
	 *
	 * @return list<string>
	 */
	private static function extractStringList(mixed $value): array
	{
		$items = [];
		foreach ((is_array($value) ? $value : [$value]) as $item)
		{
			if (is_string($item) && trim($item) !== '')
			{
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * @return list<string>
	 */
	private static function extractUserList(mixed $value): array
	{
		$users = [];
		foreach ((is_array($value) ? $value : (array)$value) as $user)
		{
			if (is_string($user) && $user !== '')
			{
				$users[] = $user;
			}
			elseif (is_int($user) && $user > 0)
			{
				$users[] = 'user_' . $user;
			}
		}

		return $users;
	}

	/**
	 * A configuration error is bound to the property of the settings panel, and an error of a response
	 * field also to the field itself (ERR-01): the card of the field is what the author fixes it in.
	 */
	private static function makeError(
		string $messageId,
		string $code,
		?string $parameter = null,
		array $replace = [],
		?string $fieldId = null,
	): Error
	{
		$customData = [];
		if ($parameter !== null)
		{
			$customData['parameter'] = $parameter;
		}

		if ($fieldId !== null)
		{
			$customData['fieldId'] = $fieldId;
		}

		return new Error(
			(string)Loc::getMessage($messageId, $replace ?: null),
			$code,
			$customData,
		);
	}

	/**
	 * The legacy transport of validateProperties() and getPropertiesDialogValues() is an array of
	 * ['code', 'message', 'parameter'] - that is what the designer save path reads. The typed errors
	 * are converted right at that boundary, so inside the activity there is one error contract only.
	 *
	 * @param array<Error> $errors
	 * @return list<array{code: string, message: string, parameter: string}>
	 */
	private static function toLegacyErrors(array $errors): array
	{
		return array_map(
			static function(Error $error)
			{
				$customData = $error->getCustomData();

				return [
					'code' => (string)$error->getCode(),
					'message' => $error->getMessage(),
					'parameter' => is_array($customData) ? (string)($customData['parameter'] ?? '') : '',
				];
			},
			$errors,
		);
	}

	private static function getCompletionRuleOptions(): array
	{
		return [
			CompletionRule::Any->value => Loc::getMessage('BIZPROC_TASK_NODE_COMPLETION_RULE_ANY'),
			CompletionRule::All->value => Loc::getMessage('BIZPROC_TASK_NODE_COMPLETION_RULE_ALL'),
			CompletionRule::Vote->value => Loc::getMessage('BIZPROC_TASK_NODE_COMPLETION_RULE_VOTE'),
		];
	}

	private static function getFieldsModeOptions(): array
	{
		return [
			FieldsMode::None->value => Loc::getMessage('BIZPROC_TASK_NODE_FIELDS_MODE_NONE'),
			FieldsMode::Custom->value => Loc::getMessage('BIZPROC_TASK_NODE_FIELDS_MODE_CUSTOM'),
		];
	}
}
