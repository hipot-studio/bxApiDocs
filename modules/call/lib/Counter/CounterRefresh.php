<?php

namespace Bitrix\Call\Counter;

/**
 * What a recount of the missed-calls badge under its per-user lock came to ({@see \Bitrix\Call\Counter::refresh()}).
 *
 * A refresh that found the lock held by another process has counted and stored nothing: count and isChanged of
 * lockBusy() mean nothing then and must not be read - isLockBusy is asked first.
 *
 * @internal
 */
final class CounterRefresh
{
	/**
	 * @param int $count The recount, stored under the lock
	 * @param bool $isChanged Whether the badge held another number and was rewritten with the recount
	 * @param bool $isLockBusy Whether the lock was held by another process
	 */
	private function __construct(
		public readonly int $count,
		public readonly bool $isChanged,
		public readonly bool $isLockBusy,
	)
	{
	}

	public static function counted(int $count, bool $isChanged): self
	{
		return new self($count, $isChanged, false);
	}

	public static function lockBusy(): self
	{
		return new self(0, false, true);
	}
}
