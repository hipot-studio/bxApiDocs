<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Rights;

/**
 * Where the termination of sessions after a revoke goes on: after the object it stopped at when its time ran out,
 * carrying whether a drop failed earlier in the same round over the subtree, or - as a new round - from the start,
 * to repeat the drops which failed.
 */
final class RightsRevokeTerminationCursor
{
	/**
	 * @param bool|null $continuation whether the cursor goes on with the round rather than starts a new one; null
	 *     tells it by an object to resume after, the way a cursor written before the flag existed means it
	 */
	public function __construct(
		public readonly int $resumeAfterId = 0,
		public readonly bool $hasFailures = false,
		private readonly ?bool $continuation = null,
	)
	{
	}

	public function isContinuation(): bool
	{
		return $this->continuation ?? $this->resumeAfterId > 0;
	}
}
