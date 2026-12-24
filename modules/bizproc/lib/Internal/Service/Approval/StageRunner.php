<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Api\Request\TaskService\DoTaskRequest;
use Bitrix\Bizproc\Api\Request\TaskService\GetUserTaskRequest;
use Bitrix\Bizproc\Api\Service\TaskAccessService;
use Bitrix\Bizproc\Api\Service\TaskService;
use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Repository\Approval\RunRepository;
use Bitrix\Bizproc\Internal\Repository\Approval\TaskStateRepository;
use Bitrix\Bizproc\Internal\Service\Approval\Ai\CallBudget;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\AiScope;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Context;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Outcome;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Resolution;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\RuleSet;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\TaskState;
use Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity\ApprovalResumeMessage;
use Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity\ApprovalTaskMessage;
use Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity\ApprovalWatchdogMessage;
use Bitrix\Bizproc\Internal\Service\Approval\Notification\AutoApprovalNotification;
use Bitrix\Bizproc\Public\Service\Approval\AutoDecisionResolution;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Entity\ProcessingParam\DelayParam;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

/**
 * One stage of the analysis of an approval task: everything one message of the queue is worth.
 *
 * The stage of the first message and the stage of a continuation are the same stage. A run is
 * interruptible - an AI condition sends its question into the queue of the module ai and the answer
 * arrives by a callback - so the analysis of one task is one or several stages, and neither of them may
 * lean on what the previous one saw. The document and the sets are read anew every time, the chain is
 * walked anew, and the only thing a stage takes from the ones before it is the answers of the state.
 *
 * Three checks of the listener are made again on every stage - the feature flag, the switch of the
 * employee, an applicable set - because a message outlives all three. A verdict adds a fourth: the task
 * still waits for this performer. It does not - the analysis is over for them, whatever the rules would
 * have said, and the row of the state moves on to the next one; the last word in the race belongs to
 * `doTask()` (ADR, "Повторы и опоздания").
 *
 * Nothing that can go wrong inside a stage leaves it: a failure is written to the log, the task stays
 * with the person it belongs to and the message is not sent again. An approval is irreversible, so a
 * doubt is always resolved towards the person.
 *
 * The state of an interrupted run is watched by bizproc itself: a message-watchdog goes into the same
 * queue with a delay that outlives the longest life a job of the queue of the module ai can have. It
 * wakes up only where that path went silent altogether, and then the automation steps away from the
 * performer it was waiting for - their task stays theirs, the analysis moves on to the next one, and the
 * row is dropped once no performer is left.
 */
class StageRunner
{
	/**
	 * The deadline of an interrupted run, in seconds. A day with room to spare, and knowingly more than
	 * the longest life a job of the queue of the module ai can have (`\Bitrix\AI\QueueJob::MAX_TTL`,
	 * 86400): by then that path has reported the fate of the job itself, so the watchdog only wakes up
	 * where it never reported anything at all (ADR Q5).
	 */
	public const WATCHDOG_DELAY = 90000;

	private const LOGGER_ID = 'bizproc.approval_auto';

	/** The reason the log gives for a run halted on a condition that had no answer. */
	private const REASON_CONDITION_FAILED = 'CONDITION_FAILED';

	private readonly RuleChainProvider $chainProvider;

	/**
	 * The performers the document is being read for: {@see self::documentOf()} asks the document for the
	 * fields their rules are written over. It keeps the signature a test replaces it by, so the performers
	 * reach it here - {@see self::documentFor()} sets them right before the call and clears them right after
	 * it, and nothing else reads or writes them.
	 *
	 * @var int[]
	 */
	private array $documentReaders = [];

	/**
	 * The performer whose outcome of the review the stage has already written: a failure after that write
	 * (the message about a taken decision) must not turn it into LEFT.
	 */
	private ?int $settledUserId = null;

	private ?HandedSetAccess $rulesOfAnyHead = null;

