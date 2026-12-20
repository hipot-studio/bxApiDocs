<?php

namespace Bitrix\Call\Counter;

/**
 * What one publication of the missed-calls counter of a user came to
 * ({@see \Bitrix\Call\Service\CallLogService::publishCounter()}).
 *
 * Unlike a refresh, a publication counts on either side of the lock of the badge: past a busy lock it counts by
 * itself, so count is always the number it decided on. A busy lock means only that nothing was stored, and the
 * last word on the badge is left to the caller.
 *
 * @internal
 */
final class CounterPublication
{
	/**
	 * @param int $count The number that went out, or the counted one when nothing was pushed
	 * @param bool $isLockBusy Whether the lock of the badge was held by another process, so nothing was stored
	 */
	public function __construct(
		public readonly int $count,
		public readonly bool $isLockBusy,
	)
	{
	}
}
