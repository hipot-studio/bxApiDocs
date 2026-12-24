<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Mail\Helper\Mailbox\MailboxConnector;
use Bitrix\Mail\Internals\MessageLabelTable;
use Bitrix\Mail\Internals\UserLabelTable;
use Bitrix\Main\Application;

final class LabelAccessCleanup
{
	private static array $scheduledUserIds = [];

	public static function onUserUpdated(array $fields): void
	{
		if (!empty($fields['RESULT']) && array_key_exists('UF_DEPARTMENT', $fields))
		{
			self::schedule((int)($fields['ID'] ?? 0));
		}
	}

	public static function schedule(int $userId): void
	{
		if ($userId > 0 && !isset(self::$scheduledUserIds[$userId]))
		{
			Application::getInstance()->addBackgroundJob([self::class, 'afterMemberChanged'], [$userId]);
			self::$scheduledUserIds[$userId] = true;
		}
	}

	/** @return int[] */
	public static function getMailboxLabelUserIds(int $mailboxId): array
	{
		return self::findRelatedIds('USER_ID', 'MAILBOX_ID', $mailboxId);
	}

	/**
	 * Runs after the complete structure update: removing and then adding a member during a move
	 * must not detach labels while access through the destination department is still being saved.
	 */
	public static function afterMemberChanged(int $userId): void
	{
		unset(self::$scheduledUserIds[$userId]);

		if ($userId <= 0)
		{
			return;
		}

		try
		{
			$mailboxIds = self::findRelatedIds('MAILBOX_ID', 'USER_ID', $userId);
			if ($mailboxIds === [])
			{
				return;
			}

			\CAccess::ClearCache($userId);
			$connector = new MailboxConnector();
			foreach ($mailboxIds as $mailboxId)
			{
				try
				{
					$connector->detachUsersLosingShareAccess(
						$mailboxId,
						['U' . $userId],
						[],
						refreshAccess: true,
					);
				}
				catch (\Throwable $exception)
				{
					// A failed mailbox is rolled back as a whole; the others still need the cleanup.
					Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				}
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	/** @return int[] */
	private static function findRelatedIds(string $selectField, string $filterField, int $id): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$labels = $sqlHelper->quote(UserLabelTable::getTableName());
		$bindings = $sqlHelper->quote(MessageLabelTable::getTableName());
		$userId = $sqlHelper->quote('USER_ID');
		$mailboxId = $sqlHelper->quote('MAILBOX_ID');
		$labelId = $sqlHelper->quote('LABEL_ID');
		$labelPrimary = $sqlHelper->quote('ID');
		$select = $sqlHelper->quote($selectField);
		$filter = $sqlHelper->quote($filterField);
		$boundSelect = $selectField === 'USER_ID' ? 'L.' . $userId : 'B.' . $mailboxId;
		$boundFilter = $filterField === 'USER_ID' ? 'L.' . $userId : 'B.' . $mailboxId;
		$rows = $connection->query(
			"SELECT {$select} AS RELATED_ID FROM {$labels} WHERE {$filter} = {$id} AND {$mailboxId} > 0"
			. " UNION SELECT {$boundSelect} AS RELATED_ID FROM {$labels} L"
			. " INNER JOIN {$bindings} B ON B.{$labelId} = L.{$labelPrimary} WHERE {$boundFilter} = {$id}"
		)->fetchAll();

		return array_map(static fn (array $row): int => (int)$row['RELATED_ID'], $rows);
	}
}
