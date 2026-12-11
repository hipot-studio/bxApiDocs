<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository\ORM\Mapper;

use Bitrix\Booking\Entity\Slot\Range;
use Bitrix\Booking\Entity\Slot\RangeCollection;
use Bitrix\Booking\Internals\Integration\Calendar\CompanyScheduleProvider;
use Bitrix\Booking\Internals\Model\EO_ResourceSettings;
use Bitrix\Booking\Internals\Model\EO_ResourceSettings_Collection;
use Bitrix\Booking\Internals\Model\ResourceSettingsTable;
use Bitrix\Main\Web\Json;

class ResourceSlotMapper
{
	public function __construct(
		private readonly CompanyScheduleProvider $companyScheduleProvider,
	)
	{
	}

	public function convertFromOrm(EO_ResourceSettings_Collection|null $collection): RangeCollection
	{
		$slotRanges = [];

		if ($collection)
		{
			foreach ($collection as $ormSlotSetting)
			{
				$slotRanges[] = $this->convertRangeFromOrm($ormSlotSetting);
			}
		}

		return new RangeCollection(...$slotRanges);
	}

	public function convertToOrm(Range $range): EO_ResourceSettings
	{
		// do not include ::wakeup call here since range is immutable
		$ormSlotRange = ResourceSettingsTable::createObject();

		$ormSlotRange
			->setResourceId($range->getResourceId())
			->setTimezone($range->getTimezone())
			->setSlotSize($range->getSlotSize())
		;

		if (!$range->isCompanySchedule())
		{
			$ormSlotRange
				->setWeekdays(Json::encode($range->getWeekDays()))
				->setTimeFrom($range->getFrom())
				->setTimeTo($range->getTo())
			;
		}

		return $ormSlotRange;
	}

	private function convertRangeFromOrm(EO_ResourceSettings $ormSlotSetting): Range
	{
		$range = (new Range())
			->setId($ormSlotSetting->getId())
			->setResourceId($ormSlotSetting->getResourceId())
			->setTimezone($ormSlotSetting->getTimezone())
			->setSlotSize($ormSlotSetting->getSlotSize())
		;

		$timeFrom = $ormSlotSetting->getTimeFrom();
		$timeTo = $ormSlotSetting->getTimeTo();

		if ($timeFrom === null && $timeTo === null)
		{
			$companyWorkTime = $this->companyScheduleProvider->get();

			return $range
				->setIsCompanySchedule(true)
				->applyCompanyWorkTime($companyWorkTime)
			;
		}

		$range
			->setFrom((int)$timeFrom)
			->setTo((int)$timeTo)
		;

		$weekDays = $this->decodeWeekDays($ormSlotSetting->getWeekdays());
		if ($weekDays)
		{
			$range->setWeekDays($weekDays);
		}

		return $range;
	}

	private function decodeWeekDays(string|null $encodedWeekDays): array
	{
		if ($encodedWeekDays === null || $encodedWeekDays === '')
		{
			return [];
		}

		return (array)Json::decode($encodedWeekDays);
	}
}
