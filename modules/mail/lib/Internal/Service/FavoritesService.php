<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service;

use Bitrix\Mail\Helper\MailboxAccess;
use Bitrix\Mail\Internals\MailMessageMarkTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class FavoritesService
{
	public const ERROR_MAILBOX_ACCESS_DENIED = 'MAILBOX_ACCESS_DENIED';
	public const ERROR_MESSAGE_NOT_IN_MAILBOX = 'MESSAGE_NOT_IN_MAILBOX';
	public const ERROR_MAILBOX_UNAVAILABLE = 'MAILBOX_UNAVAILABLE';
	public const ERROR_EXCLUDED_DIRECTORY = 'MESSAGE_IN_EXCLUDED_DIRECTORY';

	public function __construct(
		private readonly FolderRoleMapReader $folderRolesReader = new FolderRoleMapReader(),
	)
	{
	}

	/**
	 * The star is put only where the list shows it: the list leaves out the mailboxes the user list of
	 * mailboxes does not name, and every list drops the star in the spam and the bin of the mailbox.
	 *
	 * @param string $dirMd5 DIR_MD5 of the copy of the message the star is put on.
	 */
	public function addToFavorites(int $userId, int $mailboxId, int $messageId, string $dirMd5): Result
	{
		$result = $this->guardMutation($userId, $mailboxId, $messageId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if (!$this->isMailboxListed($mailboxId))
		{
			return $result->addError(
				new Error('The mailbox is not available.', self::ERROR_MAILBOX_UNAVAILABLE),
			);
		}

		if ($this->folderRolesReader->readSpamAndTrash([$mailboxId])->isExcluded($mailboxId, $dirMd5))
		{
			return $result->addError(
				new Error('The message is in the spam or the trash folder.', self::ERROR_EXCLUDED_DIRECTORY),
			);
		}

		MailMessageMarkTable::insertIgnore($mailboxId, $messageId, MailMessageMarkTable::CODE_FAVORITES, $userId);

		return $result;
	}

	public function removeFromFavorites(int $userId, int $mailboxId, int $messageId): Result
	{
		$result = $this->guardMutation($userId, $mailboxId, $messageId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		MailMessageMarkTable::deleteMark($mailboxId, $messageId, MailMessageMarkTable::CODE_FAVORITES, $userId);

		return $result;
	}

	/**
	 * @param int[] $messageIds
	 * @return int[]
	 */
	public function getFavoriteMessageIds(int $userId, array $messageIds): array
	{
		if ($messageIds === [])
		{
			return [];
		}

		$rows = MailMessageMarkTable::getList([
			'select' => ['MESSAGE_ID'],
			'filter' => [
				'=USER_ID' => $userId,
				'=CODE' => MailMessageMarkTable::CODE_FAVORITES,
				'@MESSAGE_ID' => $messageIds,
			],
		])->fetchAll();

		return array_map('intval', array_column($rows, 'MESSAGE_ID'));
	}

	private function guardMutation(int $userId, int $mailboxId, int $messageId): Result
	{
		$result = new Result();

		// CAccess::GetUserCodesArray(0) would answer with the group codes of an anonymous visitor
		if ($userId <= 0)
		{
			return $result->addError(
				new Error('Access to the mailbox is denied.', self::ERROR_MAILBOX_ACCESS_DENIED),
			);
		}

		if (!$this->assertMailboxAccess($userId, $mailboxId))
		{
			return $result->addError(
				new Error('Access to the mailbox is denied.', self::ERROR_MAILBOX_ACCESS_DENIED),
			);
		}

		if (!$this->assertMessageBelongsToMailbox($messageId, $mailboxId))
		{
			return $result->addError(
				new Error('The message does not belong to the mailbox.', self::ERROR_MESSAGE_NOT_IN_MAILBOX),
			);
		}

		return $result;
	}

	private function assertMailboxAccess(int $userId, int $mailboxId): bool
	{
		return MailboxAccess::hasUserAccessToMailbox($mailboxId, $userId, true);
	}

	/**
	 * Whether the row of the mailbox has ACTIVE = 'Y' and SERVER_TYPE = 'imap': what
	 * MailboxTable::getUserMailboxes() selects mailboxes by besides the access, which the caller has checked.
	 * Asked of the row, not of that list: its ids are cached for up to a day - the mobile favorites and the
	 * counters take the cached ids, and the full call returns a cached empty list as it is.
	 */
	private function isMailboxListed(int $mailboxId): bool
	{
		return MailboxTable::getCount([
			'=ID' => $mailboxId,
			'=ACTIVE' => 'Y',
			'=SERVER_TYPE' => 'imap',
		]) > 0;
	}

	private function assertMessageBelongsToMailbox(int $messageId, int $mailboxId): bool
	{
		$message = MailMessageTable::getConsistentById($messageId, ['ID', 'MAILBOX_ID']);

		return $message !== null && (int)$message['MAILBOX_ID'] === $mailboxId;
	}

}
