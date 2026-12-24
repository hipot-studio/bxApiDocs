<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\SheetRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;

/**
 * Keeps the fact of the print of the route sheets: for each driver the latest issue among his issued stops of the runs
 * that went to print, so a later issue tells his paper is out of date. A sheet without issued stops is a draft and is
 * not kept. A print carrying its issued snapshot is checked under the run lock before it is recorded.
 */
class MarkSheetsPrinted
{
	public const SHEETS_LIMIT = 100;

	/** The largest value of the INT columns the identifiers are kept in. */
	private const ID_MAX = 2147483647;

	private readonly RunRepository $runRepository;
	private readonly StopRepository $stopRepository;
	private readonly SheetRepository $sheetRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->runRepository = new RunRepository();
		$this->stopRepository = new StopRepository();
		$this->sheetRepository = new SheetRepository();
	}

	/**
	 * @param array $sheets up to {@see self::SHEETS_LIMIT} of `{driverId, stopIds, expectedIssues?}` — the stops of each
	 *     driver that went to print; the identifiers may come as strings of a form, which also leaves out an empty
	 *     list of stops. The optional snapshot maps stop IDs to issue IDs.
	 * @return Result data `runId`; errors {@see DeliveryErrorCode::FIELD_INVALID} with `field: sheets`,
	 *     {@see DeliveryErrorCode::RUN_NOT_FOUND}, {@see DeliveryErrorCode::BUSY}, {@see DeliveryErrorCode::STOP_CHANGED}
	 */
	public function execute(int $runId, array $sheets): Result
	{
		$result = new Result();

		$snapshot = $this->readSheets($sheets);
		if ($snapshot === null)
		{
			return $result->addError(
				new Error('The sheets are not valid', DeliveryErrorCode::FIELD_INVALID, ['field' => 'sheets']),
			);
		}

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if (!$this->runRepository->lock($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$lastIssues = $this->lastIssues($runId, $snapshot['stopIds'], $snapshot['issues']);
			if ($lastIssues === null)
			{
				return $result->addError(new Error('The printed sheet has changed', DeliveryErrorCode::STOP_CHANGED));
			}
			$isSaved = $this->save($runId, $lastIssues);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}

		if ($isSaved)
		{
			RunChangeNotifier::getInstance()->addViewDates($run['date']);
		}

		return $result->setData(['runId' => $runId]);
	}

	/**
	 * @return array{stopIds: array<int, array<int, true>>, issues: array<int, array<int, int>>}|null
	 */
	private function readSheets(array $sheets): ?array
	{
		if (count($sheets) > self::SHEETS_LIMIT)
		{
			return null;
		}

		$printedStopIds = [];
		$issues = [];
		foreach ($sheets as $sheet)
		{
			$driverId = is_array($sheet) ? $this->readId($sheet['driverId'] ?? null) : null;
			$stopIds = is_array($sheet) ? ($sheet['stopIds'] ?? []) : null;
			$expected = is_array($sheet) ? ($sheet['expectedIssues'] ?? null) : null;
			if ($driverId === null || !is_array($stopIds) || ($expected !== null && !is_array($expected)))
			{
				return null;
			}

			$printedStopIds[$driverId] ??= [];
			foreach ($stopIds as $stopId)
			{
				$stopId = $this->readId($stopId);
				if ($stopId === null)
				{
					return null;
				}

				$printedStopIds[$driverId][$stopId] = true;
				if ($expected !== null)
				{
					$issueId = $this->readId($expected[$stopId] ?? null);
					if ($issueId === null)
					{
						return null;
					}
					$issues[$driverId][$stopId] = $issueId;
				}
			}
		}

		return ['stopIds' => $printedStopIds, 'issues' => $issues];
	}

	private function readId(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^\d{1,10}$/', $value) === 1)
		{
			$value = (int)$value;
		}

		return is_int($value) && $value > 0 && $value <= self::ID_MAX ? $value : null;
	}

	/**
	 * @param array<int, array<int, true>> $printedStopIds by driver
	 * @param array<int, array<int, int>> $snapshots
	 * @return array<int, int>|null the latest issue by driver, of the drivers whose printed stops of the runs are issued
	 */
	private function lastIssues(int $runId, array $printedStopIds, array $snapshots): ?array
	{
		if ($printedStopIds === [])
		{
			return [];
		}

		$lastIssues = [];
		foreach ($this->stopRepository->listByRun($runId) as $stop)
		{
			$driverId = $stop['driverId'];
			if ($stop['issueId'] === null || $driverId === null)
			{
				continue;
			}

			if (isset($snapshots[$driverId]))
			{
				if (($snapshots[$driverId][$stop['id']] ?? null) !== $stop['issueId'])
				{
					return null;
				}

				unset($snapshots[$driverId][$stop['id']]);
			}

			if (!isset($printedStopIds[$driverId][$stop['id']]))
			{
				continue;
			}

			$lastIssues[$driverId] = max($lastIssues[$driverId] ?? 0, $stop['issueId']);
		}

		return array_filter($snapshots) === [] ? $lastIssues : null;
	}

	/**
	 * @param array<int, int> $lastIssues by driver
	 */
	private function save(int $runId, array $lastIssues): bool
	{
		if ($lastIssues === [])
		{
			return false;
		}

		$printedAt = new DateTime();

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			foreach ($lastIssues as $driverId => $issueId)
			{
				$this->sheetRepository->save($runId, $driverId, $issueId, $this->userId, $printedAt);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return true;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
