<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\AddressBook;

use Bitrix\Mail\Internal\Async\Message\ContactShareCopyMessage;
use Bitrix\Mail\Internal\Service\AddressBook\ContactShareCopyService;
use Bitrix\Mail\Internal\Service\AddressBook\ContactShareCopySettings;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Public\Features\AddressBookTouchesFeature;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;

/**
 * Starts the copy of the owner's contacts to the users who got access to a shared mailbox: once when the access
 * is granted, and lazily when a user opens a mailbox he has no copy for - a member who joined a department
 * later, or a user who got the access before the copy was available. Revoking the access removes nothing.
 * A user who opens the mailbox gets a copy of up to one portion at once; the rest of the work is done in the
 * background, by the mail_contact_share_copy queue.
 */
final class ContactShareCopy
{
	public const QUEUE_ID = 'mail_contact_share_copy';

	/**
	 * A queued copy that did not finish in this time is queued again by an opening of the mailbox. The background
	 * copy of a large department takes days at the pace of the portal, so the mark outlives it.
	 */
	private const QUEUED_TTL = 7 * 86400;

	/**
	 * The copy works only under the flag, and only after the recalculation of the history: the recalculation
	 * would otherwise hide the copies it never heard of.
	 */
	public static function isAvailable(): bool
	{
		return Feature::isEnabled(AddressBookTouchesFeature::class) && AddressBookTouchesFeature::isRecountDone();
	}

	/**
	 * To be called after the access change is committed. Only the codes added by the change can bring new users,
	 * so a change that only revokes queues nothing.
	 *
	 * @param string[] $previousCodes
	 * @param string[] $currentCodes
	 * @param int $ownerId The owner whose contacts are copied: on a change of the owner, the previous one.
	 */
	public static function scheduleForAccessChange(
		int $mailboxId,
		int $ownerId,
		array $previousCodes,
		array $currentCodes,
	): void
	{
		if ($mailboxId <= 0 || $ownerId <= 0)
		{
			return;
		}

		$previousCodes = self::normalizeCodes($previousCodes);
		$currentCodes = self::normalizeCodes($currentCodes);
		if (array_diff($currentCodes, $previousCodes) === [] || !self::isAvailable())
		{
			return;
		}

		self::send(new ContactShareCopyMessage(
			mailboxId: $mailboxId,
			ownerId: $ownerId,
			previousAccessCodes: $previousCodes,
			currentAccessCodes: $currentCodes,
		));
	}

	/**
	 * To be called when the user opens the mailbox. Copies at once when the copy fits one portion and no other
	 * copy of the portal is writing; otherwise queues it unless it is already queued.
	 *
	 * @param int|null $ownerId The owner of the mailbox when the caller has it loaded: the owner opening his own
	 *                          mailbox is then skipped without a query. Null reads it from the mailbox.
	 */
	public static function scheduleOnOpen(int $userId, int $mailboxId, ?int $ownerId = null): void
	{
		if ($userId <= 0 || $mailboxId <= 0 || $ownerId === $userId || !self::isAvailable())
		{
			return;
		}

		$service = new ContactShareCopyService();
		if ($service->isCopied($userId, $mailboxId))
		{
			return;
		}

		$ownerId ??= MailboxTable::getOwnerId($mailboxId);
		if ($ownerId <= 0 || $ownerId === $userId)
		{
			return;
		}

		if (self::copyNow($service, $userId, $mailboxId, $ownerId))
		{
			return;
		}

		if ($service->isQueued($userId, $mailboxId, self::QUEUED_TTL))
		{
			return;
		}

		if (self::send(new ContactShareCopyMessage(mailboxId: $mailboxId, ownerId: $ownerId, userId: $userId)))
		{
			$service->markQueued($userId, $mailboxId);
		}
	}

	/**
	 * The user is waiting, so the copy does not wait for the pause of the portal: it is bounded by one portion.
	 * It still holds the lock of the portal and makes the background jobs wait for the rows it wrote.
	 *
	 * @return bool Whether the copy was made here; false leaves it to the queue.
	 */
	private static function copyNow(ContactShareCopyService $service, int $userId, int $mailboxId, int $ownerId): bool
	{
		try
		{
			$settings = ContactShareCopySettings::read();
			if ($service->countLinkedContacts($mailboxId, $ownerId) > $settings->chunkRows)
			{
				return false;
			}

			$connection = Application::getConnection();
			if (!$connection->lock(ContactShareCopySettings::LOCK_NAME, 0))
			{
				return false;
			}

			try
			{
				// One more than the count: a copy that fits the portion ends in it and is marked done.
				$portion = $service->copyPortion($mailboxId, $ownerId, $userId, 0, $settings->chunkRows + 1);
				ContactShareCopySettings::writeNextAt(max(
					ContactShareCopySettings::readNextAt(),
					time() + $settings->waitFor($portion['rows']),
				));
			}
			finally
			{
				$connection->unlock(ContactShareCopySettings::LOCK_NAME);
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return false;
		}

		return $portion['next'] === null;
	}

	/**
	 * The copy is a side effect of saving the access or of opening the mailbox: its failure must not break them,
	 * and the next opening of the mailbox retries it.
	 */
	private static function send(ContactShareCopyMessage $message): bool
	{
		try
		{
			$message->send(self::QUEUE_ID);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return false;
		}

		return true;
	}

	/**
	 * @return string[]
	 */
	private static function normalizeCodes(array $codes): array
	{
		$codes = array_filter(
			array_map(static fn(mixed $code): string => is_scalar($code) ? trim((string)$code) : '', $codes),
			static fn(string $code): bool => $code !== '',
		);

		return array_values(array_unique($codes));
	}
}
