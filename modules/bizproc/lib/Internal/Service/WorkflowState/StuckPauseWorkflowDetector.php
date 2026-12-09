<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowState;

use Bitrix\Bizproc\Activity\Enum\ResumeWorkflowQueue;
use Bitrix\Bizproc\Exception\EmptyWorkflowInstanceException;
use Bitrix\Bizproc\Internal\Service\Scheduler\Messenger\Model\WorkflowResumeMessageTable;
use Bitrix\Bizproc\SchedulerEventTable;
use Bitrix\Bizproc\Service\Entity\TrackingTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Messenger\Internals\Storage\Db\Model\MessageStatus;
use Bitrix\Main\Type\DateTime;
use CBPActivity;
use CBPActivityExecutionStatus;
use CBPWorkflowPersister;

class StuckPauseWorkflowDetector
{
	public const DEFAULT_GRACE_DAYS = 7;

	/** @var array<int, array|null> */
	private array $templateCache = [];

	private readonly PauseWakeChecker $pauseWakeChecker;

	public function __construct(?PauseWakeChecker $pauseWakeChecker = null)
	{
		$this->pauseWakeChecker = $pauseWakeChecker ?? new PauseWakeChecker();
	}

	public function isStuck(string $workflowId): bool
	{
		$instance = WorkflowInstanceTable::query()
			->setSelect(['ID', 'MODIFIED', 'STATUS', 'OWNER_ID', 'OWNED_UNTIL', 'WORKFLOW_TEMPLATE_ID'])
			->where('ID', $workflowId)
			->fetch()
		;

		if (!$instance)
		{
			return false;
		}

		if (!$this->isInstanceStale($instance))
		{
			return false;
		}

		if ($this->pauseWakeChecker->hasProcessWakeMechanism($workflowId, $instance))
		{
			return false;
		}

		try
		{
			$rootActivity = CBPWorkflowPersister::getPersister()->loadWorkflow($workflowId, true);
		}
		catch (EmptyWorkflowInstanceException)
		{
			return $this->isStuckStalePauseWithoutWorkflow($workflowId, $instance);
		}
		catch (\Throwable)
		{
			return false;
		}

		$pauseActivities = $this->findExecutingPauseActivities($rootActivity);

		if ($pauseActivities === [])
		{
			return false;
		}

		foreach ($pauseActivities as $pauseActivity)
		{
			if ($this->hasValidWakeMechanism($workflowId, $pauseActivity, $instance))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return StuckPauseActivityInfo[]
	 */
	public function findExecutingPauseActivities(CBPActivity $activity): array
	{
		return $this->pauseWakeChecker->findExecutingPauseActivities($activity);
	}

	private function isInstanceStale(array $instance): bool
	{
		$modified = $instance['MODIFIED'] ?? null;
		if (!$modified instanceof DateTime)
		{
			return false;
		}

		if ($modified->getTimestamp() >= $this->getStaleModifiedThreshold())
		{
			return false;
		}

		$ownedUntil = $instance['OWNED_UNTIL'] ?? null;
		if ($ownedUntil instanceof DateTime)
		{
			$lockThreshold = time() - WorkflowInstanceTable::LOCKED_TIME_INTERVAL;

			return $ownedUntil->getTimestamp() < $lockThreshold;
		}

		return (int)($instance['STATUS'] ?? 0) === \CBPWorkflowStatus::Suspended;
	}

	private function hasValidWakeMechanism(
		string $workflowId,
		StuckPauseActivityInfo $pauseActivity,
		array $instance,
	): bool
	{
		return $this->pauseWakeChecker->hasValidWakeMechanism($workflowId, $pauseActivity, $instance);
	}

	private function getStaleModifiedThreshold(): int
	{
		$graceDays = max(1, (int)Option::get('bizproc', 'clear_stuck_pause_grace_days', self::DEFAULT_GRACE_DAYS));

		return time() - $graceDays * 86400;
	}

	/**
	 * @param array{
	 *     MODIFIED?: DateTime|null,
	 *     STATUS?: int|null,
	 *     OWNER_ID?: string|null,
	 *     OWNED_UNTIL?: DateTime|null,
	 *     WORKFLOW_TEMPLATE_ID?: int|string|null,
	 * } $instance
	 */
	private function isStuckStalePauseWithoutWorkflow(string $workflowId, array $instance): bool
	{
		$pauseActivities = $this->resolvePauseActivitiesFromExternalSignals(
			$workflowId,
			(int)($instance['WORKFLOW_TEMPLATE_ID'] ?? 0),
		);
		if ($pauseActivities === [])
		{
			return false;
		}

		foreach ($pauseActivities as $pauseActivity)
		{
			if ($this->hasValidWakeMechanism($workflowId, $pauseActivity, $instance))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return StuckPauseActivityInfo[]
	 */
	private function resolvePauseActivitiesFromExternalSignals(string $workflowId, int $templateId): array
	{
		$candidateNames = array_unique(array_merge(
			$this->collectEventNamesFromResumeMessages($workflowId),
			$this->collectEventNamesFromSchedulerHandlers($workflowId),
			$this->collectEventNamesFromDelayAgents($workflowId),
			$this->collectEventNamesFromExecutingTracking($workflowId),
		));

		$result = [];
		foreach ($candidateNames as $activityName)
		{
			if ($activityName === '')
			{
				continue;
			}

			$type = $this->resolvePauseActivityType($templateId, $activityName);
			if ($type === null)
			{
				continue;
			}

			$result[] = new StuckPauseActivityInfo($activityName, $type);
		}

		return $result;
	}

	/**
	 * @return string[]
	 */
	private function collectEventNamesFromResumeMessages(string $workflowId): array
	{
		$statuses = [MessageStatus::New->value, MessageStatus::Processing->value];

		$result = [];

		$dbResult = WorkflowResumeMessageTable::query()
			->setSelect(['PAYLOAD'])
			->whereIn('QUEUE_ID', ResumeWorkflowQueue::values())
			->where('ITEM_ID', $workflowId)
			->whereIn('STATUS', $statuses)
			->exec()
		;

		while ($message = $dbResult->fetch())
		{
			$payload = (string)($message['PAYLOAD'] ?? '');
			$eventName = $this->pauseWakeChecker->extractEventNameFromResumePayload($payload);
			if ($eventName !== null)
			{
				$result[] = $eventName;
			}
		}

		return $result;
	}

	/**
	 * @return string[]
	 */
	private function collectEventNamesFromSchedulerHandlers(string $workflowId): array
	{
		$dbResult = SchedulerEventTable::query()
			->setSelect(['HANDLER'])
			->where('WORKFLOW_ID', $workflowId)
			->exec()
		;

		$result = [];
		while ($row = $dbResult->fetch())
		{
			$handler = (string)($row['HANDLER'] ?? '');
			if ($handler !== '')
			{
				$result[] = $handler;
			}
		}

		return $result;
	}

	/**
	 * @return string[]
	 */
	private function collectEventNamesFromDelayAgents(string $workflowId): array
	{
		$result = [];
		$namePrefix = "CBPSchedulerService::OnAgent('" . $workflowId . "', '";
		$agentIterator = \CAgent::GetList(
			['ID' => 'DESC'],
			[
				'MODULE_ID' => 'bizproc',
				'NAME' => $namePrefix . '%',
			],
		);

		while ($agent = $agentIterator->Fetch())
		{
			$agentName = (string)($agent['NAME'] ?? '');
			$eventName = str_starts_with($agentName, $namePrefix)
				? $this->extractEventNameFromOnAgent($agentName)
				: null
			;

			if ($eventName !== null)
			{
				$result[] = $eventName;
			}
		}

		return $result;
	}

	/**
	 * @return string[]
	 */
	private function collectEventNamesFromExecutingTracking(string $workflowId): array
	{
		$rows = TrackingTable::query()
			->setSelect(['ACTION_NAME'])
			->where('WORKFLOW_ID', $workflowId)
			->where('EXECUTION_STATUS', CBPActivityExecutionStatus::Executing)
			->exec()
		;

		$result = [];
		while ($row = $rows->fetch())
		{
			$actionName = (string)($row['ACTION_NAME'] ?? '');
			if ($actionName !== '')
			{
				$result[] = $actionName;
			}
		}

		return $result;
	}

	private function resolvePauseActivityType(int $templateId, string $activityName): ?string
	{
		$template = $this->loadWorkflowTemplate($templateId);
		if ($template === null)
		{
			return null;
		}

		$activity = \CBPWorkflowTemplateLoader::FindActivityByName($template, $activityName);
		if (!is_array($activity))
		{
			return null;
		}

		$type = (string)($activity['Type'] ?? '');
		if (!in_array($type, PauseActivityType::ALL, true))
		{
			return null;
		}

		return $type;
	}

	private function loadWorkflowTemplate(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		if (array_key_exists($templateId, $this->templateCache))
		{
			return $this->templateCache[$templateId];
		}

		$iterator = \CBPWorkflowTemplateLoader::GetList(
			[],
			['ID' => $templateId],
			false,
			false,
			['TEMPLATE'],
		);
		$row = $iterator->Fetch();
		$template = is_array($row['TEMPLATE'] ?? null) ? $row['TEMPLATE'] : null;
		$this->templateCache[$templateId] = $template;

		return $template;
	}

	private function extractEventNameFromOnAgent(string $agentName): ?string
	{
		if (preg_match("/OnAgent\\('[^']+',\\s*'([^']+)'/", $agentName, $matches))
		{
			return $matches[1];
		}

		return null;
	}
}
