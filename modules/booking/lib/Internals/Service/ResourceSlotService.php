<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service;

use Bitrix\Booking\Entity\Slot\Range;
use Bitrix\Booking\Entity\Slot\RangeCollection;
use Bitrix\Booking\Internals\Integration\Calendar\CompanyScheduleProvider;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class ResourceSlotService
{
	public function __construct(
		private readonly CompanyScheduleProvider $companyScheduleProvider,
	)
	{
	}

	public function fillFromCompanySchedule(RangeCollection $rangeCollection): void
	{
		/** @var Range $range */
		foreach ($rangeCollection as $range)
		{
			if (!$range->isCompanySchedule())
			{
				continue;
			}

			$range->applyCompanyWorkTime($this->companyScheduleProvider->get());
		}
	}

	public function check(RangeCollection $rangeCollection): Result
	{
		$result = new Result();

		if ($rangeCollection->isEmpty())
		{
			return $result;
		}

		if ($this->hasCompanyScheduleRange($rangeCollection) && $rangeCollection->count() > 1)
		{
			return $result->addError(new Error('Company schedule can be used only as a single slot range'));
		}

		/** @var Range $range */
		foreach ($rangeCollection as $range)
		{
			if (!$range->isCompanySchedule() && !$range->hasTime())
			{
				return $result->addError(new Error('Slot range time is required without the company schedule'));
			}
		}

		return $result;
	}

	private function hasCompanyScheduleRange(RangeCollection $rangeCollection): bool
	{
		/** @var Range $range */
		foreach ($rangeCollection as $range)
		{
			if ($range->isCompanySchedule())
			{
				return true;
			}
		}

		return false;
	}
}
