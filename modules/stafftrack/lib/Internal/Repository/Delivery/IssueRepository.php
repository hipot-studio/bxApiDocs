<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Repository\Exception\PersistenceException;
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
}
