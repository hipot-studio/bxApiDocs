<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service;

use Bitrix\Mail\Helper\Message\Loader\QueryBuilder;
use Bitrix\Mail\Internals\MailboxDirectoryTable;
use Bitrix\Main\ORM\Query\Query;

/**
 * Reads the folder roles of a set of mailboxes by one query, within the generations each mailbox is served
 * by - the scope of its folder tree: the active generation while it has a pointer, and every generation but
 * the ones it is preparing while it has none.
 * read() answers with the spam, the trash and the all mail set: the set scopes the favorites section of the
 * all mail screen alone. readSpamAndTrash() answers with the spam and the trash, all that the flags of the
 * rows, the star and the favorites section of one mailbox ask for.
 * MailboxDirectoryHelper::getSpamAndTrashDirsMd5ForMailboxes() answers with one flat list instead, raising
 * a mailbox helper per mailbox to do so.
 */
class FolderRoleMapReader
{
	/**
	 * Reads the spam, the trash and the all mail set of every mailbox.
	 *
	 * @param int[] $mailboxIds
	 * @return FolderRoleMap
	 */
	public function read(array $mailboxIds): FolderRoleMap
	{
		return $this->readRoles($mailboxIds, true);
	}

	/**
	 * Reads the spam and the trash of every mailbox; the map carries no all mail set.
	 *
	 * @param int[] $mailboxIds
	 * @return FolderRoleMap
	 */
	public function readSpamAndTrash(array $mailboxIds): FolderRoleMap
	{
		return $this->readRoles($mailboxIds, false);
	}

	/**
	 * @param int[] $mailboxIds
	 */
	private function readRoles(array $mailboxIds, bool $withAllMailSet): FolderRoleMap
	{
		$mailboxIds = array_values(array_unique(array_filter(
			array_map('intval', $mailboxIds),
			static fn (int $id): bool => $id > 0,
		)));
		if ($mailboxIds === [])
		{
			return new FolderRoleMap([], []);
		}

		$select = ['MAILBOX_ID', 'DIR_MD5', 'IS_SPAM', 'IS_TRASH'];
		$roles = Query::filter()
			->logic('or')
			->where('IS_SPAM', MailboxDirectoryTable::ACTIVE)
			->where('IS_TRASH', MailboxDirectoryTable::ACTIVE)
		;
		if ($withAllMailSet)
		{
			array_push($select, 'IS_SYNC', 'IS_OUTCOME', 'IS_DRAFT');
			$roles->where('IS_SYNC', MailboxDirectoryTable::ACTIVE);
		}

		$query = MailboxDirectoryTable::query()
			->setSelect($select)
			->whereIn('MAILBOX_ID', $mailboxIds)
			->where($roles)
		;

		// The folder table gets the shape of the generation serving each mailbox
		QueryBuilder::addGenerationScope($query, $mailboxIds);

		$spam = [];
		$trash = [];
		$allMail = [];

		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$mailboxId = (int)$row['MAILBOX_ID'];
			$dirMd5 = (string)$row['DIR_MD5'];
			$isSpam = (int)$row['IS_SPAM'] === MailboxDirectoryTable::ACTIVE;
			$isTrash = (int)$row['IS_TRASH'] === MailboxDirectoryTable::ACTIVE;

			if ($isSpam)
			{
				$spam[$mailboxId][] = $dirMd5;
			}

			if ($isTrash)
			{
				$trash[$mailboxId][] = $dirMd5;
			}

			// The rule of MailboxDirectoryHelper::getSyncDirsMd5()
			if (
				$withAllMailSet
				&& (int)$row['IS_SYNC'] === MailboxDirectoryTable::ACTIVE
				&& !$isSpam
				&& !$isTrash
				&& (int)$row['IS_OUTCOME'] !== MailboxDirectoryTable::ACTIVE
				&& (int)$row['IS_DRAFT'] !== MailboxDirectoryTable::ACTIVE
			)
			{
				$allMail[$mailboxId][] = $dirMd5;
			}
		}

		return new FolderRoleMap($spam, $trash, $allMail);
	}
}
