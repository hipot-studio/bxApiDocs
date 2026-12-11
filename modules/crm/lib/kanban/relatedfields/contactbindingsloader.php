<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

use Bitrix\Crm\Binding\DealContactTable;
use Bitrix\Main\Application;

/**
 * Reads the contact bindings of all the deals of a kanban page in one query.
 *
 * Every deal is a part of UNION ALL limited on its own, so a deal with a huge number of contacts costs
 * READ_LIMIT + 1 rows of the index. No window functions: the query has to run on MySQL 5.6.
 */
final class ContactBindingsLoader
{
	public const READ_LIMIT = 20;

	/**
	 * @param array<int, int> $primaryContactIdByDealId Deal ID => CONTACT_ID of the deal; deals without a contact
	 * are skipped.
	 *
	 * @return array<int, ContactBindings> Deal ID => bindings.
	 */
	public function load(array $primaryContactIdByDealId): array
	{
		$primaryContactIds = [];
		foreach ($primaryContactIdByDealId as $dealId => $contactId)
		{
			$dealId = (int)$dealId;
			$contactId = (int)$contactId;
			if ($dealId > 0 && $contactId > 0)
			{
				$primaryContactIds[$dealId] = $contactId;
			}
		}

		if (empty($primaryContactIds))
		{
			return [];
		}

		$rowsByDealId = $this->readRows(array_keys($primaryContactIds));

		$result = [];
		foreach ($primaryContactIds as $dealId => $primaryContactId)
		{
			$rows = $rowsByDealId[$dealId] ?? [];
			usort(
				$rows,
				static fn(array $a, array $b): int => [$a['SORT'], $a['CONTACT_ID']] <=> [$b['SORT'], $b['CONTACT_ID']],
			);

			$otherContactIds = [];
			foreach ($rows as $row)
			{
				if ($row['CONTACT_ID'] !== $primaryContactId)
				{
					$otherContactIds[] = $row['CONTACT_ID'];
				}
			}

			$result[$dealId] = new ContactBindings($primaryContactId, $otherContactIds, count($rows));
		}

		return $result;
	}

	/**
	 * @param int[] $dealIds
	 *
	 * @return array<int, array<int, array{CONTACT_ID: int, SORT: int}>>
	 */
	private function readRows(array $dealIds): array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$table = $helper->quote(DealContactTable::getTableName());
		$dealIdColumn = $helper->quote('DEAL_ID');
		$contactIdColumn = $helper->quote('CONTACT_ID');
		$sortColumn = $helper->quote('SORT');
		$limit = self::READ_LIMIT + 1;

		$parts = [];
		foreach ($dealIds as $dealId)
		{
			$parts[] = "SELECT {$dealIdColumn}, {$contactIdColumn}, {$sortColumn} FROM {$table}"
				. " WHERE {$dealIdColumn} = " . (int)$dealId
				. " ORDER BY {$sortColumn} ASC, {$contactIdColumn} ASC LIMIT {$limit}"
			;
		}

		// ORM writes LIMIT of MySQL as "LIMIT 0, n", the plain form works in both MySQL and PostgreSQL.
		$sql = count($parts) === 1 ? $parts[0] : '(' . implode(') UNION ALL (', $parts) . ')';

		$rowsByDealId = [];
		$queryResult = $connection->query($sql);
		while ($row = $queryResult->fetch())
		{
			// PostgreSQL returns the column names in lower case.
			$row = array_change_key_case($row, CASE_UPPER);
			$rowsByDealId[(int)$row['DEAL_ID']][] = [
				'CONTACT_ID' => (int)$row['CONTACT_ID'],
				'SORT' => (int)$row['SORT'],
			];
		}

		return $rowsByDealId;
	}
}
