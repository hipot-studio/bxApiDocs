<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Public\Provider\TemplateAccessProvider;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ORM\Query\Query;

/**
 * The templates the health metrics of a user answer about: the automations of the new editor the user
 * may edit. Both readings take their restriction from here, so a template counted as running is the
 * same template whose starts are summed.
 *
 * The area is never enumerated as a whole: it is intersected with the templates a page asks about, and the
 * choice between an enumeration and a subquery inside that reading belongs to the filter of the
 * permissions, which for a wide area answers with a subquery of its own.
 *
 * The conditions on the type and on the system code are not part of that filter and are therefore
 * written here: the filter of an administrator is empty, and without them the metrics would take in
 * every process of the portal, the ones of the old engine included.
 *
 * The filter of the permissions is resolved once per instance: it walks the roles of the user and the
 * cache of the effective layout, and the two readings of one request must not pay for it twice - nor
 * may they disagree, should the roles change in between.
 */
final class HealthScope
{
	/** @var array<string, mixed> resolved once; see the class comment */
	private readonly array $entityFilter;

	public function __construct(?int $userId, ?TemplateAccessProvider $accessProvider = null)
	{
		$this->entityFilter = ($accessProvider ?? new TemplateAccessProvider())->getEntityFilter(
			$userId,
			PermissionDictionary::BIZPROC_TEMPLATE_EDIT,
		);
	}

	/**
	 * The asked templates the area lets in, in the ascending order of their identifiers: one reading of the
	 * table of templates restricted both by the list and by the area, so a template outside the area is left
	 * out silently and the readings that follow never see it.
	 *
	 * @param list<int> $templateIds
	 *
	 * @return list<int>
	 */
	public function filterTemplateIds(array $templateIds): array
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map('intval', $templateIds),
			static fn (int $id): bool => $id > 0,
		)));

		if (!$templateIds)
		{
			return [];
		}

		$rows = $this->query()
			->whereIn('ID', $templateIds)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	private function query(): Query
	{
		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
		;

		foreach ($this->entityFilter as $filterKey => $filterValue)
		{
			// The area may arrive as a nested ConditionTree, which an array filter cannot carry;
			// where() is a separate handler joined with AND, so the conditions above stay conjunctive
			// with the area.
			if ($filterKey === TemplateAccessProvider::SCOPE_CONDITION_KEY)
			{
				$query->where($filterValue);

				continue;
			}

			$query->addFilter($filterKey, $filterValue);
		}

		return $query;
	}
}
