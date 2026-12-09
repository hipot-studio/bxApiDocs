<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Repository\WorkflowInstanceRepository\WorkflowInstanceRepository;
use Bitrix\Main\ArgumentException;

class ForgottenWorkflowCounterService
{
	private WorkflowInstanceRepository $repository;

	public function __construct()
	{
		$this->repository = new WorkflowInstanceRepository();
	}

	/**
	 * @param list<int> $templateIds
	 * @return array<int, int>
	 */
	public function getCountsByTemplateIds(array $templateIds): array
	{
		$counts = [];
		foreach ($templateIds as $templateId)
		{
			if (!is_int($templateId) || $templateId <= 0)
			{
				throw new ArgumentException('Template IDs must be positive integers', 'templateIds');
			}

			$counts[$templateId] = 0;
		}

		if ($counts === [])
		{
			return [];
		}

		foreach ($this->repository->getForgottenCountsByTemplateIds(array_keys($counts)) as $templateId => $count)
		{
			$counts[$templateId] = $count;
		}

		return $counts;
	}

	/**
	 * Returns a page of forgotten running instance IDs ordered by start time and ID.
	 *
	 * @param int $templateId
	 * @param int $offset
	 * @param int $limit
	 * @return list<string>
	 */
	public function getForgottenWorkflowIdsByTemplateId(int $templateId, int $offset, int $limit): array
	{
		if ($templateId <= 0)
		{
			throw new ArgumentException('Template ID must be a positive integer', 'templateId');
		}
		if ($offset < 0)
		{
			throw new ArgumentException('Offset must be non-negative', 'offset');
		}
		if ($limit <= 0)
		{
			throw new ArgumentException('Limit must be a positive integer', 'limit');
		}

		return $this->repository->getForgottenWorkflowIdsByTemplateId($templateId, $offset, $limit);
	}

	/**
	 * Keeps those of the given instance IDs that are forgotten running instances of the template.
	 *
	 * @param int $templateId
	 * @param array $workflowIds items other than non-empty strings are dropped
	 * @return list<string> IDs in the order of the input, without duplicates
	 */
	public function filterForgottenWorkflowIds(int $templateId, array $workflowIds): array
	{
		if ($templateId <= 0)
		{
			throw new ArgumentException('Template ID must be a positive integer', 'templateId');
		}

		$ids = [];
		foreach ($workflowIds as $workflowId)
		{
			if (is_string($workflowId) && $workflowId !== '')
			{
				$ids[$workflowId] = true;
			}
		}

		if ($ids === [])
		{
			return [];
		}

		$ids = array_map('strval', array_keys($ids));
		$forgotten = array_fill_keys(
			$this->repository->filterForgottenWorkflowIdsByTemplateId($templateId, $ids),
			true,
		);

		return array_values(array_filter($ids, static fn(string $id): bool => isset($forgotten[$id])));
	}
}
