<?php

namespace Bitrix\Mail\Helper\Message;

use Bitrix\Mail\Helper;
use Bitrix\Mail\Integration\Crm\Permissions;
use Bitrix\Mail\Internals\MessageAccessTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\Public\Service\Access\MessageAccessService;
use Bitrix\Main\Loader;

/**
 * What a user may take out of CRM for a message: the activities it is bound to that the user has the
 * right to delete; the others stay where they are, with their bindings. Leaving CRM is offered while at
 * least one such activity is there. A binding whose activity CRM no longer has asks CRM about nothing
 * and stands in nobody's way: it is dropped by whoever takes the message out of CRM.
 *
 * The same rule answers both the screens that offer the action and the action itself.
 */
final class CrmActivityUnbinding
{
	private const BIND_PREFIX = MessageAccessTable::ENTITY_TYPE_CRM_ACTIVITY . '-';
	private const MESSAGES_PER_REQUEST = 50;

	/**
	 * @return int[] Activities the message is bound to, whether CRM still has them or not
	 */
	public static function getBoundActivityIds(int $mailboxId, int $messageId): array
	{
		$rows = MessageAccessTable::query()
			->setSelect(['ENTITY_ID'])
			->setDistinct()
			->where('MAILBOX_ID', $mailboxId)
			->where('MESSAGE_ID', $messageId)
			->where('ENTITY_TYPE', MessageAccessTable::ENTITY_TYPE_CRM_ACTIVITY)
			->fetchAll()
		;

		return self::normalizeIds(array_column($rows, 'ENTITY_ID'));
	}

	/**
	 * @param string[] $binds Bindings of a message as {@see MessageAccessTable::getBinds()} gives them
	 * @return int[]
	 */
	public static function extractActivityIds(array $binds): array
	{
		$activityIds = [];
		foreach ($binds as $bind)
		{
			$bind = (string)$bind;
			if (str_starts_with($bind, self::BIND_PREFIX))
			{
				$activityIds[] = substr($bind, strlen(self::BIND_PREFIX));
			}
		}

		return self::normalizeIds($activityIds);
	}

	/**
	 * @param int[] $activityIds
	 * @return int[] Those of the activities CRM still has
	 */
	public static function filterExisting(array $activityIds): array
	{
		$activityIds = self::normalizeIds($activityIds);
		if ($activityIds === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		$rows = \Bitrix\Crm\ActivityTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $activityIds)
			->fetchAll()
		;

		return self::normalizeIds(array_column($rows, 'ID'));
	}

	/**
	 * @param int[] $existingActivityIds Activities CRM has, see {@see filterExisting()}
	 * @return int[] Those of them the user may delete
	 */
	public static function filterDeletable(array $existingActivityIds, ?int $userId = null): array
	{
		$permissions = Permissions::getInstance();

		return array_values(array_filter(
			self::normalizeIds($existingActivityIds),
			static fn(int $activityId): bool => $permissions->canDeleteActivity($userId, $activityId),
		));
	}

	/**
	 * Whether there is anything the user may take out of CRM: an activity to delete, or nothing but
	 * bindings of activities CRM no longer has.
	 *
	 * @param int[] $existingActivityIds Activities CRM has, see {@see filterExisting()}
	 */
	public static function canUnbindActivities(array $existingActivityIds, ?int $userId = null): bool
	{
		$permissions = Permissions::getInstance();
		$existingActivityIds = self::normalizeIds($existingActivityIds);
		foreach ($existingActivityIds as $activityId)
		{
			if ($permissions->canDeleteActivity($userId, $activityId))
			{
				return true;
			}
		}

		return $existingActivityIds === [];
	}

	public static function canUnbind(int $mailboxId, int $messageId, ?int $userId = null): bool
	{
		return self::canUnbindActivities(
			self::filterExisting(self::getBoundActivityIds($mailboxId, $messageId)),
			$userId,
		);
	}

	/**
	 * The same answer for a page of messages at once: CRM is asked which activities it still has in one
	 * query for the page, and about each activity once.
	 *
	 * @param array<int, int[]> $activityIdsByMessage Bound activities by the identifier of the message
	 * @return array<int, bool> By the identifier of the message
	 */
	public static function canUnbindMessages(array $activityIdsByMessage, ?int $userId = null): array
	{
		$existing = array_flip(self::filterExisting(array_merge([], ...array_values($activityIdsByMessage))));

		$verdicts = [];
		$result = [];
		foreach ($activityIdsByMessage as $messageId => $activityIds)
		{
			$allowed = true;
			foreach (self::normalizeIds($activityIds) as $activityId)
			{
				if (!isset($existing[$activityId]))
				{
					continue;
				}

				$verdicts[$activityId] ??= self::canUnbindActivities([$activityId], $userId);
				$allowed = $verdicts[$activityId];
				if ($allowed)
				{
					break;
				}
			}

			$result[$messageId] = $allowed;
		}

		return $result;
	}

	/**
	 * Asked by the list for the messages whose menu is opened, rather than for a whole page as it is
	 * drawn: the answer costs CRM a query per activity. A message the user has no full access to, or no
	 * right to edit the CRM integration for, is answered no, the way the action itself refuses it.
	 *
	 * @param int[] $messageIds
	 * @return array<int, bool> By the identifier of the message, for every one asked about
	 */
	public static function canUnbindMessagesOfUser(array $messageIds, int $userId): array
	{
		$messageIds = array_slice(self::normalizeIds($messageIds), 0, self::MESSAGES_PER_REQUEST);
		$result = array_fill_keys($messageIds, false);
		if (
			$messageIds === []
			|| !Loader::includeModule('crm')
			|| !Helper\MailboxAccess::hasUserAccessToEditMailboxIntegrationCrm($userId)
		)
		{
			return $result;
		}

		$messages = MailMessageTable::getList([
			'select' => ['ID', 'MAILBOX_ID'],
			'filter' => ['@ID' => $messageIds],
		])->fetchAll();

		$activityIdsByMessage = [];
		foreach ($messages as $message)
		{
			if (
				!Helper\Message::hasAccess($message, $userId)
				|| ($message['__access_level'] ?? null) !== MessageAccessService::ACCESS_LEVEL_FULL
			)
			{
				continue;
			}

			$activityIds = self::getBoundActivityIds((int)$message['MAILBOX_ID'], (int)$message['ID']);
			if ($activityIds !== [])
			{
				$activityIdsByMessage[(int)$message['ID']] = $activityIds;
			}
		}

		return array_replace($result, self::canUnbindMessages($activityIdsByMessage, $userId));
	}

	/**
	 * Drops the bindings of the message to the activities; meant for those CRM no longer has, whose
	 * bindings no deletion of an activity will ever take away.
	 *
	 * @param int[] $activityIds
	 */
	public static function dropBindings(int $mailboxId, int $messageId, array $activityIds): void
	{
		$activityIds = self::normalizeIds($activityIds);
		if ($activityIds === [])
		{
			return;
		}

		MessageAccessTable::deleteByFilter([
			'=MAILBOX_ID' => $mailboxId,
			'=MESSAGE_ID' => $messageId,
			'=ENTITY_TYPE' => MessageAccessTable::ENTITY_TYPE_CRM_ACTIVITY,
			'@ENTITY_ID' => $activityIds,
		]);
	}

	/**
	 * @return int[]
	 */
	private static function normalizeIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn(int $id): bool => $id > 0,
		)));
	}
}
