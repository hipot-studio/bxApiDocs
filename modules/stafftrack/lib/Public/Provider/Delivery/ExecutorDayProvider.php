<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorPlanRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorEligibility;
use Bitrix\StaffTrack\Internal\Service\Delivery\ListOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\PortalDeliveryCalendar;
use Bitrix\StaffTrack\Provider\UserProvider;
use Bitrix\StaffTrack\Public\Services\EmployeeRouteAccessService;

/**
 * @phpstan-import-type StoredIssue from ExecutorPlanRepository
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-import-type StoredSubmission from ExecutorSubmissionRepository
 * @phpstan-type ExecutorStop array{
 *     visitId: int, runId: int, stopId: int, planLabel: string, position: int|null,
 *     timeFrom: int|null, timeTo: int|null, address: string,
 *     coordinates: array{latitude: float, longitude: float}|null, status: string, markTime: int|null,
 *     reason: array{code: string}|array{text: string}|null, canMark: bool, canCorrect: bool, revision: int|null,
 * }
 * @phpstan-type Entry array{
 *     stop: ExecutorStop, visit: StoredVisit, issuerId: int|null, issuedAt: int|null,
 *     submission: StoredSubmission|null, pending: bool,
 * }
 */
class ExecutorDayProvider
{
	private const DATE_FORMAT = 'Y-m-d';

	public function listFor(int $actorId, ?string $date = null): Result
	{
		$calendar = $this->portalCalendar();
		$date ??= $calendar->today();
		$error = $this->validateRequest($actorId, $date, $calendar);
		if ($error !== null)
		{
			return (new Result())->addError($error);
		}

		$entries = $this->entries($actorId, $date, $calendar);
		$stops = array_column($entries, 'stop');
		$remaining = count(array_filter($entries, static fn (array $entry): bool => $entry['pending']));

		return (new Result())->setData([
			'date' => $date,
			'today' => $calendar->today(),
			'remaining' => $remaining,
			'stops' => $stops,
			'issues' => $this->presentIssues($entries, $calendar),
		]);
	}

	/**
	 * @param array<int, Entry> $entries
	 * @return list<array{planLabel: string, issuedDate: string, issuedMinute: int, issuerName: string|null}>
	 */
	protected function presentIssues(array $entries, PortalDeliveryCalendar $calendar): array
	{
		$byRun = [];
		foreach ($entries as $entry)
		{
			$runId = $entry['stop']['runId'];
			$issuedAt = $entry['issuedAt'];
			if ($issuedAt === null || (isset($byRun[$runId]) && $byRun[$runId]['issuedAt'] >= $issuedAt))
			{
				continue;
			}

			$byRun[$runId] = [
				'planLabel' => $entry['stop']['planLabel'],
				'issuedAt' => $issuedAt,
				'issuerId' => $entry['issuerId'],
			];
		}

		$names = UserProvider::getInstance()->getNames(array_values(array_filter(array_column($byRun, 'issuerId'))));

		$issues = [];
		foreach ($byRun as $issue)
		{
			$moment = $calendar->dateTimeAt($issue['issuedAt']);
			$issues[] = [
				'planLabel' => $issue['planLabel'],
				'issuedDate' => $moment->format(self::DATE_FORMAT),
				'issuedMinute' => (int)$moment->format('G') * 60 + (int)$moment->format('i'),
				'issuerName' => $names[$issue['issuerId']] ?? null,
			];
		}

		return $issues;
	}

	protected function validateRequest(int $actorId, string $date, PortalDeliveryCalendar $calendar): ?Error
	{
		if (!$this->isActiveExecutor($actorId))
		{
			return new Error('Deliveries are unavailable', DeliveryErrorCode::UNAVAILABLE);
		}
		if (!$calendar->isValidDate($date))
		{
			return new Error('Invalid delivery date', DeliveryErrorCode::FIELD_INVALID);
		}

		return null;
	}

