<?php

namespace Bitrix\Bizproc\UI;

use Bitrix\Bizproc\Internal\Service\TaskSuggestion\TaskSimilarityHasher;
use Bitrix\Bizproc\Workflow\WorkflowState;
use Bitrix\Main\Type\DateTime;

class WorkflowUserGridView extends WorkflowUserView
{
	private const APPROVE_ACTIVITY = 'ApproveActivity';

	protected array $usedColumns = ['PROCESS', 'MODIFIED', 'TASK_PROGRESS', 'SUMMARY', 'TASK'];
	protected ?DateTime $modified = null;

	/**
	 * Whether automatic approval applies to the process of this row: the chain of the person has a rule
	 * for its type of document. Costs queries of its own, so the list counts it for the whole page at
	 * once and hands the answer of each row over here.
	 */
	protected bool $isAutoApprovalAvailable = false;

	public function __construct(WorkflowState $workflow, int $userId, bool $isAutoApprovalAvailable = false)
	{
		parent::__construct($workflow, $userId);

		$this->isAutoApprovalAvailable = $isAutoApprovalAvailable;
	}

	public function setUsedColumns(array $columns): static
	{
		$this->usedColumns = $columns;

		return $this;
	}

	public function setModified(?DateTime $modified): static
	{
		$this->modified = $modified;

		return $this;
	}

	/**
	 * @return array{
	 *     workflowId: string,
	 *     userId: int,
	 *     isCompleted: bool,
	 *     isAutoProcessed: bool,
	 *     task: ?array,
	 *     document: array{
	 *         url: ?string,
	 *         name: ?string,
	 *     },
	 *     startedById: ?int,
	 *     name?: string,
	 *     typeName?: ?string,
	 *     description?: ?string,
	 *     modified?: ?string,
	 *     commentCnt?: int,
	 *     taskCnt?: int,
	 *     taskProgress?: WorkflowFacesView,
	 *     statusText?: ?string,
	 *     workflowResult?: ?array,
	 *     startedBy?: ?string,
	 *     overdueDate?: string,
	 *     workflowStarted?: string,
	 *     templateName?: string,
	 * }
	 */
	public function jsonSerialize(): array
	{
		$data = [
			'workflowId' => $this->getId(),
			'userId' => $this->userId,
			'isCompleted' => $this->getIsCompleted(),
			'isAutoProcessed' => $this->isAutoProcessed(),
			'task' => $this->getFirstRunningTask(),
			'document' => $this->getDocumentNameAndUrl(),
			'startedById' => $this->getAuthorId(),
		];

		if ($this->isShowProcessDescription())
		{
			$data['name'] = $this->getName();
			$data['typeName'] = $this->getTypeName();
			$data['description'] = $this->getDescription();
		}

		if ($this->isShowModifiedDate())
		{
			$data['modified'] = $this->getTime();
			$data['commentCnt'] = $this->getCommentCounter();
			$data['taskCnt'] = count($this->getTasks());
		}

		if ($this->isShowFaces())
		{
			$data['taskProgress'] = $this->getFaces();
		}

		if ($this->isShowProcessStatus())
		{
			$data['statusText'] = $this->getStatusText();
			$data['workflowResult'] = $this->getIsCompleted() ? $this->getWorkflowResult() : null;
		}

		if ($this->isShowStartedBy())
		{
			$authorView = $this->getAuthorView();
			$data['startedById'] = $authorView?->getUserId();
			$data['startedBy'] = $authorView?->getFullName();
		}

		if ($this->isShowOverdueDate())
		{
			$data['overdueDate'] = \CBPViewHelper::formatDateTime($this->getOverdueDate());
		}

		if ($this->isShowStartedDate())
		{
			$data['workflowStarted'] = \CBPViewHelper::formatDateTime($this->workflow->getStarted());
		}

		if ($this->isShowStatus())
		{
			$data['statusText'] = $this->getStatusText();
		}

		if ($this->isShowTemplateName())
		{
			$data['templateName'] = $this->workflow->getTemplate()?->fillName() ?? '';
		}

		if ($this->isShowDescription())
		{
			$data['description'] = $this->getDescription();
		}

		return $data;
	}

	/**
	 * Whether the approval tasks of this process are the ones the automation takes on. The mark means
	 * that the automation applies, not that it has already decided anything: it stands while the process
	 * runs and an approval task of it waits for the person, and goes as soon as either of the two ends.
	 *
	 * Costs no query of its own: the tasks of the person and the state of the process are read for the
	 * row anyway.
	 */
	public function isAutoProcessed(): bool
	{
		if (!$this->isAutoApprovalAvailable || $this->getIsCompleted())
		{
			return false;
		}

		foreach ($this->getTasks() as $task)
		{
			if (($task['activity'] ?? null) === self::APPROVE_ACTIVITY && ($task['isRunning'] ?? true))
			{
				return true;
			}
		}

		return false;
	}

