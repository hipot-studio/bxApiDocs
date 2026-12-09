<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * MAP-01: button slot -> output port id -> task user status.
 *
 * The slot is assigned when a button is created and never reused, so the port a saved template
 * links to stays the same when buttons are reordered. Wire values repeat CBPTaskUserStatus
 * (Yes 1, No 2, Cancel 4); status Ok (3) is not used by the node. They are declared here as plain
 * ints to keep the entity layer independent of the legacy global class, and a unit test asserts
 * both sides stay in step.
 */
final class ButtonSlotMap
{
	public const MAX_BUTTONS = 3;

	private const MAP = [
		0 => ['port' => 'o0', 'userStatus' => 1],
		1 => ['port' => 'o1', 'userStatus' => 2],
		2 => ['port' => 'o2', 'userStatus' => 4],
	];

	public static function isValidSlot(int $slot): bool
	{
		return array_key_exists($slot, self::MAP);
	}

	public static function portId(int $slot): ?string
	{
		return self::MAP[$slot]['port'] ?? null;
	}

	public static function userStatus(int $slot): ?int
	{
		return self::MAP[$slot]['userStatus'] ?? null;
	}

	public static function slotByUserStatus(int $userStatus): ?int
	{
		foreach (self::MAP as $slot => $row)
		{
			if ($row['userStatus'] === $userStatus)
			{
				return $slot;
			}
		}

		return null;
	}

	/**
	 * @return list<int>
	 */
	public static function slots(): array
	{
		return array_keys(self::MAP);
	}
}
