<?php

namespace Bitrix\Crm\Timeline\Rest\HistoryItem;

use Bitrix\Crm\Timeline\Entity\TimelineBindingTable;
use Bitrix\Crm\Timeline\Entity\TimelineTable;
use Bitrix\Crm\Timeline\TimelineType;
use Bitrix\Crm\Traits\Singleton;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

final class ItemListQueries
{
	use Singleton;

	private const SETTINGS_AS_TEXT = 'SETTINGS_TEXT';

	/**
	 * @param array<int, array<string, mixed>> $closedChanges the changes left out of the list, of the page and
	 * of its counter alike ({@see LegacyHistoryGuard::closedChangesOfList()})
	 */
	public function queryTimelineIdsByFilter(ListParams\Params $listParams, array $closedChanges = []): array
	{
		$query = $this->makeTimelineQuery($listParams, $closedChanges);

		$query
			->setSelect(['ID'])
			->setOrder($listParams->getOrder())
			->setLimit($listParams->getLimit())
			->setOffset($listParams->getOffset());

		return array_column($query->fetchAll(), 'ID');
	}

	/**
	 * @param array<int, array<string, mixed>> $closedChanges
	 */
	public function totalCount(ListParams\Params $listParams, array $closedChanges = []): ?int
	{
		$query = $this->makeTimelineQuery($listParams, $closedChanges);
		$query->registerRuntimeField('', new ExpressionField('QTY', 'COUNT(%s)', 'ID'));
		$query->addSelect('QTY');
		return $query->fetch()['QTY'] ?? 0;
	}

	/**
	 * The condition an entry stays in the list by: it is no change of a field, or it is a change of a field of
	 * no group. The changed field is told by the pair the settings are stored with, so the query decides by
	 * itself and no row is read to be looked at. Every part that may be unknown is asked about apart: an entry
	 * without settings and an entry about nothing stay.
	 *
	 * @param array<int, array<string, mixed>> $closedChanges
	 */
	private function openEntries(array $closedChanges): ?ConditionTree
	{
		$ofNoGroup = Query::filter();
		foreach ($closedChanges as $group)
		{
			$fieldNames = array_map('strval', (array)($group['FIELD_NAMES'] ?? []));
			$entityIds = $group['ENTITY_IDS'] ?? null;
			if ($fieldNames === [] || $entityIds === [])
			{
				continue;
			}

			$outOfGroup = self::outOfGroup($group);

			$ofNoField = Query::filter();
			foreach ($fieldNames as $fieldName)
			{
				$ofNoField->whereNotLike(self::SETTINGS_AS_TEXT, self::storedChangeOf($fieldName));
			}

			$ofNoGroup->where($outOfGroup->where($ofNoField));
		}

		if (!$ofNoGroup->hasConditions())
		{
			return null;
		}

		return Query::filter()
			->logic(ConditionTree::LOGIC_OR)
			->whereNull('TYPE_ID')
			->where('TYPE_ID', '<>', TimelineType::MODIFICATION)
			->whereNull(self::SETTINGS_AS_TEXT)
			->where($ofNoGroup)
		;
	}

	/**
	 * The condition an entry is about no record of a group by: it is about a record of another entity type, or
	 * about none of the records of the group. Every part that may be unknown is asked about apart.
	 *
	 * @param array<string, mixed> $group `ENTITY_TYPE_ID`, `ENTITY_IDS` (null - every record) and `EXCEPT_ENTITY_IDS`
	 */
	private static function outOfGroup(array $group): ConditionTree
	{
		$outOfGroup = Query::filter()
			->logic(ConditionTree::LOGIC_OR)
			->whereNull('ASSOCIATED_ENTITY_TYPE_ID')
			->where('ASSOCIATED_ENTITY_TYPE_ID', '<>', (int)($group['ENTITY_TYPE_ID'] ?? 0))
		;
		$entityIds = $group['ENTITY_IDS'] ?? null;
		$exceptIds = array_map('intval', (array)($group['EXCEPT_ENTITY_IDS'] ?? []));
		if (is_array($entityIds))
		{
			$outOfGroup
				->whereNull('ASSOCIATED_ENTITY_ID')
				->whereNotIn('ASSOCIATED_ENTITY_ID', array_map('intval', $entityIds))
			;
		}
		elseif ($exceptIds !== [])
		{
			$outOfGroup->whereIn('ASSOCIATED_ENTITY_ID', $exceptIds);
		}

		return $outOfGroup;
	}

	/**
	 * An entry of the creation of a record is answered without its author or its time when the field of the
	 * record it repeats is closed to the reader ({@see LegacyHistoryGuard::closedCreationsOf()}). A list filtered
	 * or ordered by the author, or filtered by the time, would tell them by what it lists and where: such an
	 * entry is no row of that list - of its page and of its total alike. Null when the list asks about neither.
	 *
	 * @param array<int, array<string, mixed>> $closedChanges
	 */
	private function entriesOfNoClosedCreation(ListParams\Params $listParams, array $closedChanges): ?ConditionTree
	{
		$filteredBy = array_map(
			static fn ($key): string => (string)preg_replace('/^[^A-Z_]+/', '', (string)$key),
			array_keys($listParams->getFilter()->getOnlyTimelineTableFilterFields()),
		);
		$isByAuthor = in_array('AUTHOR_ID', $filteredBy, true)
			|| array_key_exists('AUTHOR_ID', $listParams->getOrder())
		;
		$isByTime = in_array('CREATED', $filteredBy, true);

		$closedCreations = LegacyHistoryGuard::closedCreationsOf($closedChanges);
		$ofNoGroup = Query::filter();
		foreach ($closedCreations as $group)
		{
			$isAsked = ($isByAuthor && $group['IS_AUTHOR_CLOSED']) || ($isByTime && $group['IS_TIME_CLOSED']);
			if ($isAsked && $group['ENTITY_IDS'] !== [])
			{
				$ofNoGroup->where(self::outOfGroup($group));
			}
		}

		$condition = Query::filter();
		if ($ofNoGroup->hasConditions())
		{
			$condition->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					->whereNull('TYPE_ID')
					->where('TYPE_ID', '<>', TimelineType::CREATION)
					->where($ofNoGroup)
			);
		}