	public function getDescription(): ?string
	{
		return \CBPViewHelper::prepareTaskDescription(
			\CBPHelper::convertBBtoText(
				preg_replace("|\n{3,}|", "\n\n", (string)parent::getDescription())
			)
		);
	}

	public function getOverdueDate(): ?DateTime
	{
		$task = $this->getFirstRunningTask();

		return $task && isset($task['overdueDate']) ? DateTime::createFromUserTime($task['overdueDate']) : null;
	}

	protected function prepareTasks(array $myTasks): array
	{
		$isRpa = $this->workflow->getModuleId() === 'rpa';
		$userId = $this->userId;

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
				'isInline' => \CBPHelper::getBool($task['IS_INLINE'] ?? null),
				'activity' => $task['ACTIVITY'] ?? null,
				'hash' => $isRunning ? $this->getTaskSimilarityHash($task) : null,
				'controls' => $isRunning ? $this->getTaskControls($task) : [],
				'overdueDate' => $task['~OVERDUE_DATE'] ?? null,
				'url' => $isRpa
					? "/rpa/task/id/$taskId/"
					: sprintf('/company/personal/bizproc/%u/?USER_ID=%u', $taskId, $userId)
				,
				'userId' => $userId,
				'isRunning' => $isRunning,
			];
		}

		return $tasks;
	}

	/**
	 * Similarity hash: tasks of one template that expect the same decision share it. Kept identical
	 * on web and mobile, so the grouping rules of both clients stay in sync.
	 */
	protected function getTaskSimilarityHash(array $task): string
	{
		return TaskSimilarityHasher::hash(
			$this->getRawTaskValues($task),
			(int)($this->workflow['WORKFLOW_TEMPLATE_ID'] ?? 0),
		);
	}

	/**
	 * The values of the row the similarity formula reads, unescaped. The server counts the same key over
	 * the raw rows of the entity, while CDBResult::GetNext() hands the grid an escaped row and keeps the
	 * original under the tilde key: an ACTIVITY_NAME holding & < > " would otherwise give a key the
	 * server never finds. A row carrying no tilde key of a field is left with the value it has.
	 */
	private function getRawTaskValues(array $task): array
	{
		foreach (['ID', 'ACTIVITY', 'ACTIVITY_NAME', 'PARAMETERS'] as $formulaField)
		{
			if (isset($task['~' . $formulaField]))
			{
				$task[$formulaField] = $task['~' . $formulaField];
			}
		}

		return $task;
	}

	protected function getTaskControls(array $task): array
	{
		$controls = \CBPDocument::getTaskControls($task, $this->userId);
		$buttons = $controls['BUTTONS'] ?? null;
		if (!empty($buttons))
		{
			foreach ($buttons as &$button)
			{
				if (!empty($button['TEXT']))
				{
					$button['TEXT'] = html_entity_decode(htmlspecialcharsback(\CBPHelper::stringify($button['TEXT'])));
				}
			}

			unset($button);
		}

		return ['buttons' => $buttons];
	}

	protected function getTime(): string
	{
		return \CBPViewHelper::formatDateTime($this->modified);
	}

	private function isShowStartedBy(): bool
	{
		return in_array('WORKFLOW_STARTED_BY', $this->usedColumns, true);
	}

	private function isShowOverdueDate(): bool
	{
		return in_array('OVERDUE_DATE', $this->usedColumns, true);
	}

	private function isShowStartedDate(): bool
	{
		return in_array('WORKFLOW_STARTED', $this->usedColumns, true);
	}

	private function isShowStatus(): bool
	{
		return in_array('WORKFLOW_STATE', $this->usedColumns, true);
	}

	private function isShowTemplateName(): bool
	{
		return in_array('WORKFLOW_TEMPLATE_NAME', $this->usedColumns, true);
	}

	private function isShowDescription(): bool
	{
		return in_array('TASK_DESCRIPTION', $this->usedColumns, true);
	}

	private function isShowProcessDescription(): bool
	{
		return in_array('PROCESS', $this->usedColumns, true);
	}

	private function isShowModifiedDate(): bool
	{
		return in_array('MODIFIED', $this->usedColumns, true);
	}

	private function isShowFaces(): bool
	{
		return (
			in_array('TASK_PROGRESS', $this->usedColumns, true)
			|| in_array('SUMMARY', $this->usedColumns, true)
		);
	}

	private function isShowProcessStatus(): bool
	{
		return in_array('TASK', $this->usedColumns, true);
	}
}
