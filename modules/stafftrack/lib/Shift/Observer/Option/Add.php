<?php

namespace Bitrix\StaffTrack\Shift\Observer\Option;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;
use Bitrix\StaffTrack\Dictionary\Location;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Dictionary\Status;
use Bitrix\StaffTrack\Internal\Service\CheckIn\DialogSelectionWriter;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Service\OptionService;
use Bitrix\StaffTrack\Shift\Observer\ObserverInterface;
use Bitrix\StaffTrack\Shift\ShiftDto;

class Add implements ObserverInterface
{
	private OptionService $service;
	private OptionProvider $provider;
	private ShiftDto $shiftDto;

	public function __construct()
	{
		$this->provider = OptionProvider::getInstance();
		$this->service = OptionService::getInstance();
	}

	/**
	 * @param ShiftDto $shiftDto
	 * @return void
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function update(ShiftDto $shiftDto): void
	{
		$this->shiftDto = $shiftDto;

		if ($this->shiftDto->timezoneOffset !== null)
		{
			$this->saveOption(
				Option::TIMEZONE_OFFSET,
				(string)$this->shiftDto->timezoneOffset
			);
		}

		if ($this->shiftDto->skipOptions === true)
		{
			return;
		}

		$this->saveStateOption();

		if (!empty($this->shiftDto->dialogId))
		{
			(new DialogSelectionWriter())->save($this->shiftDto->userId, [$this->shiftDto->dialogId]);
		}

		if (!empty($this->shiftDto->message))
		{
			$this->saveOption(
				Option::DEFAULT_MESSAGE,
				$this->shiftDto->message
			);
		}

		$location = $this->shiftDto->location;
		if (!empty($location))
		{
			if (Location::tryFrom($location))
			{
				$this->saveOption(
					Option::DEFAULT_LOCATION,
					$location
				);
			}
			else
			{
				$this->saveOption(
					Option::DEFAULT_LOCATION,
					Location::CUSTOM->value,
				);

				$this->saveOption(
					Option::DEFAULT_CUSTOM_LOCATION,
					$location,
				);
			}
		}

		$this->provider->invalidateCache($this->shiftDto->userId);
	}

	/**
	 * @return void
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private function saveStateOption(): void
	{
		if (Status::isWorkingStatus($this->shiftDto->status))
		{
			$this->saveOption(
				Option::SEND_MESSAGE,
				!empty($this->shiftDto->message) ? 'Y' : 'N',
			);
		}

		$this->saveOption(
			Option::SEND_GEO,
			!empty($this->shiftDto->address) && !empty($this->shiftDto->geoImageUrl) ? 'Y' : 'N',
		);
	}

	/**
	 * @param Option $optionEnum
	 * @param string $value
	 * @return void
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private function saveOption(Option $optionEnum, string $value): void
	{
		$option = $this->provider->getOption($this->shiftDto->userId, $optionEnum);

		if ($option !== null && $option->getValue() === $value)
		{
			return;
		}

		$this->service->save($this->shiftDto->userId, $optionEnum, $value);
	}
}