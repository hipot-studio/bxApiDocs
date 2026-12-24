<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Internal\Repository\Approval\RunRepository;
use Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity\ApprovalTaskMessage;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * The way into the automation: a created approval task goes to the queue, and the analysis happens
 * there, away from the process that is executing right now.
 *
 * The listener is called for every task the portal creates, so the order of its checks is what portals
 * without the feature pay for it. The kind of the activity and the feature flag cost no query at all,
 * and the executors of a task that got past them are selected by a couple of reads for all of them at
 * once, whatever their number - the switch of an employee and the subordination of their head are asked
 * about only where a set was found. Nothing reaches the queue that the receiver would only throw away.
 *
 * The creation of the task is the only entry: a task that reaches somebody later, by a delegation or a
 * substitution, is left to that person, so no listener of those events exists. Whatever happens here,
 * the task of the process is already written - the failure is logged and swallowed.
 */
class TaskListener
{
	public const QUEUE_ID = 'approval_autoprocess_queue';

	private const APPROVE_ACTIVITY = 'ApproveActivity';
	private const LOGGER_ID = 'bizproc.approval_auto';

	public function __construct(
		private readonly AvailabilityService $availability = new AvailabilityService(),
		private readonly RuleChainProvider $chainProvider = new RuleChainProvider(),
		private readonly RunRepository $runs = new RunRepository(),
	)
	{
	}

	/**
	 * @param int $taskId
	 * @param array $fields fields the task was created with
	 */
	public static function onTaskAdd($taskId, $fields): void
	{
		(new static())->handleTaskAdd((int)$taskId, is_array($fields) ? $fields : []);
	}

	public function handleTaskAdd(int $taskId, array $fields): void
	{
		try
		{
			$this->queueTask($taskId, $fields);
		}
		catch (\Throwable $error)
		{
			$this->getLogger()?->warning(
				'Bizproc: an approval task was not queued for the automation: {message}',
				[
					'taskId' => $taskId,
					'message' => $error->getMessage(),
					'errorClass' => get_class($error),
				],
			);
		}
	}

	/**
	 * Sending the message. The only member a test replaces; everything above it is the listener itself.
	 */
	protected function send(ApprovalTaskMessage $message): void
	{
		$message->send(self::QUEUE_ID);
	}

	private function queueTask(int $taskId, array $fields): void
	{
		if (($fields['ACTIVITY'] ?? null) !== self::APPROVE_ACTIVITY)
		{
			return;
		}

		if (!$this->availability->isEnabledForPortal())
		{
			return;
		}

		$workflowId = trim((string)($fields['WORKFLOW_ID'] ?? ''));
		if ($taskId <= 0 || $workflowId === '')
		{
			return;
		}

		$userIds = $this->performersToDecideFor($fields['USERS'] ?? []);
		if (!$userIds)
		{
			return;
		}

		$this->send(new ApprovalTaskMessage($taskId, $workflowId, $userIds));
		$this->markQueued($taskId, $workflowId, $userIds);
	}

	/**
	 * The mark of the list of processes: the task waits for the automation. The message is already sent,
	 * so a failure here costs the mark alone and is logged.
	 *
	 * @param list<int> $userIds
	 */
	private function markQueued(int $taskId, string $workflowId, array $userIds): void
	{
		try
		{
			$this->runs->markQueued($taskId, $workflowId, $userIds);
		}
		catch (\Throwable $error)
		{
			$this->getLogger()?->warning(
				'Bizproc: an approval task queued for the automation was not marked as queued: {message}',
				[
					'taskId' => $taskId,
					'workflowId' => $workflowId,
					'message' => $error->getMessage(),
					'errorClass' => get_class($error),
				],
			);
		}
	}

	/**
	 * The executors of the task the automation has something to decide with, selected for all of them at
	 * once: the number of executors is bounded by nothing - a task of a department reaches everybody in
	 * it - so nothing here may cost a read per person.
	 *
	 * @return list<int>
	 */
	private function performersToDecideFor(mixed $users): array
	{
		return $this->chainProvider->usersWithChain(is_array($users) ? $users : [$users]);
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics
	 * to, and the creation of the task must not pay for the attempt. The only member of the diagnostics a
	 * test replaces.
	 */
	protected function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
