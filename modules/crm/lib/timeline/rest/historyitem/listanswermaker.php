<?php

namespace Bitrix\Crm\Timeline\Rest\HistoryItem;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Rest\TypeCast\OrmTypeCast;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Converter;
use Bitrix\Crm\Service\Timeline\Item;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Timeline\Entity\TimelineTable;
use Bitrix\Crm\Traits\Singleton;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;

class ListAnswerMaker
{
	use Singleton;

	private Converter\OrmObject $converter;
	private OrmTypeCast $ormTypeCast;
	private TimelineItemManager $timelineItemManager;


	public function __construct()
	{
		$this->ormTypeCast = OrmTypeCast::getInstance();
		$this->converter = Container::getInstance()->getOrmObjectConverter();
		$this->timelineItemManager = TimelineItemManager::getInstance();
	}

	/**
	 * @param array $namedRecords the records the reader lists the entries of (`ENTITY_TYPE_ID`, `ENTITY_ID`)
	 */
	public function makeAnswer(
		ListParams\Select $select,
		UserPermissions $userPermissions,
		array $rows,
		array $namedRecords = [],
		?LegacyHistoryGuard $guard = null,
	): array
	{
		$guard ??= new LegacyHistoryGuard();
		$rows = $this->withoutClosedSnapshots($rows, $userPermissions->getUserId(), $guard);
		$items = $this->prepareTimelineItems($rows, $select, $userPermissions, $guard, $namedRecords);

		$rows = $this->withoutBindingsOfClosedClients($rows, $select, $userPermissions, $guard, $namedRecords);
		$rows = $this->filterFieldsBySelectParam($select, $rows);

		$rows = $this->castValuesToCorrectType($rows);
		$rows = $this->converter->convertKeysToCamelCase($rows);

		return $this->appendItemSpecificFields($select, $rows, $items);
	}

	private function appendItemSpecificFields(ListParams\Select $select, array $rows, array $items): array
	{
		if ($select->hasLayoutField())
		{
			$rows = $this->appendLayoutToResult($rows, $items);
		}

		return $rows;
	}

	/**
	 * The bindings of the rows without the ones that tell a client closed to the reader: the layout names a
	 * hidden client, and the list of the records the entry is bound to must not name it either. The layout is
	 * made of the whole bindings before, and nothing is read for a list that cuts nothing.
	 */
	private function withoutBindingsOfClosedClients(
		array $rows,
		ListParams\Select $select,
		UserPermissions $userPermissions,
		LegacyHistoryGuard $guard,
		array $namedRecords,
	): array
	{
		$readerId = $userPermissions->getUserId();
		if (!$select->hasBindings() || !$guard->mayCloseAnythingTo($readerId))
		{
			return $rows;
		}

		// The pipelines of the records of the page are read at once, never per entry.
		$guard->readPipelinesOfRecords(array_merge([], ...array_column($rows, 'BINDINGS')), $readerId);
		foreach ($rows as $index => $row)
		{
			if (is_array($row['BINDINGS'] ?? null))
			{
				$rows[$index]['BINDINGS'] = $guard->withoutBindingsOfClosedClients(
					$row['BINDINGS'],
					$namedRecords,
					$readerId,
				);
			}
		}

		return $rows;
	}

	/**
	 * The rows without what an entry keeps of the fields closed to the reader: the values in its settings, and
	 * the author and the time of an entry of the creation of a record. The answer names them by itself
	 * (`authorId`, `created`), and the layout is built of the same rows as the one of a card.
	 */
	private function withoutClosedSnapshots(array $rows, int $readerId, LegacyHistoryGuard $guard): array
	{
		if (!$guard->mayCloseAnythingTo($readerId))
		{
			return $rows;
		}

		// The pipelines of the records the page is cut by are read at once, never per entry.
		$guard->readPipelinesOfBoundEntries($rows, $readerId);
		foreach ($rows as $index => $row)
		{
			$rows[$index] = $guard->withoutClosedSnapshotsOfBoundEntry($row, $row['BINDINGS'] ?? [], $readerId);
		}

		return $rows;
	}

