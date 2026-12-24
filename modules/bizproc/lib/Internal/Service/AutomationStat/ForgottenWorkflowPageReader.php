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

	private readonly WorkflowListItemsBuilder $items;

	public function __construct(
		private readonly HealthScope $scope,
		private readonly int $userId,
		?ForgottenWorkflowCounterService $counter = null,
		?ForgottenWorkflowRowsReader $rows = null,
		?WorkflowAccessService $access = null,
	)
	{
		$this->counter = $counter ?? new ForgottenWorkflowCounterService();
		$this->items = new WorkflowListItemsBuilder($this->userId, $rows, $access);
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

		$items = [];
		foreach ($this->items->build($workflowIds) as $item)
		{
			// the fields of the contract of the list of the forgotten processes, and nothing besides
			$items[] = [
				'workflowId' => $item['workflowId'],
				'startedBy' => $item['startedBy'],
				'executors' => $item['executors'],
				'waitingTime' => $item['waitingTime'],
				'canManage' => $item['canManage'],
				'task' => $item['task'],
			];
		}

		return [
			'items' => $items,
			'hasNextPage' => $hasNextPage,
		];
	}
}
