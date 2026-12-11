<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Template;

use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\Control\TemplateDependence;
use Bitrix\Tasks\Internals\Task\Template\TemplateDependenceTable;

class RelatedTaskTemplateRepository implements RelatedTaskTemplateRepositoryInterface
{
	public function getRelatedTaskIds(int $templateId): array
	{
		return $this->getRelatedTaskIdsByTemplateIds([$templateId])[$templateId] ?? [];
	}

	public function getRelatedTaskIdsByTemplateIds(array $templateIds): array
	{
		Collection::normalizeArrayValuesByInt($templateIds, false);
		if (empty($templateIds))
		{
			return [];
		}

		$relatedTaskIdsByTemplateId = array_fill_keys($templateIds, []);
		$rows = TemplateDependenceTable::query()
			->setSelect(['TEMPLATE_ID', 'DEPENDS_ON_ID'])
			->whereIn('TEMPLATE_ID', $templateIds)
			->setOrder(['TEMPLATE_ID' => 'ASC', 'DEPENDS_ON_ID' => 'ASC'])
			->fetchAll()
		;

		foreach ($rows as $row)
		{
			$templateId = (int)$row['TEMPLATE_ID'];
			$relatedTaskId = (int)$row['DEPENDS_ON_ID'];
			if ($templateId > 0 && $relatedTaskId > 0)
			{
				$relatedTaskIdsByTemplateId[$templateId][] = $relatedTaskId;
			}
		}

		return $relatedTaskIdsByTemplateId;
	}

	public function containsRelatedTasks(int $templateId): bool
	{
		$result = TemplateDependenceTable::query()
			->setSelect([new ExpressionField('EXISTS', 1)])
			->where('TEMPLATE_ID', $templateId)
			->fetch()
		;

		return $result !== false;
	}

	public function save(int $templateId, array $relatedTaskIds, bool $useConsistency): void
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);
		if (empty($relatedTaskIds))
		{
			return;
		}

		(new TemplateDependence($templateId))->addDependencies($relatedTaskIds, $useConsistency);
	}

	public function deleteByRelatedTaskIds(
		int $templateId,
		array $relatedTaskIds,
		bool $useConsistency,
	): void
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);
		if (empty($relatedTaskIds))
		{
			return;
		}

		(new TemplateDependence($templateId))->deleteDependencies($relatedTaskIds, $useConsistency);
	}
}