		$conversionTypeIds = $isByAuthor ? LegacyHistoryGuard::typesOfClosedAuthorsOfConversions($closedCreations) : [];
		if ($conversionTypeIds !== [])
		{
			$condition->where(self::conversionsOfNoneOf($conversionTypeIds));
		}

		return $condition->hasConditions() ? $condition : null;
	}

	/**
	 * The condition an entry is no conversion that created a record of these entity types by: the author of
	 * such an entry may be closed to the reader ({@see LegacyHistoryGuard::typesOfClosedAuthorsOfConversions()}).
	 * The created records are told by the stored settings; the union over the pipelines closes no less.
	 *
	 * @param list<int> $entityTypeIds
	 */
	private static function conversionsOfNoneOf(array $entityTypeIds): ConditionTree
	{
		$key = '%s:14:"' . addcslashes('ENTITY_TYPE_ID', '\\%_') . '";';
		$ofNoneOf = Query::filter();
		foreach (array_map('intval', $entityTypeIds) as $entityTypeId)
		{
			$asText = (string)$entityTypeId;
			$ofNoneOf
				->whereNotLike(self::SETTINGS_AS_TEXT, $key . 'i:' . $asText . ';%')
				->whereNotLike(self::SETTINGS_AS_TEXT, $key . 's:' . strlen($asText) . ':"' . $asText . '";%')
			;
		}

		return Query::filter()
			->logic(ConditionTree::LOGIC_OR)
			->whereNull('TYPE_ID')
			->where('TYPE_ID', '<>', TimelineType::CONVERSION)
			->whereNull(self::SETTINGS_AS_TEXT)
			->where($ofNoneOf)
		;
	}

	/**
	 * The settings of a change of the field as {@see TimelineTable::serializeSettings()} stores them: the key
	 * and the name with the length of each, so a longer and a shorter name are other pairs. An underscore of a
	 * name stands for itself and not for any character.
	 */
	private static function storedChangeOf(string $fieldName): string
	{
		return '%s:5:"FIELD";s:' . strlen($fieldName) . ':"' . addcslashes($fieldName, '\\%_') . '";%';
	}

	/**
	 * @param array<int, array<string, mixed>> $closedChanges
	 */
	private function makeTimelineQuery(ListParams\Params $listParams, array $closedChanges = []): Query
	{
		$bindingsSubQuery = null;
		if ($listParams->getFilter()->hasBindingsFilter())
		{
			$ct = new ConditionTree();
			$ct->logic(ConditionTree::LOGIC_OR);

			foreach ($listParams->getFilter()->getBindingsFilter() as $binding)
			{
				$subCt = new ConditionTree();
				$subCt->where('ENTITY_ID', (int)$binding['ENTITY_ID']);
				$subCt->where('ENTITY_TYPE_ID', (int)$binding['ENTITY_TYPE_ID']);

				$ct->where($subCt);
			}

			$bindingsSubQuery = TimelineBindingTable::query()
				->setSelect(['OWNER_ID'])
				->where($ct);
		}

		$query = TimelineTable::query()
			->setFilter($listParams->getFilter()->getOnlyTimelineTableFilterFields());

		if ($bindingsSubQuery !== null)
		{
			$query->whereIn('ID', $bindingsSubQuery);
		}

		$openEntries = $this->openEntries($closedChanges);
		$entriesOfNoClosedCreation = $this->entriesOfNoClosedCreation($listParams, $closedChanges);
		if ($openEntries !== null || $entriesOfNoClosedCreation !== null)
		{
			$query->registerRuntimeField('', new ExpressionField(self::SETTINGS_AS_TEXT, '%s', 'SETTINGS'));
		}

		if ($openEntries !== null)
		{
			$query->where($openEntries);
		}

		if ($entriesOfNoClosedCreation !== null)
		{
			$query->where($entriesOfNoClosedCreation);
		}

		return $query;
	}

	public function queryTimelineWithBindingsByIds(array $timelineIds, array $order): array
	{
		$items = TimelineTable::query()
			->setSelect(['*'])
			->whereIn('ID', $timelineIds)
			->setOrder($order)
			->fetchAll();

		$bindingsQuery = TimelineBindingTable::query()
			->setSelect(['OWNER_ID', 'ENTITY_TYPE_ID', 'ENTITY_ID'])
			->whereIn('OWNER_ID', $timelineIds);

		$bindings = [];
		foreach ($bindingsQuery->fetchAll() as $binding)
		{
			$timelineId = $binding['OWNER_ID'];
			if (!isset($bindings[$timelineId]))
			{
				$bindings[$timelineId] = [];
			}
			$bindings[$timelineId][] = [
				'ENTITY_TYPE_ID' => (int)$binding['ENTITY_TYPE_ID'],
				'ENTITY_ID' => (int)$binding['ENTITY_ID'],
			];
		}

		return array_map(function ($item) use ($bindings) {
			$itemBindings = $bindings[$item['ID']] ?? [];
			return array_merge($item, ['BINDINGS' => $itemBindings]);
		}, $items);
	}
}