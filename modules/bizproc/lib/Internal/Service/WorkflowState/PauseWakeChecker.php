<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowState;

use Bitrix\Bizproc\Activity\Enum\ResumeWorkflowQueue;
use Bitrix\Bizproc\Internal\Service\Scheduler\Messenger\Model\WorkflowResumeMessageTable;
use Bitrix\Bizproc\SchedulerEventTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main\Messenger\Internals\Storage\Db\Model\MessageStatus;
use Bitrix\Main\Type\DateTime;
use CBPActivity;
use CBPActivityExecutionStatus;

/**
 * Whether a run still has a mechanism that resumes its executing pauses: one of the run - an alive message of the
 * resume queue, an agent of the scheduler or a subscription to timeman - or a repeat event agent of a pause. How old
 * the pause is does not matter here: the grace period of a stuck pause belongs to {@see StuckPauseWorkflowDetector}.
 */
final class PauseWakeChecker
{
	private const TIMEMAN_EVENT_MODULE = 'timeman';

	/**
	 * @param array{MODIFIED?: DateTime|null, OWNER_ID?: string|null, OWNED_UNTIL?: DateTime|null} $instance
	 */
	public function hasLiveWake(string $workflowId, CBPActivity $root, array $instance): bool
	{
		if ($this->hasProcessWakeMechanism($workflowId, $instance))
		{
			return true;
		}

		foreach ($this->findExecutingPauseActivities($root) as $pauseActivity)
		{
			if ($this->hasValidWakeMechanism($workflowId, $pauseActivity, $instance))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return StuckPauseActivityInfo[]
	 */
	public function findExecutingPauseActivities(CBPActivity $activity): array
	{
		$result = [];

		foreach ($activity->walkRecursive() as $nested)
		{
			if (
				$nested->executionStatus === CBPActivityExecutionStatus::Executing
				&& in_array($nested->getType(), PauseActivityType::ALL, true)
				&& $this->isWaiting($nested)
			)
			{
				$result[] = new StuckPauseActivityInfo($nested->getName(), $nested->getType());
			}
		}

		return $result;
	}

	/** A loop is an activity that pauses only between its iterations, and not while it runs its body. */
	private function isWaiting(CBPActivity $activity): bool
	{
		return !method_exists($activity, 'isAwaitingResume') || $activity->isAwaitingResume();
	}

	/**
	 * @param array{MODIFIED?: DateTime|null, OWNER_ID?: string|null, OWNED_UNTIL?: DateTime|null} $instance
	 */
	public function hasValidWakeMechanism(
		string $workflowId,
		StuckPauseActivityInfo $pauseActivity,
		array $instance,
	): bool
	{
		return !$this->hasStaleInstanceLock($instance)
			&& $this->hasPendingRepeatEventAgent($workflowId, $pauseActivity->name)
		;
	}

	/**
	 * A wake-up of the run, read without its body.
	 *
	 * @param array{MODIFIED?: DateTime|null, OWNER_ID?: string|null, OWNED_UNTIL?: DateTime|null} $instance
	 */
	public function hasProcessWakeMechanism(string $workflowId, array $instance): bool
	{
		if ($this->hasStaleInstanceLock($instance))
		{
			return false;
		}

		// Check both transports: the workflow may have been paused before a transport switch,
		// so the wake-up may live in either the messenger queue or a b_agent record.
		return $this->hasPendingResumeMessage($workflowId, $instance)
			|| $this->hasPendingDelayAgent($workflowId)
			|| $this->hasTimemanSubscription($workflowId)
		;
	}

	public function extractEventNameFromResumePayload(string $payload): ?string
	{
		if ($payload === '')
		{
			return null;
		}

		$decoded = json_decode($payload, true);
		if (is_array($decoded) && !\CBPHelper::isEmptyValue($decoded['eventName'] ?? null))
		{
			return (string)$decoded['eventName'];
		}

		if (preg_match('/"eventName"\s*:\s*"([^"]+)"/', $payload, $matches))
		{
			return $matches[1];
		}

		return null;
	}

	/**
	 * Stale lock: foreign OWNER_ID with an expired OWNED_UNTIL.
	 * Any resume attempt via messenger/agent will keep hitting INSTANCE_LOCKED indefinitely.
	 *
	 * @param array{OWNER_ID?: string|null, OWNED_UNTIL?: DateTime|null} $instance
	 */
	private function hasStaleInstanceLock(array $instance): bool
	{
		$ownerId = $instance['OWNER_ID'] ?? null;
		if ($ownerId === null || $ownerId === '')
		{
			return false;
		}

		$ownedUntil = $instance['OWNED_UNTIL'] ?? null;
		if (!$ownedUntil instanceof DateTime)
		{
			return false;
		}

		$lockThreshold = time() - WorkflowInstanceTable::LOCKED_TIME_INTERVAL;

		return $ownedUntil->getTimestamp() < $lockThreshold;
	}

	private function hasTimemanSubscription(string $workflowId): bool
	{
		return SchedulerEventTable::query()
			->where('WORKFLOW_ID', $workflowId)
			->where('EVENT_MODULE', self::TIMEMAN_EVENT_MODULE)
			->setLimit(1)
			->fetch() !== false
		;
	}

	private function hasPendingDelayAgent(string $workflowId): bool
	{
		return $this->hasActiveAgentWithNamePrefix("CBPSchedulerService::OnAgent('" . $workflowId . "',");
	}

	private function hasPendingRepeatEventAgent(string $workflowId, string $activityName): bool
	{
		$event = SchedulerEventTable::query()
			->setSelect(['ID'])
			->where('WORKFLOW_ID', $workflowId)
			->where('HANDLER', $activityName)
			->setLimit(1)
			->fetch()
		;

		if (!$event || empty($event['ID']))
		{
			return false;
		}

		$eventId = (int)$event['ID'];

		return $this->hasActiveAgentWithNamePrefix("CBPSchedulerService::repeatEvent({$eventId},");
	}

	/**
	 * The name of an agent starts with the handler call, so the pattern is anchored left and hits
	 * ix_agent_name. CAgent::GetList escapes the value itself (ForSqlLike), so escaping it here would be
	 * applied twice; what survives escaping is the wildcard meaning of an underscore inside a name, hence
	 * the recheck of the fetched row.
	 *
	 * A found agent counts whatever its NEXT_EXEC says: an overdue schedule means a lagging ExecuteAgents
	 * (it picks exactly the rows with NEXT_EXEC <= now), not a missing wake-up mechanism. Only an
	 * inactive agent is no mechanism - the scheduler never fires it.
	 */
	private function hasActiveAgentWithNamePrefix(string $namePrefix): bool
	{
		$agentIterator = \CAgent::GetList(
			['ID' => 'DESC'],
			[
				'MODULE_ID' => 'bizproc',
				'ACTIVE' => 'Y',
				'NAME' => $namePrefix . '%',
			],
		);

		while ($agent = $agentIterator->Fetch())
		{
			if (str_starts_with((string)($agent['NAME'] ?? ''), $namePrefix))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * ITEM_ID is indexed and leaves units of rows. Any alive message of the workflow counts: a dead retry
	 * loop next to a healthy scheduled wake-up does not make the workflow stuck.
	 *
	 * @param array{MODIFIED?: DateTime|null} $instance
	 */
	private function hasPendingResumeMessage(string $workflowId, array $instance): bool
	{
		$statuses = [MessageStatus::New->value, MessageStatus::Processing->value];

		$dbResult = WorkflowResumeMessageTable::query()
			->setSelect(['AVAILABLE_AT'])
			->whereIn('QUEUE_ID', ResumeWorkflowQueue::values())
			->where('ITEM_ID', $workflowId)
			->whereIn('STATUS', $statuses)
			->exec()
		;

		while ($message = $dbResult->fetch())
		{
			if ($this->isResumeMessageAlive($message, $instance))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array{AVAILABLE_AT?: DateTime|null} $message
	 * @param array{MODIFIED?: DateTime|null} $instance
	 */
	private function isResumeMessageAlive(array $message, array $instance): bool
	{
		// An overdue schedule means a lagging queue, not a missing wake-up. A message out of retries needs
		// no check either: the broker deletes such a row instead of leaving it in the queue. A retry loop
		// over a permanently locked instance is caught earlier by the stale-lock check.
		$availableAt = $message['AVAILABLE_AT'] ?? null;
		if (!$availableAt instanceof DateTime)
		{
			return false;
		}

		return !$this->isResumeMessageStaleRelativeToInstance($availableAt, $instance);
	}

	private function isResumeMessageStaleRelativeToInstance(DateTime $availableAt, array $instance): bool
	{
		$modified = $instance['MODIFIED'] ?? null;
		if (!$modified instanceof DateTime)
		{
			return false;
		}

		return $availableAt->getTimestamp() <= $modified->getTimestamp();
	}
}
