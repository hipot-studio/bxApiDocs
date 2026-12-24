<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\WorkdayStart;

use Bitrix\Main\Type\Date;
use Bitrix\Timeman\Model\Schedule\ShiftPlan\ShiftPlan;
use Bitrix\Timeman\Model\Schedule\ShiftPlan\ShiftPlanTable;
use Bitrix\Timeman\Provider\Schedule\ShiftPlanProvider;

/**
 * The shift plan of one user over a range of dates for the shift search, which asks the plan about each shift and
 * date one by one: the active assignments of the range are read by one query of the provider it wraps, on the first
 * lookup of a date of the range. A lookup of another user or of a date out of the range goes to that provider.
 */
class PreloadedShiftPlanProvider extends ShiftPlanProvider
{
	/** @var array<string, ShiftPlan>|null the assignments of the range by the shift and the date */
	private ?array $plansByKey = null;

	private readonly string $dateFrom;
	private readonly string $dateTo;

	public function __construct(
		private readonly ShiftPlanProvider $provider,
		private readonly int $userId,
		Date $dateFrom,
		Date $dateTo,
	)
	{
		$this->dateFrom = $dateFrom->format(ShiftPlanTable::DATE_FORMAT);
		$this->dateTo = $dateTo->format(ShiftPlanTable::DATE_FORMAT);
	}

	/**
	 * @param int|string $shiftId
	 * @param int|string $userId
	 * @param Date|null $dateAssigned
	 * @return ShiftPlan|null
	 */
	public function findActiveByComplexId($shiftId, $userId, $dateAssigned)
	{
		if (!($dateAssigned instanceof Date))
		{
			return null;
		}

		$date = $dateAssigned->format(ShiftPlanTable::DATE_FORMAT);
		if ((int)$userId !== $this->userId || $date < $this->dateFrom || $date > $this->dateTo)
		{
			return $this->provider->findActiveByComplexId($shiftId, $userId, $dateAssigned);
		}

		return $this->getPlansByKey()[$this->buildKey((int)$shiftId, $date)] ?? null;
	}

	/**
	 * @return array<string, ShiftPlan>
	 */
	private function getPlansByKey(): array
	{
		if ($this->plansByKey === null)
		{
			$this->plansByKey = [];
			$plans = $this->provider->findAllByUserDates(
				$this->userId,
				new Date($this->dateFrom, ShiftPlanTable::DATE_FORMAT),
				new Date($this->dateTo, ShiftPlanTable::DATE_FORMAT),
			);
			foreach ($plans as $plan)
			{
				$key = $this->buildKey(
					(int)$plan->getShiftId(),
					$plan->getDateAssigned()->format(ShiftPlanTable::DATE_FORMAT),
				);
				$this->plansByKey[$key] = $plan;
			}
		}

		return $this->plansByKey;
	}

	private function buildKey(int $shiftId, string $date): string
	{
		return $shiftId . '-' . $date;
	}
}
