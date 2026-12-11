<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template\Task\Add;

use Bitrix\Tasks\V2\Internal\Access\Service\TemplateAccessService;
use Bitrix\Tasks\V2\Internal\Repository\Template\SubTemplateRepositoryInterface;

final class TemplateSubtreeAccessService
{
	public function __construct(
		private readonly SubTemplateRepositoryInterface $subTemplateRepository,
		private readonly TemplateAccessService $templateAccessService,
	)
	{
	}

	public function canRead(int $userId, int $templateId, bool $includeDescendants): bool
	{
		if (!$this->templateAccessService->canRead($userId, $templateId))
		{
			return false;
		}

		if (!$includeDescendants)
		{
			return true;
		}

		$descendantIds = $this->getDescendantIds($templateId);
		if ($descendantIds === null)
		{
			return false;
		}

		$rights = $this->templateAccessService->canReadBatch($userId, $descendantIds);
		foreach ($descendantIds as $descendantId)
		{
			if (!($rights[$descendantId] ?? false))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return int[]|null Null means that the stored hierarchy is invalid.
	 */
	private function getDescendantIds(int $templateId): ?array
	{
		$visited = [$templateId => true];
		$descendantIds = [];
		$parentIds = [$templateId];

		while ($parentIds !== [])
		{
			$childrenByParent = $this->subTemplateRepository->getSubTemplateIdsByParentIds($parentIds);
			$parentIds = [];

			foreach ($childrenByParent as $children)
			{
				foreach ($children as $childId)
				{
					$childId = (int)$childId;
					if ($childId <= 0 || isset($visited[$childId]))
					{
						return null;
					}

					$visited[$childId] = true;
					$descendantIds[] = $childId;
					$parentIds[] = $childId;
				}
			}
		}

		return $descendantIds;
	}
}