	/** @return array<int, Entry> */
	protected function entries(int $actorId, string $date, PortalDeliveryCalendar $calendar): array
	{
		$eligibility = new ExecutorEligibility($calendar);
		$day = new Date($date, self::DATE_FORMAT);
		$plans = $this->plansFor($actorId, $day, $date >= $calendar->yesterday());
		$submissions = new ExecutorSubmissionRepository();
		$history = $submissions->findByEmployeeDate($actorId, $day);
		$visits = (new VisitRepository())->getByIds(array_keys($plans + $history));

		$visitsOnPlan = $date < $calendar->yesterday() ? [] : array_intersect_key($visits, $plans);
		$stops = (new StopRepository())->listByActivityIds(array_keys($visitsOnPlan));
		$liveStops = $this->liveStops($actorId, $date, $eligibility, $visitsOnPlan, $stops, $plans);
		$recordedMarks = $history + $submissions->findByVisitIds(array_keys(array_diff_key($visitsOnPlan, $history)));

		$active = [];
		$completed = [];
		ksort($liveStops);
		foreach ($liveStops as $runStops)
		{
			foreach ((new ListOrder())->sort(array_values($runStops)) as $index => $stop)
			{
				$visitId = $stop['visitId'];
				if ($visitId === null)
				{
					continue;
				}
				$entry = $this->liveEntry(
					$eligibility,
					$date,
					$visitsOnPlan[$visitId],
					$stop,
					$plans[$visitId],
					$index + 1,
					$history[$visitId] ?? null,
					isset($recordedMarks[$visitId]),
				);
				if ($entry['pending'])
				{
					$active[$visitId] = $entry;
				}
				else
				{
					$completed[$visitId] = $entry;
				}
			}
		}

		foreach (array_diff_key($history, $completed) as $visitId => $submission)
		{
			$visit = $visits[$visitId] ?? null;
			if ($visit === null)
			{
				continue;
			}
			$completed[$visitId] = $this->historyEntry($visit, $submission, $plans[$visitId] ?? null);
		}
		uasort($completed, static fn (array $a, array $b): int =>
			[$a['stop']['runId'], $a['stop']['position'] ?? PHP_INT_MAX, $a['stop']['stopId']]
			<=> [$b['stop']['runId'], $b['stop']['position'] ?? PHP_INT_MAX, $b['stop']['stopId']]
		);

		return $active + $completed;
	}

	/** @return Entry|null */
	protected function entryFor(int $actorId, int $visitId, string $date, PortalDeliveryCalendar $calendar): ?array
	{
		$visit = (new VisitRepository())->get($visitId);
		if ($visit === null)
		{
			return null;
		}

		$submission = (new ExecutorSubmissionRepository())->findByVisit($visitId);
		$history = $submission !== null
			&& $submission['actorId'] === $actorId
			&& $submission['planDate']->format(self::DATE_FORMAT) === $date
				? $submission
				: null;
		if ($date >= $calendar->yesterday())
		{
			$live = $this->liveEntryFor($actorId, $date, $calendar, $visit, $history, $submission !== null);
			if ($live !== null)
			{
				return $live;
			}
		}
		if ($history === null)
		{
			return null;
		}

		$plan = (new ExecutorPlanRepository())->findByVisit($visitId);
		if ($plan !== null && ($plan['driverId'] !== $actorId || $plan['planDate']->format(self::DATE_FORMAT) !== $date))
		{
			$plan = null;
		}

		return $this->historyEntry($visit, $history, $plan);
	}

