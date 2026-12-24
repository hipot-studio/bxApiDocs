<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\AddressBook;

use Bitrix\Mail\Helper\MailContact;
use Bitrix\Mail\Internal\Repository\AddressBook\ContactMailboxLinkRepository;
use Bitrix\Mail\Internal\Repository\AddressBook\ContactTouchRepository;
use Bitrix\Mail\Internals\MailboxAccessTable;
use Bitrix\Mail\Internals\MailContactMailboxTable;
use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Public\Service\AddressBook\ContactTouchService;
use Bitrix\Mail\Public\Service\AddressBook\ContactVisibility;
use Bitrix\Mail\Public\Service\AddressBook\TouchMode;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\UserAccessTable;

/**
 * Copies the visible contacts of the owner of a shared mailbox into the address book of a user who got access
 * to it: only the contacts linked with that mailbox, the ones the owner wrote to from it. The letters of the mailbox
 * are not read. The copy is a touch that keeps the data the user already has, so a contact hidden in his book
 * becomes visible and nothing is duplicated.
 */
final class ContactShareCopyService
{
	/** User option of the mail module: mailbox id => 'Y' once the contacts of the mailbox are copied. */
	public const COPIED_OPTION = 'contact_share_copied';
	/** User option of the mail module: mailbox id => time the copy was queued, while it is not finished. */
	public const QUEUED_OPTION = 'contact_share_copy_queued';

	private const OPTION_CATEGORY = 'mail';
	/** Addresses looked up in the book of the recipient by one query. */
	private const ADDRESS_CHUNK_SIZE = 500;

	private readonly ContactTouchService $touchService;
	private readonly ContactMailboxLinkRepository $linkRepository;

	public function __construct(
		?ContactTouchService $touchService = null,
		?ContactMailboxLinkRepository $linkRepository = null,
	)
	{
		$this->touchService = $touchService ?? new ContactTouchService();
		$this->linkRepository = $linkRepository ?? new ContactMailboxLinkRepository();
	}

	/**
	 * Copies one portion of the visible contacts of the owner linked with the mailbox, in the order of their id.
	 * The access of the recipient is checked before the portion: a revoked access stops the copy and leaves what was
	 * already copied.
	 *
	 * @param int $afterContactId The id of the contact of the owner to continue after; 0 starts the copy.
	 * @param int $limit The number of contacts in the portion.
	 * @return int|null The id of the last contact of the portion to continue after; null when there is nothing more
	 *                  to do. A finished copy is marked for the pair of the user and the mailbox, a stopped one is not.
	 *                  A mailbox with no linked contact is copied at once: the copy is made once, links written later
	 *                  do not reach the recipient.
	 */
	public function copyBatch(int $mailboxId, int $ownerId, int $recipientId, int $afterContactId, int $limit): ?int
	{
		return $this->copyPortion($mailboxId, $ownerId, $recipientId, $afterContactId, $limit)['next'];
	}

	/**
	 * The same as copyBatch(), also telling how many rows the portion wrote at most: the contacts of the owner it read
	 * and the links of the recipient with the mailbox. The pace of the portal is counted by them.
	 *
	 * @return array{next: int|null, rows: int}
	 */
	public function copyPortion(int $mailboxId, int $ownerId, int $recipientId, int $afterContactId, int $limit): array
	{
		$nothing = ['next' => null, 'rows' => 0];
		if ($mailboxId <= 0 || $ownerId <= 0 || $recipientId <= 0 || $recipientId === $ownerId)
		{
			return $nothing;
		}

		if (!$this->hasAccess($mailboxId, $recipientId))
		{
			return $nothing;
		}

		$limit = max(1, $limit);
		$ownerContacts = $this->findLinkedOwnerContacts($mailboxId, $ownerId, max(0, $afterContactId), $limit);
		$alreadyActive = $this->findActiveEmails($recipientId, array_column($ownerContacts, 'EMAIL'));
		$copies = [];
		foreach ($ownerContacts as $contact)
		{
			if (isset($alreadyActive[$contact['EMAIL']]) || isset($copies[$contact['EMAIL']]))
			{
				continue;
			}

			$copies[$contact['EMAIL']] = [
				'EMAIL' => $contact['EMAIL'],
				'NAME' => $contact['NAME'],
				// The icon of the owner came from his client unchecked: the copy gets one built here.
				'ICON' => MailContact::getIconData($contact['EMAIL'], $contact['NAME']),
			];
		}

		$recipientContactIds = array_values($alreadyActive);
		if ($copies !== [])
		{
			$touched = $this->touchService->touch($recipientId, array_values($copies), TouchMode::Copy);
			array_push($recipientContactIds, ...array_values($touched->getData()['ids'] ?? []));
		}

		$links = $this->linkWithMailbox($recipientId, $recipientContactIds, $mailboxId);

		$read = count($ownerContacts);
		$rows = $read + $links;
		if ($read < $limit)
		{
			$this->markCopied($recipientId, $mailboxId);

			return ['next' => null, 'rows' => $rows];
		}

		return ['next' => $ownerContacts[array_key_last($ownerContacts)]['ID'], 'rows' => $rows];
	}