	/**
	 * The chain of sets is built by the same availability service the stage asks itself: both read the
	 * personal switch of every performer of the task, and two services would read the slice of the
	 * switches twice for one stage.
	 */
	public function __construct(
		private readonly AvailabilityService $availability = new AvailabilityService(),
		?RuleChainProvider $chainProvider = null,
		private readonly RuleEngine $engine = new RuleEngine(),
		private readonly TaskStateRepository $states = new TaskStateRepository(),
		private readonly AutoApprovalNotification $notifications = new AutoApprovalNotification(),
		private readonly RunRepository $runs = new RunRepository(),
	)
	{
		$this->chainProvider = $chainProvider ?? new RuleChainProvider(availability: $this->availability);
	}

	/** Whether the analysis has a stage for this message at all. */
	public static function handles(MessageInterface $message): bool
	{
		return $message instanceof ApprovalTaskMessage
			|| $message instanceof ApprovalResumeMessage
			|| $message instanceof ApprovalWatchdogMessage
		;
	}

	public function run(MessageInterface $message): void
	{
		try
		{
			$this->dispatch($message);
		}
		catch (\Throwable $error)
		{
			$this->warn('Bizproc: the automation left an approval task to its performers', $message, $error);
		}
	}

	/**
	 * Sending a message of the analysis into its own queue. The only member a test replaces; everything
	 * above it is the stage itself.
	 *
	 * @param DelayParam[] $params
	 */
	protected function send(MessageInterface $message, array $params = []): void
	{
		$message->send(TaskListener::QUEUE_ID, $params);
	}

	/**
	 * The document of the process and its type, read anew on every stage: a decision is made by the data
	 * that are true at the moment it is made, and a message of the queue may be days old
	 * (ADR, "Состояние разбора").
	 *
	 * The document service is asked for the fields the rules of the performers being read for need, when the
	 * type declares every one of them; a question to the model about the whole document adds every field the
	 * type declares rather than an empty select, which a module of CRM reads as "everything" and pays for with
	 * a read of every related entity an empty field points to. A needed field the type does not declare turns
	 * the select empty: the document is read whole, and a module that rejects an unknown field in the select
	 * is not given one. A list is taken as it is, whatever it carries.
	 *
	 * A document given as an object (a document of CRM reads each field on demand) is read for the needed
	 * fields of the type alone, and a field it does not carry reads as empty, the way it does in a list.
	 *
	 * @return array{type: DocumentComplexType, fields: array<string, mixed>}|null null for a process
	 *         that is gone and for a document that cannot be read
	 */
	protected function documentOf(string $workflowId): ?array
	{
		$documentId = \CBPStateService::getStateDocumentId($workflowId);
		if (!$documentId)
		{
			return null;
		}

		$documentType = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentType($documentId);
		if (!is_array($documentType))
		{
			return null;
		}

		$type = new DocumentComplexType(
			(string)($documentType[0] ?? ''),
			(string)($documentType[1] ?? ''),
			(string)($documentType[2] ?? ''),
		);

		['fields' => $neededFields, 'whole' => $isWhole] = $this->neededFieldsOf($type);

		$typeFields = ($isWhole || $neededFields) ? $this->typeFieldsOf($type) : [];
		$declaredFields = $this->declaredOf($neededFields, $typeFields);
		if (count($declaredFields) !== count($neededFields))
		{
			$select = [];
		}
		else
		{
			$select = $isWhole ? array_values(array_unique(array_merge($typeFields, $neededFields))) : $neededFields;
		}
		$readableFields = $isWhole ? $typeFields : $declaredFields;

		$values = $this->fieldsOf($this->loadDocument($documentId, $type, $select), $readableFields);
		if ($values === null)
		{
			return null;
		}

		return [
			'type' => $type,
			'fields' => $values,
		];
	}

	/**
	 * The document as the document service gives it: a list of fields or an object that reads them. The
	 * only member of the reading of the document a test replaces.
	 *
	 * @param string[] $select the fields needed of it, all of them when empty
	 */
	protected function loadDocument(array $documentId, DocumentComplexType $documentType, array $select = []): mixed
	{
		return \CBPRuntime::getRuntime()->getDocumentService()->getDocument(
			$documentId,
			$documentType->toArray(),
			$select,
		);
	}

