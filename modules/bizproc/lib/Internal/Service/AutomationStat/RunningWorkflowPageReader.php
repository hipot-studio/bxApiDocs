<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main\ArgumentOutOfRangeException;

/**
 * A page of the running instances of a template of the area of the user, the oldest first: the very set the
 * count of the running processes counts {@see RunningInstanceCondition}. A row tells who started the process and
 * when, who executes it and whether the user may open its card; how long a process waits is not read here.
 */
final class RunningWorkflowPageReader
{
	public const PAGE_SIZE = 20;

	private readonly WorkflowListItemsBuilder $items;

	public function __construct(
		private readonly HealthScope $scope,
		int $userId,
		?WorkflowListItemsBuilder $items = null,
	)
	{
		$this->items = $items ?? new WorkflowListItemsBuilder($userId);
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
	 *         startedTime: string,
	 *         canManage: bool,
	 *         task: array{id: int, userId: int}|null,
	 *     }>,
	 *     hasNextPage: bool,
	 * }|null null for a template outside the area of the user. A page may come empty: the processes counted
	 * a moment ago may have ended since.
	 *
	 * @throws ArgumentOutOfRangeException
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

		$query = WorkflowInstanceTable::query()
			->setSelect(['ID'])
			->where('WORKFLOW_TEMPLATE_ID', $templateId)
		;
		$rows = RunningInstanceCondition::apply($query)
			->setOrder(['STARTED' => 'ASC', 'ID' => 'ASC'])
			->setOffset(($page - 1) * self::PAGE_SIZE)
			// one more than a page tells whether the next page exists
			->setLimit(self::PAGE_SIZE + 1)
			->fetchAll()
		;

		$workflowIds = array_map(static fn (array $row): string => (string)$row['ID'], $rows);
		$hasNextPage = count($workflowIds) > self::PAGE_SIZE;
		$workflowIds = array_slice($workflowIds, 0, self::PAGE_SIZE);

		return [
			'items' => $this->items->build($workflowIds, false),
			'hasNextPage' => $hasNextPage,
		];
	}
}
