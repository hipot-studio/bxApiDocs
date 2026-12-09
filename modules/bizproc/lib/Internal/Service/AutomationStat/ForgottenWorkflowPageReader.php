<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\ForgottenWorkflowCounterService;
use Bitrix\Main\ArgumentOutOfRangeException;

/**
 * A page of the forgotten instances of a template of the area of the user, in the order of the service of the
 * forgotten processes. A row tells who started the process, who executes it and how long it waits, and whether
 * the user may open its card; the document, the parameters and the variables of a process stay inside.
 */
final class ForgottenWorkflowPageReader
{
	public const PAGE_SIZE = 20;

	private readonly ForgottenWorkflowCounterService $counter;

	private readonly ForgottenWorkflowRowsReader $rows;

	private readonly WorkflowAccessService $access;

	public function __construct(
		private readonly HealthScope $scope,
		private readonly int $userId,
		?ForgottenWorkflowCounterService $counter = null,
		?ForgottenWorkflowRowsReader $rows = null,
		?WorkflowAccessService $access = null,
	)
	{
		$this->counter = $counter ?? new ForgottenWorkflowCounterService();
		$this->rows = $rows ?? new ForgottenWorkflowRowsReader();
		$this->access = $access ?? new WorkflowAccessService();
	}

	/** The last page whose offset still fits an integer. */
	public static function getMaxPage(): int
	{
		return intdiv(PHP_INT_MAX, self::PAGE_SIZE);
	}

	/**
	 * @return array{
	 *     items: list<array{
	 *         workflowId: string,
	 *         startedBy: array{id: int, name: string}|null,
	 *         executors: list<array{id: int, name: string}>,
	 *         waitingTime: string,
	 *         canManage: bool,
	 *         task: array{id: int, userId: int}|null,
	 *     }>,
	 *     hasNextPage: bool,
	 * }|null null for a template outside the area of the user
	 */
	public function read(int $templateId, int $page): ?array
	{
		if ($page < 1 || $page > self::getMaxPage())
		{
			throw new ArgumentOutOfRangeException('page', 1, self::getMaxPage());
		}

		if ($this->scope->filterTemplateIds([$templateId]) === [])
		{
			return null;
		}

		// one more than a page tells whether the next page exists
		$workflowIds = $this->counter->getForgottenWorkflowIdsByTemplateId(
			$templateId,
			($page - 1) * self::PAGE_SIZE,
			self::PAGE_SIZE + 1,
		);
		$hasNextPage = count($workflowIds) > self::PAGE_SIZE;
		$workflowIds = array_slice($workflowIds, 0, self::PAGE_SIZE);

		$rows = $this->rows->read($workflowIds);
		$manageable = array_flip($this->access->filterManageableWorkflowIds(
			array_map(static fn (array $row): ?array => $row['documentId'], $rows),
			$this->userId,
		));

		$isAdmin = null;
		$checkAdmin = function () use (&$isAdmin): bool {
			return $isAdmin ??= (new \CBPWorkflowTemplateUser($this->userId))->isAdmin();
		};

		$items = [];
		foreach ($rows as $workflowId => $row)
		{
			$workflowId = (string)$workflowId;
			$canManage = isset($manageable[$workflowId]);
			$items[] = [
				'workflowId' => $workflowId,
				'startedBy' => $row['startedBy'],
				'executors' => $row['executors'],
				'waitingTime' => $row['waitingTime'],
				'canManage' => $canManage,
				'task' => $this->resolveTask($row['taskId'], $row['executors'], $canManage, $checkAdmin),
			];
		}

		return [
			'items' => $items,
			'hasNextPage' => $hasNextPage,
		];
	}

	/**
	 * The task a row opens: the user's own one among its executors, or, for an administrator of the processes,
	 * the one of the first shown executor; nothing for anybody else.
	 *
	 * @param list<array{id: int, name: string}> $executors
	 * @param \Closure(): bool $isAdmin
	 *
	 * @return array{id: int, userId: int}|null
	 */
	private function resolveTask(?int $taskId, array $executors, bool $canManage, \Closure $isAdmin): ?array
	{
		if (!$canManage || $taskId === null || $executors === [])
		{
			return null;
		}

		if (in_array($this->userId, array_column($executors, 'id'), true))
		{
			return ['id' => $taskId, 'userId' => $this->userId];
		}

		if ($isAdmin())
		{
			return ['id' => $taskId, 'userId' => (int)$executors[0]['id']];
		}

		return null;
	}
}
