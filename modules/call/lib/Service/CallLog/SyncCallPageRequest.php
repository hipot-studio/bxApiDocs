<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

/**
 * What a page of the calls of Sync is read by ({@see SyncCallSource::page()}).
 *
 * - `beforeStartedAt` - the position, unix seconds; null - from the newest call;
 * - `beforeId` - null: the calls started at the position or before it, the whole second of the position included;
 *   an id of a row: the calls behind that row in the order of the page;
 * - `conditions` - null: no condition, the calls without a known initiator included; a list: a call of any of them;
 * - `chatIds` - null: the calls of any chat; a list: of these chats alone.
 *
 * An empty list of conditions or of chats answers nothing; the merge does not ask such a page at all.
 */
final class SyncCallPageRequest
{
	/**
	 * @param list<SyncCallCondition>|null $conditions
	 * @param list<int>|null $chatIds
	 */
	public function __construct(
		public readonly int $userId,
		public readonly int $limit,
		public readonly ?int $beforeStartedAt = null,
		public readonly ?int $beforeId = null,
		public readonly ?array $conditions = null,
		public readonly ?array $chatIds = null,
	)
	{
	}
}
