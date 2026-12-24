<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

/**
 * Reads the list of the slots of the time of a visit the portal offers: from one to twelve slots, each starts and
 * ends at a whole minute of one day and starts before it ends, no pair of the start and the end twice. Slots may
 * overlap: the list is a choice of times, not a split of the day.
 *
 * @phpstan-type VisitSlot array{from: int, to: int}
 */
class VisitSlotRule
{
	public const MIN_COUNT = 1;
	public const MAX_COUNT = 12;

	private const MINUTES_IN_DAY = 1440;

	/**
	 * @param mixed $slots a list of {from, to} in minutes from midnight; minutes may come as digits
	 * @return list<VisitSlot>|null sorted by the start and then by the end; null when the list breaks the rule
	 */
	public function read(mixed $slots): ?array
	{
		if (!is_array($slots) || count($slots) < self::MIN_COUNT || count($slots) > self::MAX_COUNT)
		{
			return null;
		}

		$read = [];
		foreach ($slots as $slot)
		{
			$slot = $this->readSlot($slot);
			if ($slot === null)
			{
				return null;
			}

			$key = $slot['from'] . '-' . $slot['to'];
			if (isset($read[$key]))
			{
				return null;
			}

			$read[$key] = $slot;
		}

		$read = array_values($read);
		usort(
			$read,
			static fn (array $left, array $right): int
				=> [$left['from'], $left['to']] <=> [$right['from'], $right['to']],
		);

		return $read;
	}

	/**
	 * @return VisitSlot|null
	 */
	private function readSlot(mixed $slot): ?array
	{
		if (!is_array($slot))
		{
			return null;
		}

		$from = $this->readMinute($slot['from'] ?? null);
		$to = $this->readMinute($slot['to'] ?? null);
		if ($from === null || $to === null || $from >= $to)
		{
			return null;
		}

		return ['from' => $from, 'to' => $to];
	}

	private function readMinute(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^\d+$/', $value))
		{
			$value = (int)$value;
		}

		if (!is_int($value) || $value < 0 || $value > self::MINUTES_IN_DAY)
		{
			return null;
		}

		return $value;
	}
}
