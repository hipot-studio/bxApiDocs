<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Template;

interface RelatedTaskTemplateRepositoryInterface
{
	public function getRelatedTaskIds(int $templateId): array;

	/** @return array<int, int[]> templateId => relatedTaskIds */
	public function getRelatedTaskIdsByTemplateIds(array $templateIds): array;

	public function containsRelatedTasks(int $templateId): bool;

	public function save(int $templateId, array $relatedTaskIds, bool $useConsistency): void;

	public function deleteByRelatedTaskIds(
		int $templateId,
		array $relatedTaskIds,
		bool $useConsistency,
	): void;
}
