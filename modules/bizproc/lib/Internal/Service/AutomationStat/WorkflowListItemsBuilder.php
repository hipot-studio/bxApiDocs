<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Api\Service\WorkflowAccessService;

/**
 * The rows of a page of a list of the processes of a template, as the user sees them: who started a process and
 * when, who executes it, how long it waits, whether the user may open its card and which task the row opens.
 * The document, the parameters and the variables of a process stay inside.
 */
final class WorkflowListItemsBuilder
{
	private readonly ForgottenWorkflowRowsReader $rows;

	private readonly WorkflowAccessService $access;

	private ?bool $isAdmin = null;

	public function __construct(
		private readonly int $userId,
		?ForgottenWorkflowRowsReader $rows = null,
		?WorkflowAccessService $access = null,
	)
	{
		$this->rows = $rows ?? new ForgottenWorkflowRowsReader();
		$this->access = $access ?? new WorkflowAccessService();
	}

	/**
	 * @param list<string> $workflowIds
	 * @param bool $withWaiting False leaves the waiting out of the rows, and the completed tasks are not read.
	 *
	 * @return list<array{
	 *     workflowId: string,
	 *     startedBy: array{id: int, name: string}|null,
	 *     executors: list<array{id: int, name: string}>,
	 *     waitingTime?: string,
	 *     startedTime: string,
	 *     canManage: bool,
	 *     task: array{id: int, userId: int}|null,
	 * }> in the order of the input; a process without a state is left out
	 */
	public function build(array $workflowIds, bool $withWaiting = true): array
	{
		$rows = $this->rows->read($workflowIds, null, $withWaiting);
		if (!$rows)
		{
			return [];
		}

		$manageable = array_flip($this->access->filterManageableWorkflowIds(
			array_map(static fn (array $row): ?array => $row['documentId'], $rows),
			$this->userId,
		));

		$items = [];
		foreach ($rows as $workflowId => $row)
		{
			$workflowId = (string)$workflowId;
			$canManage = isset($manageable[$workflowId]);

			$item = [
				'workflowId' => $workflowId,
				'startedBy' => $row['startedBy'],
				'executors' => $row['executors'],
			];
			if ($withWaiting)
			{
				$item['waitingTime'] = $row['waitingTime'];
			}
			$item['startedTime'] = $row['startedTime'];
			$item['canManage'] = $canManage;
			$item['task'] = $this->resolveTask($row['taskId'], $row['executors'], $canManage);

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * The task a row opens: the user's own one among its executors, or, for an administrator of the processes,
	 * the one of the first shown executor; nothing for anybody else.
	 *
	 * @param list<array{id: int, name: string}> $executors
	 *
	 * @return array{id: int, userId: int}|null
	 */
	private function resolveTask(?int $taskId, array $executors, bool $canManage): ?array
	{
		if (!$canManage || $taskId === null || $executors === [])
		{
			return null;
		}

		if (in_array($this->userId, array_column($executors, 'id'), true))
		{
			return ['id' => $taskId, 'userId' => $this->userId];
		}

		if ($this->isAdmin())
		{
			return ['id' => $taskId, 'userId' => (int)$executors[0]['id']];
		}

		return null;
	}

	/** Asked once and only when a row needs it. */
	private function isAdmin(): bool
	{
		return $this->isAdmin ??= (new \CBPWorkflowTemplateUser($this->userId))->isAdmin();
	}
}
