<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateSectionTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

/**
 * Whether a template of a document type is offered in a category of the document, the way the start list
 * shows it by default: the section of the template is of that category or of none, and the template either
 * lies in the section of the document type or is set to be shown in the category. A template outside the
 * section with no such setting is not shown, and neither is one whose setting is "N".
 *
 * The start list and the answer "is there a template to start" share it, so the start button cannot promise
 * a template the list then leaves out.
 */
final class StartListCategoryCondition
{
	/**
	 * @param string|null $documentSection the section of the document type, "crm|DEAL"; null leaves the
	 * template to the setting of the category alone
	 */
	public function apply(
		Query $query,
		int $categoryId,
		string $alias = 'CATEGORY',
		?string $documentSection = null,
	): ConditionTree
	{
		$sectionAlias = $alias . '_SECTION';
		$query->registerRuntimeField(
			$sectionAlias,
			new Reference(
				$sectionAlias,
				WorkflowTemplateSectionTable::class,
				Join::on('this.ID', 'ref.TEMPLATE_ID'),
				['join_type' => Join::TYPE_LEFT],
			),
		);

		$shown = $this->applyShownInCategory($query, $categoryId, $alias . '_SETTINGS');
		if ($documentSection !== null)
		{
			$shown = Query::filter()
				->logic('or')
				->where($sectionAlias . '.SECTION_ID', $documentSection)
				->where($shown)
			;
		}

		return Query::filter()
			->where($this->sectionCondition($sectionAlias, $categoryId))
			->where($shown)
		;
	}

	/**
	 * @param string $sectionAlias a relation of the query to the sections of the template
	 */
	public function sectionCondition(string $sectionAlias, int $categoryId): ConditionTree
	{
		return Query::filter()
			->logic('or')
			->where($sectionAlias . '.PATH', $categoryId)
			->whereNull($sectionAlias . '.PATH')
			->where($sectionAlias . '.PATH', '')
		;
	}

	public function applyShownInCategory(Query $query, int $categoryId, string $settingsAlias): ConditionTree
	{
		$query->registerRuntimeField(
			$settingsAlias,
			new Reference(
				$settingsAlias,
				WorkflowTemplateSettingsTable::class,
				Join::on('this.ID', 'ref.TEMPLATE_ID')
					->where('ref.NAME', WorkflowTemplateSettingsTable::SHOW_CATEGORY_PREFIX . $categoryId),
				['join_type' => Join::TYPE_LEFT],
			),
		);

		return Query::filter()->whereNot($settingsAlias . '.VALUE', 'N');
	}
}
