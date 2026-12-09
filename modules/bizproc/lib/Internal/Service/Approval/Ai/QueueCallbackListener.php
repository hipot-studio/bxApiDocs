<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Ai;

use Bitrix\AI\Result as AiResult;
use Bitrix\Bizproc\Internal\Repository\Approval\TaskStateRepository;
use Bitrix\Bizproc\Internal\Service\Approval\AvailabilityService;
use Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity\ApprovalResumeMessage;
use Bitrix\Bizproc\Internal\Service\Approval\TaskListener;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Event;
use Psr\Log\LoggerInterface;

/**
 * What the module ai reports about the job of its queue, and how a run of the approval rules that
 * stopped on a question of the model comes back to life.
 *
 * The callback arrives from outside with a hash instead of a pass, so the handler does the least it
 * possibly can: it finds the state waiting for that hash, writes the answer into it and puts a message
 * of continuation into the queue of the automation. The analysis, the journal and `doTask()` stay in the
 * receiver of that queue, where they happen under the rights of the employee and away from a request
 * nobody authorized.
 *
 * A hash of somebody else is not recognized and gets no answer: the events of the queue are sent for
 * every job of the portal, and most of them belong to other features. On a portal without the feature
 * that costs nothing at all - the flag is asked first and it is cached - and on one with it, one read of
 * one indexed column and nothing else.
 *
 * A failure - a refusal of the service, an answer nobody can read, a job that outlived its time - is the
 * same "no verdict" as an `unknown` of the model: the rule that asked gives no outcome and the run goes
 * on down the chain. Both events therefore end in the same place, and only the value of the answer
 * differs.
 *
 * The right to continue is taken by the write and not by the read before it: only a row that the answer
 * actually changed sends the message, so a second callback, a failure following a success and the
 * watchdog following both bring the run back no second time (ADR, "Повторы и опоздания"). Nothing leaves
 * this class: the queue of the module ai must not learn about the troubles of bizproc.
 */
class QueueCallbackListener
{
	/** The parameter of the event both callbacks carry: the job of the queue the answer belongs to. */
	private const PARAMETER_QUEUE = 'queue';

	private const PARAMETER_RESULT = 'result';

	private const LOGGER_ID = 'bizproc.approval_auto';

	public function __construct(
		private readonly TaskStateRepository $states = new TaskStateRepository(),
		private readonly VerdictService $verdicts = new VerdictService(),
		private readonly AvailabilityService $availability = new AvailabilityService(),
	)
	{
	}

	public static function onQueueJobExecute(Event $event): void
	{
		(new static())->handle($event, carriesAnswer: true);
	}

	public static function onQueueJobFail(Event $event): void
	{
		(new static())->handle($event, carriesAnswer: false);
	}

	public function handle(Event $event, bool $carriesAnswer): void
	{
		try
		{
			$this->takeAnswer($event, $carriesAnswer);
		}
		catch (\Throwable $error)
		{
			$this->getLogger()?->warning(
				'Bizproc: the answer of the model did not reach an interrupted approval run: {message}',
				[
					'message' => $error->getMessage(),
					'errorClass' => get_class($error),
				],
			);
		}
	}

	/**
	 * Sending the message of continuation. The only member a test replaces; everything above it is the
	 * handler itself.
	 */
	protected function send(ApprovalResumeMessage $message): void
	{
		$message->send(TaskListener::QUEUE_ID);
	}

	private function takeAnswer(Event $event, bool $carriesAnswer): void
	{
		if (!$this->availability->isEnabledForPortal())
		{
			// the events of the queue are sent for every job of the portal, and a portal without the
			// feature has no run of the rules to bring back: the flag is cached and the read is not
			return;
		}

		$hash = trim((string)$event->getParameter(self::PARAMETER_QUEUE));
		if ($hash === '')
		{
			return;
		}

		$state = $this->states->findByExpectedHash($hash);
		if ($state === null || $state->pendingFingerprint === null || $state->pendingUserId === null)
		{
			return;
		}

		$verdict = $carriesAnswer ? $this->verdictOf($event->getParameter(self::PARAMETER_RESULT)) : null;

		if (!$this->states->claimAnswer($state->taskId, $hash, $state->pendingFingerprint, $verdict))
		{
			return;
		}

		$this->send(new ApprovalResumeMessage(
			$state->taskId,
			$state->workflowId,
			$state->pendingUserId,
			$hash,
		));
	}

	/**
	 * The contract of the answer is read in one place, by the service that wrote the question: the
	 * handler owns the hash and not the words of the model.
	 */
	private function verdictOf(mixed $result): ?bool
	{
		if ($result instanceof AiResult || is_array($result) || is_string($result))
		{
			return $this->verdicts->readAnswer($result);
		}

		return null;
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics
	 * to, and the callback must not pay for the attempt.
	 */
	private function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