	/**
	 * @param array $rows
	 * @param ListParams\Select $select
	 * @param UserPermissions $userPermissions
	 * @return array
	 */
	private function prepareTimelineItems(
		array $rows,
		ListParams\Select $select,
		UserPermissions $userPermissions,
		LegacyHistoryGuard $guard,
		array $namedRecords,
	): array
	{
		/** @var Item[] $items */
		$items = [];

		if ($select->hasLayoutField())
		{
			// The layout is built of the same data as the one of a card: the values of the fields closed to
			// the reader have left the rows already ({@see self::withoutClosedSnapshots()}).
			$readerId = $userPermissions->getUserId();

			$rows = $this->timelineItemManager->addAssociatedEntityDataToTimelineRows($rows, $userPermissions);
			// The records that hold the values of the communications of the page are read at once, never per entry.
			$guard->readCommunicationTypesOfHolders(
				array_filter(array_column(array_column($rows, 'ASSOCIATED_ENTITY'), 'COMMUNICATION'), 'is_array'),
				$readerId,
			);

			// Nothing closed to the reader (an administrator, the setting off): the context is the first binding,
			// as before the setting existed.
			$contextRecords = $guard->mayCloseAnythingTo($readerId) ? $namedRecords : [];
			foreach ($rows as $row)
			{
				$id = (string)$row['ID'];
				// The entry is drawn as one of the card the reader named: the record of the context is the named
				// one, and a client of a record he did not name is no client he named.
				$bindings = self::bindingNamedByReader($row['BINDINGS'] ?? [], $contextRecords);
				['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $entityId] = $bindings;

				if ($entityTypeId === null || $entityId === null)
				{
					continue;
				}

				$row = $guard->withoutClosedDisplayValuesOfBoundEntry(
					$row,
					$row['BINDINGS'] ?? [],
					$readerId,
					$namedRecords,
				);

				$items[$id] = $this->timelineItemManager->makeTimelineItem(
					$row,
					$userPermissions,
					new ItemIdentifier($entityTypeId, $entityId),
					$guard,
				);
			}
		}

		return $items;
	}

	/**
	 * The binding of an entry to a record the reader named; the first binding when he named none of them.
	 *
	 * @param list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}> $bindings
	 * @param list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}> $namedRecords
	 * @return array{ENTITY_TYPE_ID?: int, ENTITY_ID?: int}
	 */
	private static function bindingNamedByReader(array $bindings, array $namedRecords): array
	{
		foreach ($bindings as $binding)
		{
			foreach ($namedRecords as $named)
			{
				if (
					(int)($binding['ENTITY_TYPE_ID'] ?? 0) === (int)($named['ENTITY_TYPE_ID'] ?? 0)
					&& (int)($binding['ENTITY_ID'] ?? 0) === (int)($named['ENTITY_ID'] ?? 0)
				)
				{
					return $binding;
				}
			}
		}

		return $bindings[0] ?? [];
	}

	private function filterFieldsBySelectParam(ListParams\Select $select, array $rows): array
	{
		$result = [];
		foreach ($rows as $row)
		{
			$result[] = array_filter($row, function (string $fieldName) use ($select) {
				return in_array($fieldName, $select->getAllFields());
			}, ARRAY_FILTER_USE_KEY);
		}

		return $result;
	}

	private function castValuesToCorrectType(array $rows): array
	{
		foreach ($rows as &$row)
		{
			$row = $this->ormTypeCast->castRecord(TimelineTable::class, $row);
		}

		return $rows;
	}

	/**
	 * @param array $rows
	 * @param Item[] $items
	 * @return array
	 */
	private function appendLayoutToResult(array $rows, array $items): array
	{
		foreach ($rows as &$row)
		{
			$item = $items[$row['id']] ?? null;
			if ($item instanceof Item\Configurable)
			{
				$row['layout'] = (new \Bitrix\Crm\Service\Timeline\Layout\Converter($item->getLayout()))->toArray();
			}
			else
			{
				$row['layout'] = null;
			}
		}

		return $rows;
	}
}