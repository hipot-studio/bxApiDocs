<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanTable;

/**
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-type Issue array{
 *     visitId: int, stopId: int, runId: int, driverId: int, issuerId: int, planDate: Date, issuedAt: DateTime,
 * }
 * @phpstan-type StoredIssue array{
 *     visitId: int, stopId: int, runId: int, driverId: int, issuerId: int, planDate: Date, issuedAt: DateTime,
 *     firstIssuedAt: DateTime,
 * }
 */
final class ExecutorPlanRepository
{
	private const ISSUE_BATCH_SIZE = 250;

	/** @param Issue $issue */
	public function recordIssue(array $issue): void
	{
		$this->recordIssues([$issue]);
	}

	/** @param list<Issue> $issues */
	public function recordIssues(array $issues): void
	{
		if ($issues === [])
		{
			return;
		}

		$rows = [];
		foreach ($issues as $issue)
		{
			$visitId = $issue['visitId'];
			$rows[$visitId] = [
				'VISIT_ID' => $visitId,
				'FIRST_ISSUED_AT' => $rows[$visitId]['FIRST_ISSUED_AT'] ?? $issue['issuedAt'],
				'STOP_ID' => $issue['stopId'],
				'RUN_ID' => $issue['runId'],
				'DRIVER_ID' => $issue['driverId'],
				'ISSUER_ID' => $issue['issuerId'],
				'PLAN_DATE' => $issue['planDate'],
				'ISSUED_AT' => $issue['issuedAt'],
			];
		}

		$connection = ExecutorPlanTable::getEntity()->getConnection();
		foreach (array_chunk($rows, self::ISSUE_BATCH_SIZE) as $batch)
		{
			$query = $connection->getSqlHelper()->prepareMergeValues(
				ExecutorPlanTable::getTableName(),
				['VISIT_ID'],
				$batch,
				['STOP_ID', 'RUN_ID', 'DRIVER_ID', 'ISSUER_ID', 'PLAN_DATE', 'ISSUED_AT'],
			);
			$connection->queryExecute($query);
		}
	}

	/** @return StoredIssue|null */
	public function findByVisit(int $visitId): ?array
	{
		$row = ExecutorPlanTable::query()->setSelect(['*'])->where('VISIT_ID', $visitId)->fetch();

		return is_array($row) ? $this->present($row) : null;
	}

	/**
	 * @param list<int>|null $visitIds
	 * @return list<StoredIssue>
	 */
	public function findByEmployeeDate(int $driverId, Date $planDate, ?array $visitIds = null): array
	{
		if ($visitIds === [])
		{
			return [];
		}

		$query = ExecutorPlanTable::query()
			->setSelect(['*'])
			->where('DRIVER_ID', $driverId)
			->where('PLAN_DATE', $planDate)
			->setOrder(['ID' => 'ASC'])
		;
		if ($visitIds !== null)
		{
			$query->whereIn('VISIT_ID', $visitIds);
		}

		return array_map($this->present(...), array_values($query->fetchAll()));
	}

	/**
	 * A mobile issue takes precedence even when it belongs to a different assignment.
	 * @param array<StoredStop> $stops
	 * @return array<int, StoredIssue> by stop identifier
	 */
	public function findIssuesForStops(array $stops): array
	{
		$visitIds = array_values(array_unique(array_filter(array_column($stops, 'visitId'))));
		if ($visitIds === [])
		{
			return [];
		}

		$rows = ExecutorPlanTable::query()->setSelect(['*'])->whereIn('VISIT_ID', $visitIds)->fetchAll();
		$mobileIssues = array_column($rows, null, 'VISIT_ID');
		$legacyStops = array_filter(
			$stops,
			static fn (array $stop): bool => $stop['visitId'] !== null && !isset($mobileIssues[$stop['visitId']]),
		);
		$legacyIssues = (new IssueRepository())->findByIds(array_filter(array_column($legacyStops, 'issueId')));

		$issues = [];
		foreach ($stops as $stop)
		{
			$visitId = $stop['visitId'];
			$driverId = $stop['driverId'];
			$issueId = $stop['issueId'];
			if ($visitId === null || $driverId === null || $issueId === null)
			{
				continue;
			}

			$row = $mobileIssues[$visitId] ?? null;
			if ($row !== null)
			{
				$issue = $this->present($row);
				if (self::matchesStop($issue, $stop))
				{
					$issues[$stop['id']] = $issue;
				}

				continue;
			}

			$issue = $legacyIssues[$issueId] ?? null;
			if ($issue !== null && $issue['runId'] === $stop['runId'])
			{
				$issues[$stop['id']] = [
					'visitId' => $visitId,
					'stopId' => $stop['id'],
					'runId' => $stop['runId'],
					'driverId' => $driverId,
					'issuerId' => $issue['issuerId'],
					'planDate' => $stop['deliveryDate'],
					'issuedAt' => $issue['issuedAt'],
					'firstIssuedAt' => $issue['issuedAt'],
				];
			}
		}

		return $issues;
	}

	/**
	 * @param StoredIssue $issue
	 * @param StoredStop $stop
	 */
	public static function matchesStop(array $issue, array $stop): bool
	{
		return $issue['visitId'] === $stop['visitId']
			&& $issue['stopId'] === $stop['id']
			&& $issue['runId'] === $stop['runId']
			&& $issue['driverId'] === $stop['driverId']
			&& $issue['planDate']->format('Y-m-d') === $stop['deliveryDate']->format('Y-m-d')
		;
	}

	/** @return StoredIssue */
	private function present(array $row): array
	{
		return [
			'visitId' => (int)$row['VISIT_ID'],
			'stopId' => (int)$row['STOP_ID'],
			'runId' => (int)$row['RUN_ID'],
			'driverId' => (int)$row['DRIVER_ID'],
			'issuerId' => (int)$row['ISSUER_ID'],
			'planDate' => $row['PLAN_DATE'],
			'issuedAt' => $row['ISSUED_AT'],
			'firstIssuedAt' => $row['FIRST_ISSUED_AT'],
		];
	}
}