	/**
	 * @param StoredVisit $visit
	 * @param StoredSubmission|null $history
	 * @return Entry|null
	 */
	private function liveEntryFor(
		int $actorId,
		string $date,
		PortalDeliveryCalendar $calendar,
		array $visit,
		?array $history,
		bool $hasSubmission,
	): ?array
	{
		$repository = new StopRepository();
		$stop = $repository->getByVisit($visit['id']);
		$eligibility = new ExecutorEligibility($calendar);
		if ($stop === null || !$eligibility->isLive($stop, $visit, $actorId, $date, true))
		{
			return null;
		}

		$day = new Date($date, self::DATE_FORMAT);
		$runId = $stop['runId'];
		$runStops = [];
		foreach ($repository->listIssuedForDriverOn($actorId, $day, runId: $runId) as $runStop)
		{
			if ($runStop['visitId'] !== null)
			{
				$runStops[$runStop['visitId']] = $runStop;
			}
		}
		$plans = $this->plansFor($actorId, $day, true, $runId, array_keys($runStops));
		$visitId = $visit['id'];
		if (!isset($plans[$visitId]))
		{
			return null;
		}

		$otherVisits = array_diff(array_keys($plans), [$visitId]);
		$visits = [$visitId => $visit] + (new VisitRepository())->getByIds(array_values($otherVisits));
		$liveStops = $this->liveStops($actorId, $date, $eligibility, $visits, $runStops, $plans)[$runId] ?? [];
		if (!isset($liveStops[$visitId]))
		{
			return null;
		}

		foreach ((new ListOrder())->sort(array_values($liveStops)) as $index => $liveStop)
		{
			if ($liveStop['visitId'] === $visitId)
			{
				return $this->liveEntry(
					$eligibility, $date, $visit, $liveStop, $plans[$visitId], $index + 1, $history, $hasSubmission,
				);
			}
		}

		return null;
	}

	/**
	 * @param array<int, StoredVisit> $visits
	 * @param array<int, StoredStop> $stops
	 * @param array<int, StoredIssue> $plans
	 * @return array<int, array<int, StoredStop>>
	 */
	private function liveStops(
		int $actorId,
		string $date,
		ExecutorEligibility $eligibility,
		array $visits,
		array $stops,
		array $plans,
	): array
	{
		$dealIds = array_values(array_unique(array_column($visits, 'dealId')));
		$existingDeals = $this->dealReader()->existingIds($dealIds);
		$liveStops = [];
		foreach ($visits as $visitId => $visit)
		{
			$plan = $plans[$visitId];
			$stop = $stops[$visitId] ?? null;
			if (
				$stop !== null
				&& $this->matchesLivePlan(
					$eligibility, $actorId, $date, $visit, $stop, $plan, isset($existingDeals[$visit['dealId']]),
				)
			)
			{
				$liveStops[$stop['runId']][$visitId] = $stop;
			}
		}

		return $liveStops;
	}

	/**
	 * @param StoredVisit $visit
	 * @param StoredStop $stop
	 * @param StoredIssue $plan
	 */
	private function matchesLivePlan(
		ExecutorEligibility $eligibility,
		int $actorId,
		string $date,
		array $visit,
		array $stop,
		array $plan,
		bool $dealExists,
	): bool
	{
		return ExecutorPlanRepository::matchesStop($plan, $stop)
			&& $eligibility->isLive($stop, $visit, $actorId, $date, $dealExists)
			&& $eligibility->isTimelyIssue($date, $plan['firstIssuedAt'])
		;
	}

	/**
	 * @param StoredVisit $visit
	 * @param StoredStop $stop
	 * @param StoredIssue $plan
	 * @param StoredSubmission|null $submission
	 * @return Entry
	 */
	private function liveEntry(
		ExecutorEligibility $eligibility,
		string $date,
		array $visit,
		array $stop,
		array $plan,
		int $position,
		?array $submission,
		bool $hasSubmission,
	): array
	{
		$canMark = !$hasSubmission && $eligibility->canMarkOn($date, $plan['firstIssuedAt']);
		$canCorrect = $submission !== null
			&& $submission['runId'] === $stop['runId']
			&& $submission['stopId'] === $stop['id']
			&& $eligibility->canCorrectOn($submission['submittedAt'])
		;
		$hasFinalResult = in_array($visit['deliveryStatus'], [
			StopRepository::DELIVERY_STATUS_DELIVERED,
			StopRepository::DELIVERY_STATUS_NOT_DELIVERED,
		], true);

		return [
			'stop' => $this->present($visit, $stop['runId'], $stop['id'], $position, $submission, $canMark, $canCorrect),
			'visit' => $visit,
			'issuerId' => $plan['issuerId'] > 0 ? $plan['issuerId'] : null,
			'issuedAt' => $plan['issuedAt']->getTimestamp(),
			'submission' => $submission,
			'pending' => !$hasFinalResult && !$hasSubmission,
		];
	}

