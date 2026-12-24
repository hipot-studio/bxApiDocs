<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\ORM\Query\Query;

/**
 * What a running process of a template is, put on a query of the instances of processes: the count of the
 * running processes and the list of them are built on it, so the two cannot disagree.
 *
 * The row of an instance is what tells a living process from a finished one; the condition only leaves out
 * the instances that are not the work of the portal.
 */
final class RunningInstanceCondition
{
	/**
	 * @param Query $query A query of {@see \Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable} or of an
	 * entity of the same shape.
	 *
	 * @return Query The same query, narrowed.
	 */
	public static function apply(Query $query): Query
	{
		return $query
			// A debug run is not counted as a start either.
			->where('STARTED_EVENT_TYPE', '!=', \CBPDocumentEventType::Debug)
			// States marked for deletion are told apart by ENTITY alone: MODULE_ID is nullable, so
			// `MODULE_ID != 'bizproc'` would silently drop every row where it is NULL.
			->where('STATE.ENTITY', '!=', WorkflowStateTable::ZOMBIE_DOCUMENT_ID[1])
		;
	}
}
