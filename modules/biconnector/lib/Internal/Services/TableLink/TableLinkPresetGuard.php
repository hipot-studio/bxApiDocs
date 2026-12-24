<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;

/**
 * Decides whether a default link may stand on the portal. A link changes the rows a role sees, so it is put only where
 * people have not decided anything yet about its child: the child takes part in no link other than an untouched default
 * one, and the child and the parent are in the same groups, so a role sees either both or none of them. The links of
 * the parent and the rights of the roles to either table do not hold the link back.
 */
class TableLinkPresetGuard
{
	private readonly TableLinkRepository $repository;
	private readonly ?array $batches;

	/**
	 * @param array|null $batches In the shape of TableLinkPresets::getBatches(), which is the default: tells an
	 *     untouched default link from the others.
	 */
	public function __construct(?TableLinkRepository $repository = null, ?array $batches = null)
	{
		$this->repository = $repository ?? new TableLinkRepository();
		$this->batches = $batches;
	}

	/**
	 * Two queries whatever the number of the links: the links of the children and the groups of the tables.
	 *
	 * @param array<string, string> $parentByTable The parent of each default link, by the code of its child table.
	 *
	 * @return array<string, string> The reason to skip the link, one of TableLinkError::PRESET_*, by the code of the
	 *     child table; the links that may stand are absent.
	 */
	public function findRefusals(array $parentByTable): array
	{
		if ($parentByTable === [])
		{
			return [];
		}

		$tableCodes = array_values(array_unique([
			...array_map('strval', array_keys($parentByTable)),
			...array_map('strval', array_values($parentByTable)),
		]));
		$neighbours = $this->findNeighbourLinks(array_map('strval', array_keys($parentByTable)));
		$groupIdsByTable = $this->getGroupIdsByTable($tableCodes);

		$refusals = [];
		foreach ($parentByTable as $tableCode => $parentTableCode)
		{
			$tableCode = (string)$tableCode;
			$parentTableCode = (string)$parentTableCode;
			if (isset($neighbours[$tableCode]))
			{
				$refusals[$tableCode] = TableLinkError::PRESET_NEIGHBOUR_LINK;
			}
			elseif ($groupIdsByTable[$tableCode] !== $groupIdsByTable[$parentTableCode])
			{
				$refusals[$tableCode] = TableLinkError::PRESET_GROUPS_DIFFER;
			}
		}

		return $refusals;
	}

	/**
	 * The links people have set on the tables: created or changed by a person, or different from the preset of their
	 * table. An untouched default link is the module's own and does not count.
	 *
	 * @param string[] $tableCodes
	 *
	 * @return array<string, string> The code of the child of such a link, by the code of each given table that takes
	 *     part in it as the child or as the parent.
	 */
	public function findNeighbourLinks(array $tableCodes): array
	{
		$codes = array_flip($tableCodes);
		$result = [];
		foreach ($this->repository->findTouching($tableCodes) as $link)
		{
			if (TableLinkPresets::isDefaultLink($link, $this->batches))
			{
				continue;
			}

			// the database compares the codes without case
			foreach ([$link->getTableCode(), $link->getParentTableCode()] as $tableCode)
			{
				if (isset($codes[$tableCode]))
				{
					$result[$tableCode] ??= $link->getTableCode();
				}
			}
		}

		return $result;
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return array<string, int[]> The ids of the groups of each table, ascending.
	 */
	private function getGroupIdsByTable(array $tableCodes): array
	{
		$result = array_fill_keys($tableCodes, []);
		$rows = TableGroupBindingTable::getList([
			'select' => ['GROUP_ID', 'TABLE_CODE'],
			'filter' => ['@TABLE_CODE' => $tableCodes],
		]);
		while ($row = $rows->fetch())
		{
			$tableCode = (string)$row['TABLE_CODE'];
			// the database compares the codes without case
			if (array_key_exists($tableCode, $result))
			{
				$result[$tableCode][] = (int)$row['GROUP_ID'];
			}
		}

		foreach ($result as &$groupIds)
		{
			$groupIds = array_values(array_unique($groupIds));
			sort($groupIds);
		}
		unset($groupIds);

		return $result;
	}
}