	/**
	 * The fourth check, the one a verdict adds: the task still waits for this performer.
	 *
	 * An answer of the model may be days old by the time it arrives, and in between the person could
	 * have answered the task themselves or handed it on by a delegation. Neither is something the rules
	 * of a third party may overrule, so the analysis is simply over for them.
	 */
	protected function isWaitingFor(int $taskId, int $userId): bool
	{
		$task = (new TaskService(new TaskAccessService($userId)))
			->getUserTask(new GetUserTaskRequest($taskId, $userId))
			->getTask()
		;

		return $task !== null && (int)($task['USER_STATUS'] ?? -1) === \CBPTaskUserStatus::Waiting;
	}

	/**
	 * The intent goes to the log first and the decision after it: a task the service refuses leaves a
	 * record of an intent nobody acted on, while the opposite order would leave a decision nobody can
	 * explain. The journal of the process is not written here at all: the approval activity tells the
	 * decision there itself, the way it tells a manual one.
	 *
	 * The decision is taken inside the area of the automatic decision, so the approval activity knows it
	 * for the one of the automation and marks it. Only a decision whose mark is written is the one of the
	 * automation: a decision the activity threw away as a late one is not a decision, one whose mark was
	 * not written is the person's own for every reader, and one the activity did not ask about at all has
	 * no mark either (ADR, "Как признак становится известен").
	 *
	 * @return bool whether the decision of the automation was taken and marked; false for an outcome that
	 *         decides nothing, for a task the service refused and for a decision without a written mark
	 */
	protected function apply(int $taskId, string $workflowId, int $userId, Outcome $outcome): bool
	{
		$status = match ($outcome->verdict)
		{
			Outcome::APPROVE => \CBPTaskUserStatus::Yes,
			Outcome::REJECT => \CBPTaskUserStatus::No,
			default => null,
		};

		if ($status === null)
		{
			return false;
		}

		$this->logIntent($taskId, $workflowId, $userId, $outcome);

		$response = new Result();
		$resolution = AutoDecisionScope::run(
			$taskId,
			$userId,
			$status,
			function () use ($taskId, $userId, $status, &$response): void
			{
				$response = $this->doTask($taskId, $userId, $status);
			},
		);

		if (!$response->isSuccess())
		{
			// the task service owns the rights, the status of the task and the race with a person who
			// decided first, so its refusal is news and not a failure: the task simply stays where it was
			$this->getLogger()?->notice(
				'Bizproc: an approval task was not decided by the automation: {message}',
				[
					'taskId' => $taskId,
					'userId' => $userId,
					'verdict' => $outcome->verdict,
					'message' => implode('; ', $response->getErrorMessages()),
				],
			);

			return false;
		}

		if ($resolution === null)
		{
			// the task is decided, yet the activity never asked whether the decision is the automation's
			// one, so there is no mark behind it and nothing to tell the employee about
			$this->getLogger()?->warning(
				'Bizproc: an approval task was decided by the automation without a mark',
				[
					'taskId' => $taskId,
					'userId' => $userId,
					'verdict' => $outcome->verdict,
				],
			);

			return false;
		}

		if ($resolution === AutoDecisionResolution::Discard)
		{
			// the performer had already answered by the time the activity got the decision
			$this->getLogger()?->notice(
				'Bizproc: a late decision of the automation was discarded by the approval task',
				[
					'taskId' => $taskId,
					'userId' => $userId,
					'verdict' => $outcome->verdict,
				],
			);

			return false;
		}

		// a mark that failed to be written leaves a decision of the person: the service has logged the
		// failure itself
		return $resolution === AutoDecisionResolution::Automatic;
	}

	/**
	 * The decision of the task by the very service a person answers a task with. The only member of the
	 * decision a test replaces.
	 */
	protected function doTask(int $taskId, int $userId, int $status): Result
	{
		return (new TaskService(new TaskAccessService($userId)))->doTask(
			new DoTaskRequest($taskId, $userId, ['INLINE_USER_STATUS' => $status]),
		);
	}

	private function dispatch(MessageInterface $message): void
	{
		if ($message instanceof ApprovalTaskMessage)
		{
			// a task nobody has interrupted yet has no row of the state at all: it appears on the first
			// question of the run and not on every task of the queue
			$this->stage($message->taskId, $message->workflowId, $message->userIds, state: null);

			return;
		}

		if ($message instanceof ApprovalResumeMessage)
		{
			$this->resume($message);

			return;
		}

		if ($message instanceof ApprovalWatchdogMessage)
		{
			$this->watch($message);
		}
	}

