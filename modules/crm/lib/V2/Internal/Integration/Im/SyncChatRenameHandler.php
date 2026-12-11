<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Im;

use Bitrix\Crm\Activity\Provider\Sync;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Sync\SyncActivityWriter;
use Bitrix\Im\V2\Entity\User\UserGuest;
use Bitrix\Main\UserTable;

/**
 * im sends OnChatRename from CIMChat::Rename only: the title set on creation through UpdateService sends none.
 * A guest may rename the chat as a member, but has no rights to the activity, so the subject keeps its name.
 *
 * @internal
 */
final class SyncChatRenameHandler
{
	public static function onChatRename($chatId, $title, $entityType = '', $entityId = '', $userId = 0): void
	{
		if ($entityType !== SyncChatType::ENTITY_TYPE)
		{
			return;
		}

		$chatId = (int)$chatId;
		$activityId = (int)$entityId;
		$title = trim((string)$title);
		// CIMChat::Rename lets "0" through, while V2 reads such a title as none.
		if ($chatId <= 0 || $activityId <= 0 || $title === '' || $title === '0')
		{
			return;
		}

		try
		{
			if (self::isGuest((int)$userId))
			{
				return;
			}

			// The chat names the activity, and the activity has to hold the chat back.
			$activity = ActivityTable::getRow([
				'select' => ['SUBJECT'],
				'filter' => [
					'=ID' => $activityId,
					'=PROVIDER_ID' => Sync::PROVIDER_ID,
					'=ASSOCIATED_ENTITY_ID' => $chatId,
				],
			]);
			if (!$activity || (string)$activity['SUBJECT'] === $title)
			{
				return;
			}

			if ((int)$userId > 0 && !Container::getInstance()->getUserPermissions((int)$userId)
				->activity()->canUpdate($activityId))
			{
				return;
			}

			$result = (new SyncActivityWriter())->setSubject($activityId, $title);
			if (!$result->isSuccess())
			{
				self::logFailure($activityId, $chatId, implode('; ', $result->getErrorMessages()));
			}
		}
		catch (\Throwable $exception)
		{
			self::logFailure($activityId, $chatId, $exception->getMessage());
		}
	}

	private static function isGuest(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		return (bool)UserTable::query()
			->setSelect(['ID'])
			->where('ID', $userId)
			->where('EXTERNAL_AUTH_ID', UserGuest::AUTH_ID)
			->setLimit(1)
			->fetch()
		;
	}

	private static function logFailure(int $activityId, int $chatId, string $errors): void
	{
		Container::getInstance()->getLogger('Default')->warning(
			'{method}: the subject does not follow the chat, activity #{activityId}, chat #{chatId}: {errors}',
			[
				'method' => __METHOD__,
				'activityId' => $activityId,
				'chatId' => $chatId,
				'errors' => $errors,
			],
		);
	}
}
