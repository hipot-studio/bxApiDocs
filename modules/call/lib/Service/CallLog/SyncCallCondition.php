<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

/**
 * Facts a call of Sync must have together to stand under a tab of the journal; a fact left null is not asked.
 *
 * - `side` - self: the person started the call; other: the initiator is known and is somebody else. A call whose
 *   initiator is not known has no side, so no condition takes it;
 * - `missed` - the person missed the call;
 * - `declined` - the call ended with the outcome "declined".
 */
final class SyncCallCondition
{
	public const
		SIDE_SELF = 'self',
		SIDE_OTHER = 'other'
	;

	public function __construct(
		public readonly string $side,
		public readonly ?bool $missed = null,
		public readonly ?bool $declined = null,
	)
	{
	}
}