	/**
	 * The answer of the model arrived and the analysis of the task goes on, from the performer the row
	 * stands on. A row that is gone, that stands on somebody else or that waits for another answer
	 * already has a stage of its own: this message is the late one and does nothing.
	 */
	private function resume(ApprovalResumeMessage $message): void
	{
		$state = $this->states->getByTask($message->taskId);
		if ($state === null || $state->pendingUserId !== $message->userId || $state->isWaiting())
		{
			return;
		}

		$this->stage($state->taskId, $state->workflowId, $state->performers, $state);
	}

	/**
	 * The path of the module ai went silent. The automation steps away from the performer it was waiting
	 * for - and only while the row still waits for that very answer, so a verdict that arrived in time
	 * is left alone - and the analysis goes on with the performers after them.
	 *
	 * The chain of the stuck performer is not continued: what broke is the mechanism that was supposed
	 * to report the breakage, and their task is left to them.
	 */
	private function watch(ApprovalWatchdogMessage $message): void
	{
		// the message does not carry the process, and the row may go away with the retreat
		$workflowId = $this->states->getByTask($message->taskId)?->workflowId ?? '';

		if (!$this->states->retreatFrom($message->taskId, $message->userId, $message->hash))
		{
			return;
		}

		$this->settle($message->taskId, $workflowId, $message->userId, RunRepository::LEFT);

		$state = $this->states->getByTask($message->taskId);
		if ($state === null)
		{
			// the stuck performer was the last one the run had: the row went away with them
			return;
		}

		$this->stage($state->taskId, $state->workflowId, $state->performers, $state);
	}

	/**
	 * @param int[] $performers the performers the run has yet to pass, in order
	 * @param TaskState|null $state the state of the task, for a run that already has a row: the answers
	 *        of the previous stages are read from it, and the hand-over of a finished performer is
	 *        written to it
	 */
	private function stage(int $taskId, string $workflowId, array $performers, ?TaskState $state): void
	{
		$performers = $this->performersOf($performers);

		if ($taskId <= 0 || !$performers)
		{
			return;
		}

		if (!$this->availability->isEnabledForPortal())
		{
			// the run is over and nothing will bring it back: the message that carried it is spent, the
			// answer it waited for is claimed, and a row nobody waits for would stay in the table for good
			$this->drop($taskId, $state);
			$this->leave($taskId, $workflowId, $performers);

			return;
		}

		if ($state === null)
		{
			// the first message of a task carries every executor of it, and their number is bounded by
			// nothing: the ones the automation has nothing to decide for are selected away by a couple of
			// reads instead of a chain of sets read for each of them. A run that already has a row keeps
			// its performers as they are - the row hands the run from one to the next, and a performer
			// dropped out of the middle would leave it standing where nobody is going to move it
			$selected = $this->chainProvider->usersWithChain($performers);
			$this->leave($taskId, $workflowId, array_diff($performers, $selected));

			$performers = array_values($selected);
			if (!$performers)
			{
				return;
			}
		}

		// the sets of the stage are read by one batch per portion of its performers: the set a head handed
		// to the department is one set for the portion, and the memory is bounded by the portion
		$this->chainProvider->rememberPerformers($performers);
		$this->availability->rememberUserSwitches($performers);

		// the document is read by the same portions: the fields of a portion are collected out of the sets
		// the provider holds for it anyway, so each portion of the sets is read once for the whole stage.
		// A stage of one portion reads the document once, as before
		$portionSize = RuleChainProvider::PERFORMERS_PORTION;
		$portions = array_chunk($performers, $portionSize);

		$document = $this->documentFor($workflowId, $portions[0]);
		if ($document === null)
		{
			// the process is gone or its document cannot be read: nothing is left to decide by, and the
			// row of a run that will not come back is dropped for the same reason as above
			$this->drop($taskId, $state);
			$this->leave($taskId, $workflowId, $performers);

			return;
		}

		// one budget for the whole stage: three calls belong to the task and are shared by every
		// performer of it, and until the row of the state exists there is nothing else to keep the count
		// in - a budget per performer would make a task of five people cost fifteen questions
		// (ADR, "Лимит обращений")
		$budget = new CallBudget($taskId, $state?->aiCalls ?? 0, $this->states);

		foreach ($performers as $position => $userId)
		{
			if ($position > 0 && $position % $portionSize === 0)
			{
				$document = $this->documentFor($workflowId, $portions[intdiv($position, $portionSize)]);
				if ($document === null)
				{
					// the document went away in the middle of the stage: nothing is left to decide by for
					// the performers after this point either
					$this->drop($taskId, $state);
					$this->leave($taskId, $workflowId, array_slice($performers, $position));

					return;
				}
			}

			// one employee at a time: a set of rules that breaks belongs to its owner and must not take
			// the decision of the other performers of the same task with it
			$this->settledUserId = null;
			try
			{
				$context = new Context($document['type'], $userId, $taskId, $state, $budget);
				$resolution = $this->runFor($userId, $taskId, $workflowId, $document['fields'], $context);

				if ($resolution->pending !== null)
				{
					$this->interrupt(
						$taskId,
						$workflowId,
						array_slice($performers, $position),
						$context,
						$resolution,
					);

					// the stage ends on the question the queue accepted: there is nothing left to decide
					// by, and the performers after this one are analysed once the answer brings the run
					// back
					return;
				}
			}
			catch (\Throwable $error)
			{
				$this->warnAbout(
					'Bizproc: the automation left an approval task to its performer',
					$taskId,
					$workflowId,
					$error,
				);

				if ($this->settledUserId !== $userId)
				{
					$this->settle($taskId, $workflowId, $userId, RunRepository::LEFT);
				}
			}

			// the analysis is over for this performer, whatever came of it: the row hands the run to the
			// next one and is dropped once none is left
			if ($state !== null)
			{
				$this->states->retreatFrom($taskId, $userId, null);
			}
		}
	}

