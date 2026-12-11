<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Resource;

use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Exception\InvalidArgumentException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The rule of the unavailability period: a pair of boundaries on the resource, an empty beginning meaning now.
 * isUnavailableNow() answers "does the resource work now", getUnavailablePeriod() and hits() - "is this time closed".
 */
class ResourceUnavailabilityService
{
	/**
	 * How far ahead a resource may be closed: beyond that the moment is a broken value, not a decision.
	 */
	public const MAX_HORIZON_YEARS = 5;

	/**
	 * How many bookings one request sorts out: each one runs a transaction of its own, so a long period times out.
	 */
	public const CHUNK_SIZE = 100;

	/**
	 * Bounded by the end alone: ordering the two would refuse the empty window an already closed period returns.
	 *
	 * @throws InvalidArgumentException
	 */
	public function checkEndIsWithinBounds(int $until, int $now): void
	{
		if ($until <= $now)
		{
			throw new InvalidArgumentException('Unavailability period must end in the future');
		}

		if ($until > $this->getMaxMoment($now))
		{
			throw new InvalidArgumentException(
				'Unavailability period must be within ' . self::MAX_HORIZON_YEARS . ' years from now',
			);
		}
	}

	/**
	 * A beginning in the past is not refused: it means the same as an empty one, and extensions send it back.
	 *
	 * @throws InvalidArgumentException
	 */
	public function checkPeriodIsWithinBounds(int|null $from, int $until, int $now): void
	{
		$this->checkEndIsWithinBounds($until, $now);

		if ($from === null)
		{
			return;
		}

		if ($from >= $until)
		{
			throw new InvalidArgumentException('Unavailability period must begin before it ends');
		}

		if ($from > $this->getMaxMoment($now))
		{
			throw new InvalidArgumentException(
				'Unavailability period must be within ' . self::MAX_HORIZON_YEARS . ' years from now',
			);
		}
	}

	public function getMaxMoment(int $now): int
	{
		return $this->createMoment($now)->modify('+' . self::MAX_HORIZON_YEARS . ' years')->getTimestamp();
	}

	/**
	 * A resource whose period is still ahead works: hiding it earlier would cost every booking until then.
	 */
	public function isUnavailableNow(Resource $resource, int $now): bool
	{
		$from = $this->getEffectiveFrom($resource, $now);

		return $from !== null && $from <= $now;
	}

	/**
	 * A period not yet begun is closed all the same, or the one sorted out today fills up before it starts.
	 */
	public function getUnavailablePeriod(Resource $resource, int $now): DatePeriod|null
	{
		$from = $this->getEffectiveFrom($resource, $now);
		$until = $resource->getUnavailableUntil();

		if ($from === null || $from >= $until)
		{
			return null;
		}

		return new DatePeriod($this->createMoment($from), $this->createMoment($until));
	}

	/**
	 * The part already closed is empty for certain, so a wider read finds the same rows without interval arithmetic.
	 */
	public function getPeriodToExamine(
		Resource $resource,
		int|null $requestedFrom,
		int $requestedUntil,
		int $now,
	): DatePeriod|null
	{
		$from = max($requestedFrom ?? $now, $now);
		if ($from >= $requestedUntil)
		{
			return null;
		}

		$storedFrom = $this->getEffectiveFrom($resource, $now);
		if (
			$storedFrom !== null
			&& $storedFrom <= $from
			&& $requestedUntil <= $resource->getUnavailableUntil()
		)
		{
			return null;
		}

		return new DatePeriod($this->createMoment($from), $this->createMoment($requestedUntil));
	}

	public function hits(DatePeriod $period, Resource $resource, int $now): bool
	{
		$unavailablePeriod = $this->getUnavailablePeriod($resource, $now);
		if ($unavailablePeriod === null)
		{
			return false;
		}

		return
			$period->getDateTo()->getTimestamp() > $unavailablePeriod->getDateFrom()->getTimestamp()
			&& $period->getDateFrom()->getTimestamp() < $unavailablePeriod->getDateTo()->getTimestamp()
		;
	}

	public function hitsAny(DatePeriod $period, ResourceCollection $resourceCollection, int $now): bool
	{
		/** @var Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			if ($this->hits($period, $resource, $now))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The one place an empty or past beginning turns into now, or the occupancy reaches back into the past.
	 */
	private function getEffectiveFrom(Resource $resource, int $now): int|null
	{
		$until = $resource->getUnavailableUntil();
		if ($until === null || $until <= $now)
		{
			return null;
		}

		return max($resource->getUnavailableFrom() ?? $now, $now);
	}

	private function createMoment(int $timestamp): DateTimeImmutable
	{
		return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimestamp($timestamp);
	}
}
