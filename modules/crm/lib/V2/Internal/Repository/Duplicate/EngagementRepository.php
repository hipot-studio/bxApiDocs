<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\Timeline\Entity\TimelineBindingTable;
use Bitrix\Main\ORM\Fields\ExpressionField;

/**
 * How much history is attached to a record — the "lived-in" signal of
 * {@see \Bitrix\Crm\V2\Internal\Service\Duplicate\SuccessorPicker}. An activity, a comment, a
 * call and a linked record all leave a timeline entry bound to the record they happened on
 * (`b_crm_timeline_bind`), so counting those bindings is one generic proxy for "how much this
 * card has been used" that holds for every CRM entity type alike — a lead has no deals to count
 * and a smart process has no fixed notion of "activity", but every one of them keeps a timeline.
 */
final class EngagementRepository
{
	/**
	 * One grouped count for every candidate id handed in, never one query per record and never
	 * one per group.
	 *
	 * @param int[] $entityIds
	 * @return array<int, int> entityId => number of timeline entries bound to it
	 */
	public function countByEntity(int $entityTypeId, array $entityIds): array
	{
		if ($entityIds === [])
		{
			return [];
		}

		$rows = TimelineBindingTable::query()
			->addSelect('ENTITY_ID')
			->registerRuntimeField(new ExpressionField('BOUND_COUNT', 'COUNT(1)'))
			->addSelect('BOUND_COUNT')
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->whereIn('ENTITY_ID', array_values(array_unique($entityIds)))
			->addGroup('ENTITY_ID')
			->fetchAll()
		;

		$counts = [];
		foreach ($rows as $row)
		{
			$counts[(int)$row['ENTITY_ID']] = (int)$row['BOUND_COUNT'];
		}

		return $counts;
	}
}