	/**
	 * The document read for the fields the rules of the given performers need, through
	 * {@see self::documentOf()}: the one place the performers it reads for are handed to it.
	 *
	 * @param int[] $performers
	 * @return array{type: DocumentComplexType, fields: array<string, mixed>}|null
	 */
	private function documentFor(string $workflowId, array $performers): ?array
	{
		$this->documentReaders = $performers;

		try
		{
			return $this->documentOf($workflowId);
		}
		finally
		{
			$this->documentReaders = [];
		}
	}

	/**
	 * The rules of one employee for one task: the outcome is applied on the spot, and what comes back is
	 * what the walk came to - the question the run stopped on, if it stopped at all, and the answers it
	 * received on the way.
	 *
	 * @param array<string, mixed> $document the fields of the document as the document service gives them
	 */
	private function runFor(
		int $userId,
		int $taskId,
		string $workflowId,
		array $document,
		Context $context,
	): Resolution
	{
		if (!$this->availability->isEnabledForUser($userId))
		{
			return $this->left($taskId, $workflowId, $userId);
		}

		$chain = $this->chainProvider->getChain($userId);
		if (!$chain)
		{
			return $this->left($taskId, $workflowId, $userId);
		}

		if (!$this->isWaitingFor($taskId, $userId))
		{
			return $this->left($taskId, $workflowId, $userId);
		}

		// a chain without a rule for the type has nothing to say about the task at all: that is not
		// "no rule matched", which the list of processes tells the employee about. The right of a head to
		// the type stays with the engine, which asks it of its own access service
		if (!(new RuleChainCoverage($chain, $this->rulesOfAnyHead()))->covers($context->documentType))
		{
			return $this->left($taskId, $workflowId, $userId);
		}

		$resolution = $this->engine->resolve($chain, $document, $context);

		if ($resolution->failure !== null && $resolution->outcome !== null)
		{
			$this->reportHalt($taskId, $workflowId, $userId, $resolution->outcome, $resolution->failure);
		}

		if ($resolution->pending !== null)
		{
			// the task goes on waiting for the automation until the answer brings the run back
			return $resolution;
		}

		if ($resolution->failure !== null)
		{
			$this->settle($taskId, $workflowId, $userId, RunRepository::LEFT);
		}
		elseif ($resolution->outcome === null)
		{
			$this->settle($taskId, $workflowId, $userId, RunRepository::NO_MATCH);
		}
		elseif ($resolution->outcome->isManual())
		{
			$this->settle($taskId, $workflowId, $userId, RunRepository::MANUAL);
		}
		else
		{
			$this->decide($taskId, $workflowId, $userId, $resolution->outcome);
		}

		return $resolution;
	}

