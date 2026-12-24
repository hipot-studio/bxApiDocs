<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredVisit from VisitRepository
 */
final class ExecutorEligibility
{
	public function __construct(private readonly PortalDeliveryCalendar $calendar = new PortalDeliveryCalendar())
	{
	}

	public function isTimelyIssue(string $date, DateTime $firstIssuedAt): bool
	{
		return $this->calendar->dateAt($firstIssuedAt->getTimestamp()) <= $date;
	}

	public function canMarkOn(string $date, DateTime $firstIssuedAt): bool
	{
		return ($date === $this->calendar->today() || $date === $this->calendar->yesterday())
			&& $this->isTimelyIssue($date, $firstIssuedAt)
		;
	}

	public function canCorrectOn(DateTime $submittedAt): bool
	{
		return $this->calendar->dateAt($submittedAt->getTimestamp()) === $this->calendar->today();
	}

	public static function hasCoordinates(?float $latitude, ?float $longitude): bool
	{
		return $latitude !== null && $longitude !== null
			&& is_finite($latitude) && is_finite($longitude)
			&& abs($latitude) <= 90.0 && abs($longitude) <= 180.0
			&& ($latitude !== 0.0 || $longitude !== 0.0)
		;
	}

	/**
	 * @param StoredStop $stop
	 * @param StoredVisit $visit
	 */
	public function isLive(array $stop, array $visit, int $actorId, string $date, bool $dealExists): bool
	{
		return $dealExists
			&& $stop['driverId'] === $actorId
			&& $stop['issueId'] !== null
			&& $stop['visitId'] === $visit['id']
			&& $stop['dealId'] === $visit['dealId']
			&& $stop['deliveryDate']->format('Y-m-d') === $date
			&& $visit['date']->format('Y-m-d') === $date
			&& $visit['state'] === VisitRepository::STATE_ACTIVE
			&& $visit['cancelledBy'] === null
			&& $visit['activityId'] !== null
			&& !$visit['isActivityDeleted']
			&& self::hasCoordinates($visit['latitude'], $visit['longitude'])
		;
	}
}