	/**
	 * The shared mailbox brought these contacts to the recipient, so they are linked with it in his book, the ones he
	 * already had included. A failed link is logged only: the contacts are copied.
	 *
	 * @param int[] $contactIds Contacts of the recipient.
	 * @return int The number of the links offered for writing.
	 */
	private function linkWithMailbox(int $recipientId, array $contactIds, int $mailboxId): int
	{
		$contactIds = array_values(array_unique(array_filter(array_map('intval', $contactIds))));
		try
		{
			foreach (array_chunk($contactIds, self::ADDRESS_CHUNK_SIZE) as $chunk)
			{
				$this->linkRepository->link($recipientId, $chunk, $mailboxId);
			}
		}
		catch (\Throwable $exception)
		{
			(new LoggerFactory())->createById('mail.AddressBook')?->error(
				'Could not link the copied contacts of the user {userId} with the mailbox {mailboxId}: {error}',
				['userId' => $recipientId, 'mailboxId' => $mailboxId, 'error' => $exception->getMessage()],
			);
		}

		return count($contactIds);
	}

	/**
	 * The number of the visible contacts of the owner linked with the mailbox, by the index of the links.
	 */
	public function countLinkedContacts(int $mailboxId, int $ownerId): int
	{
		if ($mailboxId <= 0 || $ownerId <= 0)
		{
			return 0;
		}

		return (int)MailContactMailboxTable::query()
			->where('USER_ID', $ownerId)
			->where('MAILBOX_ID', $mailboxId)
			->where('CONTACT.USER_ID', $ownerId)
			->whereIn('CONTACT.STATUS', ContactVisibility::visibleStatuses())
			->queryCountTotal()
		;
	}

	/**
	 * Current access, read past the caches of the mailbox lists: the copy runs in the background, possibly long
	 * after the access was changed.
	 */
	public function hasAccess(int $mailboxId, int $userId): bool
	{
		if ($mailboxId <= 0 || $userId <= 0)
		{
			return false;
		}

		$mailbox = MailboxTable::query()
			->setSelect(['ID', 'USER_ID'])
			->where('ID', $mailboxId)
			->where('ACTIVE', 'Y')
			->where('SERVER_TYPE', 'imap')
			->fetch()
		;
		if (!is_array($mailbox))
		{
			return false;
		}

		if ((int)$mailbox['USER_ID'] === $userId)
		{
			return true;
		}

		$access = MailboxAccessTable::query()
			->setSelect(['ID'])
			->where('MAILBOX_ID', $mailboxId)
			->whereIn('ACCESS_CODE', $this->readUserCodes($userId))
			->setLimit(1)
			->fetch()
		;

		return is_array($access);
	}

	/**
	 * The stored access codes, read without recalculating them: the recalculation writes, and a background job
	 * that writes the access codes of other users deadlocks with their own requests. A user whose department codes
	 * are not stored yet gets the copy when he opens the mailbox.
	 *
	 * @return string[]
	 */
	private function readUserCodes(int $userId): array
	{
		$codes = ['U' . $userId => 'U' . $userId];
		// A change of membership only marks the codes for recalculation and leaves the old rows: until it is done
		// they may still grant a department the user has left. Opening the mailbox checks the access anew.
		if ($this->isAccessRecalculationPending($userId))
		{
			return array_values($codes);
		}

		$rows = UserAccessTable::query()
			->setSelect(['ACCESS_CODE'])
			->where('USER_ID', $userId)
			->exec()
		;
		foreach ($rows as $row)
		{
			$code = (string)$row['ACCESS_CODE'];
			if ($code !== '')
			{
				$codes[$code] = $code;
			}
		}

		return array_values($codes);
	}

	/**
	 * Whether the stored access codes of the user wait for a recalculation, the way CAccess decides it:
	 * a check row of any provider due by now.
	 */
	private function isAccessRecalculationPending(int $userId): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$row = $connection->query($helper->getTopSql(
			'SELECT 1 FROM b_user_access_check WHERE USER_ID = ' . $userId
			. ' AND DATE_CHECK <= ' . $helper->getCurrentDateTimeFunction(),
			1,
		))->fetch();