	/**
	 * The decision and the message about it, in that order and only in it: the employee is told about a
	 * decision that was taken, and a task the service refused leaves nothing to tell about. The outcome
	 * "leave this one to me" never reaches here - the automation did nothing on their behalf, and the
	 * task they will see anyway (ADR, "Уведомление сотрудника").
	 *
	 * The message is silenced by the switch of the employee the decision was taken for, whoever the set
	 * that gave it belongs to: their own or the one their head handed them.
	 */
	private function decide(int $taskId, string $workflowId, int $userId, Outcome $outcome): void
	{
		if (!$this->apply($taskId, $workflowId, $userId, $outcome))
		{
			$this->settle($taskId, $workflowId, $userId, RunRepository::LEFT);

			return;
		}

		// the mark of the decision is kept by the table of automatic decisions
		$this->forgetRun($taskId, $userId);

		if ($this->availability->isNotifyEnabled($userId))
		{
			$this->notifications->send($userId, $workflowId, $taskId, $outcome);
		}
	}

	/**
	 * Taking the wait of the question just sent: the state of the task keeps what the run has to come
	 * back to, and the watchdog keeps the time.
	 *
	 * The call the question cost is not counted here - the engine counted it when it sent the question -
	 * but it is written with the row: until the row exists the budget of the task lives in the memory of
	 * the stage alone, and a row opened with a zero would give the next stage three questions the task
	 * has already spent (ADR, "Лимит обращений").
	 *
	 * The answers the stage received itself go into the row with it: a verdict that came back without
	 * the queue is an answer like any other, and the next stage would otherwise ask its question again.
	 *
	 * The hand-over is conditional, and only the write that changed the row sends the watchdog: a row
	 * that is already waiting has a stage of its own on the way.
	 *
	 * @param int[] $remaining the performers the run has yet to pass, the interrupted one first
	 */
	private function interrupt(
		int $taskId,
		string $workflowId,
		array $remaining,
		Context $context,
		Resolution $resolution,
	): void
	{
		$question = $resolution->pending;
		if ($question === null || $question->hash === '')
		{
			// a question with no job of the queue behind it is nothing to wait for, and nothing will bring
			// the run back to the performer
			$this->settle($taskId, $workflowId, $context->userId, RunRepository::LEFT);

			return;
		}

		$this->states->open($taskId, $workflowId, $remaining, $context->budget->spent());
		$this->states->rememberAnswers($taskId, $resolution->answers);

		$waitUntil = DateTime::createFromTimestamp(time() + self::WATCHDOG_DELAY);

		if (!$this->states->markAsked(
			$taskId,
			$question->userId,
			$question->hash,
			$question->fingerprint,
			$waitUntil,
		))
		{
			return;
		}

		$this->send(
			new ApprovalWatchdogMessage($taskId, $question->userId, $question->hash),
			[new DelayParam(self::WATCHDOG_DELAY)],
		);
	}

	/**
	 * Drops the row of a run that ends here for good. A run that has no row leaves nothing behind
	 * anyway, and a stage that never opened one has nothing to drop.
	 */
	private function drop(int $taskId, ?TaskState $state): void
	{
		if ($state !== null)
		{
			$this->states->close($taskId);
		}
	}

	/**
	 * The access of the coverage check: it asks the types of the rules alone, a set handed by a head is
	 * taken by the types of its rules, and the engine answers for the right of the head.
	 */
	private function rulesOfAnyHead(): HandedSetAccess
	{
		return $this->rulesOfAnyHead ??= new class extends HandedSetAccess {
			public function allowsDocumentType(RuleSet $set, DocumentComplexType $documentType): bool
			{
				return true;
			}
		};
	}

