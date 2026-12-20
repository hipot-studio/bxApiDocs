<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\Intranet;

use Bitrix\Call\Counter;

/**
 * The single public surface of the unseen missed calls counter for the menu files of module intranet.
 *
 * Counter access delegates to Bitrix\Call\Counter: the code of the counter and the site marker stay
 * arguments of that class alone, so a badge can never end up addressing a row the publication does
 * not write to.
 */
class SyncMenuCounter
{
	public static function isAvailable(): bool
	{
		return SyncPageRouter::isCallsPageAvailable();
	}

	/**
	 * Code of the counter row a menu item subscribes its badge to.
	 *
	 * @return string
	 */
	public static function getCounterId(): string
	{
		return Counter::PORTAL_COUNTER_CODE;
	}

	public static function getAvailableCounterId(): ?string
	{
		return self::isAvailable() ? self::getCounterId() : null;
	}

	/**
	 * Number of unseen missed calls of the user; zero while they have no counter row yet.
	 *
	 * @param int $userId
	 * @return int
	 */
	public static function getCounterValue(int $userId): int
	{
		return Counter::readPortalValue($userId);
	}
}
