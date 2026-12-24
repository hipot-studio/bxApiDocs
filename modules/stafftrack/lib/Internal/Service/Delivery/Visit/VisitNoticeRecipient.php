<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * The one the cancel of a visit that stays in its run is told to, and later its restore. An issued visit goes to
 * the one who printed the sheet of its driver with this issue on it; to the one who issued it when the sheet was not
 * printed or was printed before the issue. A visit not issued goes to the one who set its driver, by hand or by a
 * distribution. Nobody is told what he did himself, and a recipient nobody knows is nobody.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class VisitNoticeRecipient
{
	/**
	 * @param StoredStop $stop the stop of the visit in the runs
	 * @param int $authorId the one who cancels the visit
	 * @return int|null null when nobody is to be told
	 */
	public function of(array $stop, int $authorId): ?int
	{
		$issueId = $stop['issueId'];
		if ($issueId === null)
		{
			$recipientId = $stop['driverSetBy'];
		}
		else
		{
			$driverId = $stop['driverId'];
			$recipientId = $driverId === null ? null : $this->printedBy($stop['runId'], $driverId, $issueId);
			$recipientId ??= $this->issuedBy($issueId);
		}

		return $recipientId !== null && $recipientId > 0 && $recipientId !== $authorId ? $recipientId : null;
	}

	/**
	 * The one who printed the sheet of the driver, if the print took the issue in: the sheet keeps the latest issue
	 * among the stops that went to print.
	 */
	protected function printedBy(int $runId, int $driverId, int $issueId): ?int
	{
		$row = SheetTable::query()
			->setSelect(['PRINTED_BY'])
			->where('RUN_ID', $runId)
			->where('DRIVER_ID', $driverId)
			->where('ISSUE_ID', '>=', $issueId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? (int)$row['PRINTED_BY'] : null;
	}

	protected function issuedBy(int $issueId): ?int
	{
		$row = IssueTable::query()
			->setSelect(['ISSUED_BY'])
			->where('ID', $issueId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? (int)$row['ISSUED_BY'] : null;
	}
}