	/**
	 * The review is over for the performer without an outcome the list of processes tells about.
	 */
	private function left(int $taskId, string $workflowId, int $userId): Resolution
	{
		$this->settle($taskId, $workflowId, $userId, RunRepository::LEFT);

		return Resolution::none();
	}

	/**
	 * The review is over for many performers at once: their number is bounded by nothing, so the outcome is
	 * written by portions instead of a query per performer. A failure costs the outcome alone and is logged.
	 *
	 * @param int[] $userIds
	 */
	private function leave(int $taskId, string $workflowId, array $userIds): void
	{
		if (!$userIds)
		{
			return;
		}

		try
		{
			$this->runs->settleAll($taskId, $workflowId, $userIds, RunRepository::LEFT);
		}
		catch (\Throwable $error)
		{
			$this->warnAboutRun(
				$taskId,
				$workflowId,
				(int)reset($userIds),
				RunRepository::LEFT,
				$error,
				count($userIds),
			);
		}
	}

	/**
	 * The outcome of the review for the list of processes. It never stops the stage: a failure costs the
	 * outcome alone and is logged.
	 */
	private function settle(int $taskId, string $workflowId, int $userId, string $status): void
	{
		$this->settledUserId = $userId;

		try
		{
			$this->runs->settle($taskId, $workflowId, $userId, $status);
		}
		catch (\Throwable $error)
		{
			$this->warnAboutRun($taskId, $workflowId, $userId, $status, $error);
		}
	}

	private function forgetRun(int $taskId, int $userId): void
	{
		$this->settledUserId = $userId;

		try
		{
			$this->runs->forget($taskId, $userId);
		}
		catch (\Throwable $error)
		{
			$this->warnAboutRun($taskId, '', $userId, 'FORGET', $error);
		}
	}

	/**
	 * @param int $userCount the performers the write was for: the first of them is named by $userId
	 */
	private function warnAboutRun(
		int $taskId,
		string $workflowId,
		int $userId,
		string $status,
		\Throwable $error,
		int $userCount = 1,
	): void
	{
		$this->getLogger()?->warning(
			'Bizproc: the outcome of the review of an approval task was not written: {message}',
			[
				'taskId' => $taskId,
				'workflowId' => $workflowId,
				'userId' => $userId,
				'userCount' => $userCount,
				'status' => $status,
				'message' => $error->getMessage(),
				'errorClass' => get_class($error),
			],
		);
	}

	/**
	 * A run halted on a condition that had no answer decides nothing, yet the task that stays with the
	 * person has to be explained: the log names the rule, the reason and the failure itself.
	 */
	private function reportHalt(int $taskId, string $workflowId, int $userId, Outcome $outcome, string $failure): void
	{
		$this->getLogger()?->warning(
			'Bizproc: a condition of an approval rule had no answer, the task is left to its performer: {message}',
			[
				'verdict' => $outcome->verdict,
				'setId' => $outcome->setId,
				'ruleId' => $outcome->ruleId,
				'taskId' => $taskId,
				'reason' => self::REASON_CONDITION_FAILED,
				'workflowId' => $workflowId,
				'userId' => $userId,
				'message' => $failure,
			],
		);
	}

	/** The decision the automation is about to take, and the rule that gave it. */
	private function logIntent(int $taskId, string $workflowId, int $userId, Outcome $outcome): void
	{
		$this->getLogger()?->notice(
			'Bizproc: the automation decides an approval task: {verdict} by the rule {ruleId}',
			[
				'verdict' => $outcome->verdict,
				'setId' => $outcome->setId,
				'ruleId' => $outcome->ruleId,
				'taskId' => $taskId,
				'workflowId' => $workflowId,
				'userId' => $userId,
			],
		);
	}

	/**
	 * The fields of a document as a list: a list is taken as it is, and an object is asked for the given
	 * fields alone - a field it does not carry reads as null.
	 *
	 * @param string[] $needed
	 * @return array<string, mixed>|null null for what is neither a list nor an object that reads its fields
	 */
	private function fieldsOf(mixed $document, array $needed): ?array
	{
		if (is_array($document))
		{
			return $document;
		}

		if ($document instanceof \ArrayAccess)
		{
			$fields = [];
			foreach ($needed as $field)
			{
				$fields[$field] = $document[$field] ?? null;
			}

			return $fields;
		}

		if ($document instanceof \Traversable)
		{
			$values = iterator_to_array($document);

			$fields = [];
			foreach ($needed as $field)
			{
				$fields[$field] = $values[$field] ?? null;
			}

			return $fields;
		}

		return null;
	}