		return is_array($row);
	}

	public function isCopied(int $userId, int $mailboxId): bool
	{
		$copied = $this->readMarks($userId, self::COPIED_OPTION);

		return ($copied[$mailboxId] ?? null) === 'Y';
	}

	public function isQueued(int $userId, int $mailboxId, int $ttl): bool
	{
		$queued = $this->readMarks($userId, self::QUEUED_OPTION);
		$queuedAt = (int)($queued[$mailboxId] ?? 0);

		return $queuedAt > 0 && $queuedAt + $ttl > time();
	}

	public function markQueued(int $userId, int $mailboxId): void
	{
		$queued = $this->readMarks($userId, self::QUEUED_OPTION);
		$queued[$mailboxId] = time();
		$this->writeMarks($userId, self::QUEUED_OPTION, $queued);
	}

	private function markCopied(int $userId, int $mailboxId): void
	{
		$copied = $this->readMarks($userId, self::COPIED_OPTION);
		$copied[$mailboxId] = 'Y';
		$this->writeMarks($userId, self::COPIED_OPTION, $copied);

		$this->unmarkQueued($userId, $mailboxId);
	}

	private function unmarkQueued(int $userId, int $mailboxId): void
	{
		$queued = $this->readMarks($userId, self::QUEUED_OPTION);
		if (isset($queued[$mailboxId]))
		{
			unset($queued[$mailboxId]);
			$this->writeMarks($userId, self::QUEUED_OPTION, $queued);
		}
	}

	private function readMarks(int $userId, string $name): array
	{
		if ($userId <= 0)
		{
			return [];
		}

		$marks = \CUserOptions::GetOption(self::OPTION_CATEGORY, $name, [], $userId);

		return is_array($marks) ? $marks : [];
	}

	private function writeMarks(int $userId, string $name, array $marks): void
	{
		if ($userId > 0)
		{
			\CUserOptions::SetOption(self::OPTION_CATEGORY, $name, $marks, false, $userId);
		}
	}

	/**
	 * The visible contacts of the owner linked with the mailbox after the cursor, by the index of the links on the
	 * owner, the mailbox and the contact.
	 *
	 * @return list<array{ID: int, EMAIL: string, NAME: string}> In the order of the contact id; lower-cased address.
	 */
	private function findLinkedOwnerContacts(int $mailboxId, int $ownerId, int $afterContactId, int $limit): array
	{
		$rows = MailContactMailboxTable::query()
			->setSelect(['CONTACT_ID', 'EMAIL' => 'CONTACT.EMAIL', 'NAME' => 'CONTACT.NAME'])
			->where('USER_ID', $ownerId)
			->where('MAILBOX_ID', $mailboxId)
			->where('CONTACT_ID', '>', $afterContactId)
			->where('CONTACT.USER_ID', $ownerId)
			->whereIn('CONTACT.STATUS', ContactVisibility::visibleStatuses())
			->setOrder(['CONTACT_ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map(
			static fn(array $row): array => [
				'ID' => (int)$row['CONTACT_ID'],
				'EMAIL' => ContactTouchService::normalizeEmail((string)$row['EMAIL']),
				'NAME' => (string)$row['NAME'],
			],
			$rows,
		);
	}

	/**
	 * The copy keeps the data of the recipient and only shows a hidden contact, so a contact already visible in his
	 * book needs no write: an address met in many portions of the letters is written once. On a case-sensitive
	 * engine the addresses not found exactly are looked up once more with the case folded.
	 *
	 * @param string[] $emails Lower-cased addresses.
	 * @return array<string, int> The id of the visible contact of the recipient by the lower-cased address.
	 */
	private function findActiveEmails(int $userId, array $emails): array
	{
		$active = [];
		foreach (array_chunk($emails, self::ADDRESS_CHUNK_SIZE) as $chunk)
		{
			$rows = MailContactTable::query()
				->setSelect(['ID', 'EMAIL'])
				->where('USER_ID', $userId)
				->whereIn('EMAIL', $chunk)
				->where('STATUS', MailContactTable::STATUS_ACTIVE)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$active[ContactTouchService::normalizeEmail((string)$row['EMAIL'])] ??= (int)$row['ID'];
			}
		}

		if (!ContactTouchRepository::isFoldedLookupNeeded())
		{
			return $active;
		}

		$missing = array_values(array_diff($emails, array_keys($active)));
		foreach (array_chunk($missing, self::ADDRESS_CHUNK_SIZE) as $chunk)
		{
			$rows = MailContactTable::query()
				->setSelect(['ID', 'EMAIL'])
				->where('USER_ID', $userId)
				->whereExpr(ContactTouchRepository::foldedEmailCondition($chunk), ['EMAIL'])
				->where('STATUS', MailContactTable::STATUS_ACTIVE)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$active[ContactTouchService::normalizeEmail((string)$row['EMAIL'])] ??= (int)$row['ID'];
			}
		}

		return $active;
	}
}
