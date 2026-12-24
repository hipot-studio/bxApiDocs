<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\UsageMark;

use Bitrix\Main\Config\Option;
use Bitrix\Rest\Internal\Entity\UsageDirection;

class DailyMarkSlots
{
	public const SLOTS_PER_DAY = 2;
	private const MODULE_ID = 'rest';
	private const OPTION_PREFIX = 'usage_mark_';

	public function hasFreeSlot(UsageDirection $direction, string $day): bool
	{
		return $this->isSlotFree($direction, self::SLOTS_PER_DAY, $day);
	}

	/**
	 * Claims a free slot of the day. Called off the response: from the background job of the hit,
	 * and for outgoing events also synchronously from the CLI worker of the imconnector message queue
	 * (EventSender::sendQueued()).
	 * Not atomic: jobs that reload the options before each other's slot is written may both claim;
	 * such extra marks are rare and each of them is a real call.
	 */
	public function claim(UsageDirection $direction, string $day): bool
	{
		$this->reloadOptions($direction, $day);

		for ($slot = 1; $slot <= self::SLOTS_PER_DAY; $slot++)
		{
			if ($this->isSlotFree($direction, $slot, $day))
			{
				Option::set(self::MODULE_ID, $this->getOptionName($direction, (string)$slot), $day);

				return true;
			}
		}

		return false;
	}

	protected function reloadOptions(UsageDirection $direction, string $day): void
	{
		/*
		 * Option::set() drops the in-process snapshot of the module options,
		 * so the slots read after it come from the DB and not from the snapshot taken at the start of the hit.
		 */
		Option::set(self::MODULE_ID, $this->getOptionName($direction, 'check'), $day);
	}

	private function isSlotFree(UsageDirection $direction, int $slot, string $day): bool
	{
		$slotDay = (string)$this->getSlotDay($direction, $slot);
		if ($slotDay === '')
		{
			return true;
		}

		/*
		 * the next day is written by a process whose PHP timezone has already passed midnight, it keeps the slot taken;
		 * any other day, including a distant or broken one, frees the slot
		 */
		return $slotDay !== $day && $slotDay !== $this->getNextDay($day);
	}

	private function getNextDay(string $day): ?string
	{
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
		if ($date === false || $date->format('Y-m-d') !== $day)
		{
			return null;
		}

		return $date->modify('+1 day')->format('Y-m-d');
	}

	private function getSlotDay(UsageDirection $direction, int $slot): ?string
	{
		return Option::getRealValue(self::MODULE_ID, $this->getOptionName($direction, (string)$slot), siteId: '');
	}

	private function getOptionName(UsageDirection $direction, string $suffix): string
	{
		return self::OPTION_PREFIX . $direction->value . '_' . $suffix;
	}
}
