<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

/**
 * One call of Sync as the person has it ({@see SyncCallSource}).
 *
 * - `id` - the id of the row of the person in the history of Sync; the journal hands it out with the sign minus;
 * - `initiatorUserId` - null when the start of the call was not known before its end;
 * - `startedAt` - unix seconds, the time the journal orders the call by;
 * - `outcome` - the word of the end as it came, null while the call is not finished;
 * - `isMissed` - missed by this person;
 * - `isSeen` - marked seen by this person; a missed call not seen is unseen in the journal.
 */
final class SyncCallEntry
{
	public const
		KIND_DIRECT = 'direct',
		KIND_GROUP = 'group'
	;

	public const OUTCOME_DECLINED = 'declined';

	public const OUTCOME_HELD = 'held';

	public function __construct(
		public readonly int $id,
		public readonly int $chatId,
		public readonly string $kind,
		public readonly ?int $initiatorUserId,
		public readonly int $startedAt,
		public readonly ?int $durationSec,
		public readonly ?string $outcome,
		public readonly bool $isMissed,
		public readonly bool $isSeen = false,
	)
	{
	}
}
