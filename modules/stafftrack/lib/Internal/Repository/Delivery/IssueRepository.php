<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable;

/**
 * Issues of the runs to the drivers. The stops an issue fixes point to it by their ISSUE_ID; the time of the issue
 * is the time it is stored.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 */
class IssueRepository
{
	/**
	 * @return int identifier of the issue
	 * @throws PersistenceException
	 */
	public function create(int $runId, int $issuedBy): int
	{
		$result = IssueTable::add([
			'RUN_ID' => $runId,
			'ISSUED_BY' => $issuedBy,
		]);
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Cannot issue the runs ' . $runId . ': ' . implode('; ', $result->getErrorMessages()),
				errors: $result->getErrors(),
			);
		}

		return (int)$result->getId();
	}

	/**
	 * @param int[] $issueIds
	 * @return array<int, DateTime> issue id => the time of the issue
	 */
	public function issuedAtByIds(array $issueIds): array
	{
		return array_column($this->findByIds($issueIds), 'issuedAt', 'id');
	}

	/**
	 * @param int[] $issueIds
	 * @return array<int, array{id: int, runId: int, issuerId: int, issuedAt: DateTime}>
	 */
	public function findByIds(array $issueIds): array
	{
		$issueIds = array_values(array_unique(array_map('intval', $issueIds)));
		if ($issueIds === [])
		{
			return [];
		}

		$rows = IssueTable::query()
			->setSelect(['ID', 'RUN_ID', 'ISSUED_BY', 'ISSUED_AT'])
			->whereIn('ID', $issueIds)
			->fetchAll()
		;

		$issues = [];
		foreach ($rows as $row)
		{
			if ($row['ISSUED_AT'] instanceof DateTime)
			{
				$id = (int)$row['ID'];
				$issues[$id] = [
					'id' => $id,
					'runId' => (int)$row['RUN_ID'],
					'issuerId' => (int)$row['ISSUED_BY'],
					'issuedAt' => $row['ISSUED_AT'],
				];
			}
		}

		return $issues;
	}
}