	/**
	 * @param StoredVisit $visit
	 * @param StoredSubmission $submission
	 * @param StoredIssue|null $plan
	 * @return Entry
	 */
	private function historyEntry(array $visit, array $submission, ?array $plan): array
	{
		$issue = $plan !== null && $plan['stopId'] === $submission['stopId'] && $plan['runId'] === $submission['runId']
			? $plan
			: null;

		return [
			'stop' => $this->present($visit, $submission['runId'], $submission['stopId'], null, $submission),
			'visit' => $visit,
			'issuerId' => ($issue['issuerId'] ?? 0) > 0 ? $issue['issuerId'] : null,
			'issuedAt' => isset($issue['issuedAt']) ? $issue['issuedAt']->getTimestamp() : null,
			'submission' => $submission,
			'pending' => false,
		];
	}

	/**
	 * @param list<int>|null $visitIds The visits of the target run when reading a card.
	 * @return array<int, StoredIssue>
	 */
	private function plansFor(
		int $actorId,
		Date $date,
		bool $includeLegacy,
		?int $runId = null,
		?array $visitIds = null,
	): array
	{
		$repository = new ExecutorPlanRepository();
		$plans = array_column($repository->findByEmployeeDate($actorId, $date, $visitIds), null, 'visitId');
		if (!$includeLegacy)
		{
			return $plans;
		}

		$issuedStops = (new StopRepository())->listIssuedForDriverOn($actorId, $date, sharedOnly: true, runId: $runId);
		$withoutDayPlan = array_filter($issuedStops, static fn (array $stop): bool => !isset($plans[$stop['visitId']]));

		return $plans + array_column($repository->findIssuesForStops($withoutDayPlan), null, 'visitId');
	}

	/**
	 * @param StoredVisit $visit
	 * @param StoredSubmission|null $submission
	 * @return ExecutorStop
	 */
	private function present(
		array $visit,
		int $runId,
		int $stopId,
		?int $position,
		?array $submission,
		bool $canMark = false,
		bool $canCorrect = false,
	): array
	{
		return [
			'visitId' => $visit['id'],
			'runId' => $runId,
			'stopId' => $stopId,
			'planLabel' => (string)$runId,
			'position' => $position,
			'timeFrom' => $visit['windowFrom'],
			'timeTo' => $visit['windowTo'],
			'address' => $visit['address'],
			'coordinates' => $visit['latitude'] === null || $visit['longitude'] === null ? null : [
				'latitude' => $visit['latitude'],
				'longitude' => $visit['longitude'],
			],
			'status' => $visit['deliveryStatus'] ?? 'planned',
			'reason' => $this->presentReason($visit, $submission),
			'markTime' => $submission === null ? null : $submission['submittedAt']->getTimestamp(),
			'canMark' => $canMark,
			'canCorrect' => $canCorrect,
			'revision' => $submission['executorRevision'] ?? null,
		];
	}

	/**
	 * @param StoredVisit $visit
	 * @param StoredSubmission|null $submission
	 * @return array{code: string}|array{text: string}|null
	 */
	private function presentReason(array $visit, ?array $submission): ?array
	{
		if ($visit['deliveryStatus'] !== StopRepository::DELIVERY_STATUS_NOT_DELIVERED)
		{
			return null;
		}

		if ($visit['resultSource'] === VisitRepository::RESULT_SOURCE_MOBILE)
		{
			$reason = ($submission['executorStatus'] ?? null) === StopRepository::DELIVERY_STATUS_NOT_DELIVERED
				? $submission['executorReason']
				: null;

			$text = $reason === 'other' ? ($submission['executorReasonText'] ?? null) : null;

			return $text !== null ? ['text' => $text] : ($reason === null ? null : ['code' => $reason]);
		}

		return $visit['deliveryReason'] === null ? null : ['text' => $visit['deliveryReason']];
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function isActiveExecutor(int $actorId): bool
	{
		$access = new EmployeeRouteAccessService();

		return $access->isIntranetUser($actorId) && $access->isActiveEmployee($actorId);
	}

	protected function portalCalendar(): PortalDeliveryCalendar
	{
		return new PortalDeliveryCalendar();
	}
}
