<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Repository\AddressBook;

use Bitrix\Mail\Internals\MailContactMailboxTable;
use Bitrix\Main\Application;

/**
 * The links of the contacts of the personal address book with the mailboxes their owner wrote to them from.
 */
final class ContactMailboxLinkRepository
{
	/**
	 * Stores the missing links only: a link already there is neither duplicated nor an error.
	 *
	 * @param int[] $contactIds Contacts of the user.
	 * @return int The number of the links written.
	 */
	public function link(int $userId, array $contactIds, int $mailboxId): int
	{
		$contactIds = array_values(array_unique(array_filter(
			array_map('intval', $contactIds),
			static fn(int $id): bool => $id > 0,
		)));
		if ($userId <= 0 || $mailboxId <= 0 || $contactIds === [])
		{
			return 0;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$values = array_map(
			static fn(int $contactId): string => '(' . $userId . ', ' . $contactId . ', ' . $mailboxId . ')',
			$contactIds,
		);
		$connection->queryExecute($sqlHelper->getInsertIgnore(
			MailContactMailboxTable::getTableName(),
			' (USER_ID, CONTACT_ID, MAILBOX_ID)',
			' VALUES ' . implode(', ', $values),
		));

		return $connection->getAffectedRowsCount();
	}

	public function deleteByContact(int $contactId): void
	{
		if ($contactId <= 0)
		{
			return;
		}

		Application::getConnection()->queryExecute(
			'DELETE FROM ' . MailContactMailboxTable::getTableName() . ' WHERE CONTACT_ID = ' . $contactId
		);
	}

	/**
	 * Deletes a portion of the links of the mailbox.
	 *
	 * @return bool Whether no link of the mailbox is left.
	 */
	public function deleteMailboxPortion(int $mailboxId, int $limit): bool
	{
		if ($mailboxId <= 0)
		{
			return true;
		}

		$limit = max(1, $limit);
		$rows = MailContactMailboxTable::query()
			->setSelect(['CONTACT_ID'])
			->where('MAILBOX_ID', $mailboxId)
			->setLimit($limit)
			->fetchAll()
		;
		if ($rows === [])
		{
			return true;
		}

		$contactIds = array_map('intval', array_column($rows, 'CONTACT_ID'));
		Application::getConnection()->queryExecute(
			'DELETE FROM ' . MailContactMailboxTable::getTableName()
			. ' WHERE MAILBOX_ID = ' . $mailboxId
			. ' AND CONTACT_ID IN (' . implode(', ', $contactIds) . ')'
		);

		return count($rows) < $limit;
	}
}