	/**
	 * The fields the conditions of the chains of the performers being read for are written over, the sets a
	 * head handed them included; a rule limited to another document type is skipped, as the engine skips it.
	 *
	 * The performers are those of one portion of the provider, so their chains are the ones the provider
	 * holds for the walk of that portion and are not read again by it.
	 *
	 * @return array{fields: string[], whole: bool} the fields, and whether a question to the model is about
	 *         the whole document
	 */
	private function neededFieldsOf(DocumentComplexType $type): array
	{
		$needed = [];
		$isWhole = false;

		foreach ($this->documentReaders as $userId)
		{
			try
			{
				$chain = $this->chainProvider->getChain($userId);
			}
			catch (\Throwable)
			{
				// the failure is the run of this performer to report: it reads the chain itself
				continue;
			}

			foreach ($chain as $set)
			{
				foreach ($set->rules as $rule)
				{
					if ($rule->documentType !== null && $rule->documentType !== $type->getKey())
					{
						continue;
					}

					foreach ($rule->groups as $group)
					{
						foreach ($group->conditions as $condition)
						{
							if (!$condition->isAi())
							{
								$needed[$condition->field] = true;

								continue;
							}

							if ($condition->scope !== AiScope::FIELDS)
							{
								$isWhole = true;

								continue;
							}

							foreach ($condition->fields as $field)
							{
								$needed[(string)$field] = true;
							}
						}
					}
				}
			}
		}

		unset($needed['']);

		return [
			'fields' => array_map('strval', array_keys($needed)),
			'whole' => $isWhole,
		];
	}

	/**
	 * @param string[] $fields
	 * @param string[] $typeFields the fields the document type declares
	 * @return string[] the given fields the document type declares
	 */
	private function declaredOf(array $fields, array $typeFields): array
	{
		if (!$fields)
		{
			return [];
		}

		$declared = array_flip($typeFields);

		return array_values(array_filter($fields, static fn(string $field): bool => isset($declared[$field])));
	}

	/**
	 * @return string[] the fields the document type declares, none for a type whose fields cannot be read
	 */
	private function typeFieldsOf(DocumentComplexType $type): array
	{
		try
		{
			$fields = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($type->toArray());
		}
		catch (\Throwable)
		{
			$fields = null;
		}

		return is_array($fields) ? array_map('strval', array_keys($fields)) : [];
	}

	/**
	 * @param int[] $userIds
	 * @return list<int>
	 */
	private function performersOf(array $userIds): array
	{
		// the executors of a task are bounded by nothing, so the ones already seen are kept as keys: a
		// scan of what is collected would cost the square of the list
		$performers = [];

		foreach ($userIds as $user)
		{
			$userId = (int)$user;
			if ($userId > 0)
			{
				$performers[$userId] = true;
			}
		}

		return array_keys($performers);
	}

	private function warn(string $text, MessageInterface $message, \Throwable $error): void
	{
		$taskId = match (true)
		{
			$message instanceof ApprovalTaskMessage,
			$message instanceof ApprovalResumeMessage,
			$message instanceof ApprovalWatchdogMessage => $message->taskId,
			default => 0,
		};

		$workflowId = match (true)
		{
			$message instanceof ApprovalTaskMessage,
			$message instanceof ApprovalResumeMessage => $message->workflowId,
			default => '',
		};

		$this->warnAbout($text, $taskId, $workflowId, $error);
	}

	private function warnAbout(string $text, int $taskId, string $workflowId, \Throwable $error): void
	{
		$this->getLogger()?->warning(
			$text . ': {message}',
			[
				'taskId' => $taskId,
				'workflowId' => $workflowId,
				'message' => $error->getMessage(),
				'errorClass' => get_class($error),
			],
		);
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics
	 * to, and the analysis must not pay for the attempt. The only member of the diagnostics a test
	 * replaces.
	 */
	protected function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
