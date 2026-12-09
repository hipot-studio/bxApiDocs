<?php

namespace Bitrix\Bizproc\UI;

use Bitrix\Bizproc\Public\Provider\Approval\AutoDecisionProvider;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Type\DateTime;

class WorkflowUserDetailView extends WorkflowUserView
{
	private const OBSERVERS_LOGGER_ID = 'bizproc.workflow_observer';

	protected ?array $task = null;
	private int $taskId = 0;
	protected ?DateTime $modified = null;
	private ?int $observersActingUserId = null;

	public function setTaskId(int $taskId): static
	{
		$this->taskId = $taskId;

		return $this;
	}

	/**
	 * Adds the observers of the process to the payload, with the right of the acting user to edit them.
	 * The feature flag of the observers is checked by the caller.
	 * A failure to read them is logged and leaves the key out, the rest of the payload stays.
	 */
	public function withObservers(int $actingUserId): static
	{
		$this->observersActingUserId = $actingUserId;

		return $this;
	}

	public function jsonSerialize(): array
	{
		$userView = \Bitrix\Bizproc\UI\UserView::createFromId($this->userId);

		$payload = [
			'workflowId' => $this->getId(),
			'typeName' => $this->getTypeName(),
			'name' => $this->getName(),
			'description' => $this->getDescription(),
			'documentUrl' => $this->getDocumentUrl(),
			'task' => $this->extractTask() ?: null,
			'userName' => $userView?->getFullName(),
			'modified' => $this->getTime(),
			'status' => $this->getStatusText(),
			'result' => $this->getIsCompleted() ? $this->getWorkflowResult() : null,
		];

		if ($this->observersActingUserId !== null)
		{
			$observers = $this->serializeObservers($this->observersActingUserId);
			if ($observers !== null)
			{
				$payload['observers'] = $observers;
			}
		}

		return $payload;
	}

	private function serializeObservers(int $actingUserId): ?array
	{
		try
		{
			return (new WorkflowObserversView($this->getId(), $actingUserId))->jsonSerialize();
		}
		catch (\Throwable $exception)
		{
			(new LoggerFactory(alwaysReturnLogger: false))->createById(self::OBSERVERS_LOGGER_ID)?->error(
				'Reading the observers of the process {workflowId} for the card failed',
				[
					'workflowId' => $this->getId(),
					'exception' => $exception,
				]
			);

			return null;
		}
	}

	public function getTime(): string
	{
		if (is_null($this->modified))
		{
			$row = WorkflowUserTable::getByPrimary(
				['USER_ID' => $this->userId, 'WORKFLOW_ID' => $this->workflow->getId()],
				['select' => ['MODIFIED']]
			)->fetch();
			if ($row)
			{
				$this->modified = $row['MODIFIED'];
			}
		}

		return \CBPViewHelper::formatDateTime($this->modified);
	}

	public function getName(): mixed
	{
		$task = $this->extractTask();
		if ($task)
		{
			return $task['name'];
		}

		return parent::getName();
	}

	public function getDescription(): ?string
	{
		return \CBPViewHelper::prepareTaskDescription(
			\CBPHelper::convertBBtoText(
				preg_replace("|\n{3,}|", "\n\n", trim($this->getClearDescription()))
			)
		);
	}

	protected function getClearDescription(): string
	{
		$task = $this->extractTask();
		if ($task && isset($task['description']))
		{
			return (string)$task['description'];
		}

		return (string)parent::getDescription();
	}

	protected function extractTask(): ?array
	{
		if (is_null($this->task))
		{
			$this->task = $this->getFirstRunningTask() ?? [];

			if ($this->taskId > 0)
			{
				$task = $this->getTaskById($this->taskId);
				if ($task)
				{
					$this->task = $task;
				}
			}

			if (!$this->task && !$this->isWorkflowAuthorView() && $this->getCompletedTasks())
			{
				$this->task = current($this->getCompletedTasks());
			}
		}

		return $this->task;
	}

	public function getExtractedTaskId(): ?int
	{
		$task = $this->extractTask();

		return $task ? (int)$task['id'] : null;
	}

	protected function prepareTasks(array $myTasks): array
	{
		$tasks = [];
		foreach ($myTasks as $task)
		{
			$isRunning = (int)$task['STATUS'] === \CBPTaskStatus::Running;
			if ($isRunning)
			{
				$isRunning = $this->isRunningTaskUser($task);
			}

			$taskId = (int)$task['ID'];
			$tasks[] = [
				'id' => $taskId,
				'name' => html_entity_decode($task['~NAME']),
				'description' => $task['~DESCRIPTION'],
				'userId' => $this->userId,
				'status' => $task['STATUS'],
				'controls' => $isRunning ? $this->getTaskControls($task) : [],
				'isRunning' => $isRunning,
				'activityName' => $task['~ACTIVITY_NAME'] ?? '',
				'activity' => $task['~ACTIVITY'] ?? '',
				'saveVariables' => $task['~PARAMETERS']['SaveVariables'] ?? false,
				'commentRequired' => $task['~PARAMETERS']['CommentRequired'] ?? 'N',
				'delegationType' => $task['~DELEGATION_TYPE'] ?? null,
				'autoDecision' => null,
			];
		}

		return $this->fillAutoDecisions($tasks);
	}

	private function fillAutoDecisions(array $tasks): array
	{
		$doneTaskIds = [];
		foreach ($tasks as $task)
		{
			if (!$task['isRunning'])
			{
				$doneTaskIds[] = $task['id'];
			}
		}

		$decisions = (new AutoDecisionProvider())->getByTaskIds($doneTaskIds);
		foreach ($tasks as &$task)
		{
			if (!$task['isRunning'])
			{
				$task['autoDecision'] = $decisions[$task['id']][$this->userId] ?? null;
			}
		}
		unset($task);

		return $tasks;
	}
}
