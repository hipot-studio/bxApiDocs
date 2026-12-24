<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Repository\CheckInRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorPlanRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\CheckIn\CheckInVisitCounter;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Provider\CheckInNormalizer;
use Bitrix\StaffTrack\Public\Services\DailyStatsUpdater;

/**
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-type CrmDetails array{
 *     clientName: string, phone: string|null, amount: float|null, formattedAmount: string|null,
 *     comment: string|null, dealId: int,
 * }
 */
class ExecutorVisitProvider extends ExecutorDayProvider
{
	/**
	 * @param list<int> $checkInIds
	 * @return array<int, array{visitId: int, date: string, position: ?int, status: string}>
	 */
	public function getCheckInLinks(int $actorId, array $checkInIds): array
	{
		return (new ExecutorSubmissionRepository())->findLinksByCheckInIds($actorId, $checkInIds);
	}

	/** @return array{point: array, count: int}|null */
	public function getCheckInMapUpdate(int $actorId, int $checkInId): ?array
	{
		if ($actorId <= 0 || $checkInId <= 0)
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$submission = (new ExecutorSubmissionRepository())->findByCheckIn($checkInId);
			if ($submission === null || $submission['actorId'] !== $actorId)
			{
				return null;
			}

			$timestamp = $submission['submittedAt']->getTimestamp();
			$repository = new CheckInRepository();
			$row = $repository->getCheckInsByIds([$checkInId])[0] ?? null;
			if ($row === null)
			{
				$row = $repository->findAggregatedManualCheckIn($actorId, $checkInId, $timestamp);
			}
			elseif (
				(int)$row['USER_ID'] !== $actorId
				|| (int)$row['ENTITY_TYPE'] !== CheckInType::MANUAL->value
				|| !($row['DATE_CREATE'] instanceof DateTime)
				|| $row['DATE_CREATE']->getTimestamp() !== $timestamp
			)
			{
				return null;
			}

			if ($row === null || !CheckInNormalizer::hasGeo($row))
			{
				return null;
			}

			$date = DailyStatsUpdater::localDateOf($timestamp, (int)($row['USER_TIMEZONE'] ?? 0));

			return [
				'point' => CheckInNormalizer::normalize($row) + ['time' => $timestamp],
				'count' => (new CheckInVisitCounter())->countByUsers([$actorId], $date)[$actorId],
			];
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function getFor(int $actorId, int $visitId, string $date): Result
	{
		$calendar = $this->portalCalendar();
		$error = $this->validateRequest($actorId, $date, $calendar);
		if ($error !== null)
		{
			return (new Result())->addError($error);
		}

		$entry = $this->entryFor($actorId, $visitId, $date, $calendar);
		if ($entry === null)
		{
			return (new Result())->addError(new Error('Visit not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		$submission = $entry['submission'];

		return (new Result())->setData($entry['stop'] + [
			'issuerId' => $entry['issuerId'] ?? $this->stopIssuer($actorId, $date, $visitId, $entry['stop']['stopId']),
			'issue' => $this->presentIssues([$entry], $calendar)[0] ?? null,
			'products' => (new VisitProductRepository())->listByVisits([$visitId])[$visitId] ?? [],
			'executorMark' => $submission === null ? null : [
				'status' => $submission['executorStatus'],
				'reason' => $submission['executorReason'],
				'revision' => $submission['executorRevision'],
			] + ($submission['executorReasonText'] === null ? [] : ['reasonText' => $submission['executorReasonText']]),
			'crm' => $this->crmDetails($actorId, $entry['visit']),
		]);
	}

	private function stopIssuer(int $actorId, string $date, int $visitId, int $stopId): ?int
	{
		$stop = (new StopRepository())->get($stopId);
		if (
			$stop === null
			|| $stop['driverId'] !== $actorId
			|| $stop['visitId'] !== $visitId
			|| $stop['deliveryDate']->format('Y-m-d') !== $date
		)
		{
			return null;
		}

		return (new ExecutorPlanRepository())->findIssuesForStops([$stop])[$stopId]['issuerId'] ?? null;
	}

	/**
	 * @param StoredVisit $visit
	 * @return CrmDetails|null
	 */
	private function crmDetails(int $actorId, array $visit): ?array
	{
		$deals = $this->dealReader();
		$deal = $deals->executorFields($actorId, $visit['dealId']);
		if ($deal === null)
		{
			return null;
		}

		$clientId = $visit['clientId'];
		$clientType = $visit['clientType'];
		$clients = new ClientReader();
		$name = $clients->names($actorId, $clientType, [$clientId])[$clientId] ?? null;
		if ($name === null)
		{
			return null;
		}

		return $deal + [
			'clientName' => $name,
			'dealId' => $visit['dealId'],
			'phone' => $clients->phones($actorId, $clientType, [$clientId])[$clientId] ?? null,
		];
	}
}
