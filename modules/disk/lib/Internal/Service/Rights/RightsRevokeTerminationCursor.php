<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Rights;

/**
 * Where the termination of sessions after a revoke goes on: after the object it stopped at when its time ran out,
 * carrying whether a drop failed earlier in the same round over the subtree, or - as a new round - from the start,
 * to repeat the drops which failed: over the whole subtree, or over its documents waiting for a repeated drop only
 * when the cursor of the new round carries failures, see self::PENDING.
 *
 * The subtree is gone over a depth after another and by id at a depth, so the place is the depth and the id of the
 * row; the round ends with the documents moved since it started, by id, at the depth self::MOVED. A cursor written
 * before the depth was kept has none: it tells no place in that order.
 */
final class RightsRevokeTerminationCursor
{
	/**
	 * The last step of a round: the documents of the subtree moved since the round started. A document moved to a
	 * depth already gone over would be missed by the round otherwise.
	 */
	public const MOVED = -2;

	/**
	 * The only step of a round repeating the drops which failed: the documents of the subtree with sessions waiting
	 * for their drop, by id. A cursor of a new round carrying failures starts such a round.
	 */
	public const PENDING = -3;

	/**
	 * @param bool|null $continuation whether the cursor goes on with the round rather than starts a new one; null
	 *     tells it by an object to resume after, the way a cursor written before the flag existed means it
	 * @param int|null $resumeDepth the depth of the object to resume after, the object of the revoke being 0, or
	 *     self::MOVED; null for a cursor written before the depth was kept
	 * @param int|null $roundStartedAt the timestamp the round started at, kept together with the depth
	 */
	public function __construct(
		public readonly int $resumeAfterId = 0,
		public readonly bool $hasFailures = false,
		private readonly ?bool $continuation = null,
		public readonly ?int $resumeDepth = null,
		public readonly ?int $roundStartedAt = null,
	)
	{
	}

	public function isContinuation(): bool
	{
		return $this->continuation ?? $this->resumeAfterId > 0;
	}
}
