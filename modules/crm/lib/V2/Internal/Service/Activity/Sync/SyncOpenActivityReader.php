<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Sync;

use Bitrix\Crm\Activity\Provider\Sync;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\V2\Internal\Integration\Im\SyncChatAccess;
use Bitrix\Main\Type\DateTime;

/**
 * Not final: a test seam.
 *
 * @internal
 */
class SyncOpenActivityReader
{
	private SyncChatAccess $chatAccess;

	public function __construct(?SyncChatAccess $chatAccess = null)
	{
		$this->chatAccess = $chatAccess ?? new SyncChatAccess();
	}

	/**
	 * Only the latest open sync of the primary owner is offered: when the user cannot open its chat, older ones
	 * are not looked through.
	 *
	 * @return array{activityId: int, dialogId: string, subject: string, createdAt: int, finishedCount: ?int}|null
	 */
	public function findLatest(int $ownerTypeId, int $ownerId, int $userId): ?array
	{
		if ($ownerTypeId <= 0 || $ownerId <= 0 || $userId <= 0)
		{
			return null;
		}

		$row = ActivityTable::query()
			->setSelect(['ID', 'ASSOCIATED_ENTITY_ID', 'SUBJECT', 'CREATED', 'SETTINGS'])
			->where('OWNER_TYPE_ID', $ownerTypeId)
			->where('OWNER_ID', $ownerId)
			->where('PROVIDER_ID', Sync::PROVIDER_ID)
			->where('COMPLETED', 'N')
			->where('ASSOCIATED_ENTITY_ID', '>', 0)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;
		if (!$row)
		{
			return null;
		}

		$chatId = (int)$row['ASSOCIATED_ENTITY_ID'];
		if (!$this->chatAccess->canOpen($chatId, $userId))
		{
			return null;
		}

		$settings = is_array($row['SETTINGS']) ? $row['SETTINGS'] : [];
		$finishedCount = $settings['SYNC_CALLS']['FINISHED_COUNT'] ?? null;
		$created = $row['CREATED'];

		return [
			'activityId' => (int)$row['ID'],
			'dialogId' => "chat{$chatId}",
			'subject' => (string)$row['SUBJECT'],
			'createdAt' => $created instanceof DateTime ? $created->getTimestamp() : 0,
			'finishedCount' => $finishedCount === null ? null : (int)$finishedCount,
		];
	}
}
