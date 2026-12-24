<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\AddressBook;

use Bitrix\Mail\Helper\Message\Loader\QueryBuilder;
use Bitrix\Mail\Internals\MailboxDirectoryTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\MailMessageUidTable;
use Bitrix\Main\Mail\Address;

/**
 * Reads the addressees of the letters a mailbox keeps in its sent folders, portion by portion in the order
 * of the letter id. The positions of the letters in the outgoing folders choose the letters; the logical
 * letters give the To, Cc and Bcc headers.
 */
final class SentHistoryCollector
{
	private const ADDRESS_FIELDS = ['FIELD_TO', 'FIELD_CC', 'FIELD_BCC'];

	/**
	 * @return array{emails: string[], lastId: int} Addresses of the portion, each lower-cased and as written,
	 *                                              and the id of its last letter; lastId equal to $afterMessageId
	 *                                              means the mailbox is read.
	 */
	public function collect(int $mailboxId, int $afterMessageId, int $limit): array
	{
		$messageIds = $this->findSentMessageIds($mailboxId, $afterMessageId, max(1, $limit));
		if ($messageIds === [])
		{
			return ['emails' => [], 'lastId' => $afterMessageId];
		}

		return [
			'emails' => $this->readAddresses($mailboxId, $messageIds),
			'lastId' => max($messageIds),
		];
	}

	/**
	 * Every outgoing folder is read along its own index range. A folder that filled the limit may hold more
	 * letters past its last one, so the portion stops at the smallest such boundary: whatever lies below it has
	 * been read from all the folders, and the next portion continues from there.
	 *
	 * @return int[]
	 */
	private function findSentMessageIds(int $mailboxId, int $afterMessageId, int $limit): array
	{
		$ids = [];
		$boundary = null;

		foreach ($this->findOutgoingDirHashes($mailboxId) as $dirHash)
		{
			$query = MailMessageUidTable::query()
				->setSelect(['MESSAGE_ID'])
				->where('MAILBOX_ID', $mailboxId)
				->where('DIR_MD5', $dirHash)
				->where('MESSAGE_ID', '>', $afterMessageId)
				->setOrder(['MESSAGE_ID' => 'ASC'])
				->setLimit($limit)
			;
			QueryBuilder::addGenerationScope($query, [$mailboxId]);

			$rowCount = 0;
			$lastId = 0;
			foreach ($query->exec() as $row)
			{
				$rowCount++;
				$lastId = (int)$row['MESSAGE_ID'];
				$ids[$lastId] = true;
			}

			if ($rowCount >= $limit)
			{
				$boundary = $boundary === null ? $lastId : min($boundary, $lastId);
			}
		}

		$ids = array_keys($ids);
		if ($boundary !== null)
		{
			$ids = array_filter($ids, static fn(int $id): bool => $id <= $boundary);
		}

		return array_values($ids);
	}

	/**
	 * @return string[]
	 */
	private function findOutgoingDirHashes(int $mailboxId): array
	{
		$query = MailboxDirectoryTable::query()
			->setSelect(['DIR_MD5'])
			->where('MAILBOX_ID', $mailboxId)
			->where('IS_OUTCOME', MailboxDirectoryTable::ACTIVE)
		;
		QueryBuilder::addGenerationScope($query, [$mailboxId]);

		$hashes = [];
		foreach ($query->exec() as $row)
		{
			$hash = (string)$row['DIR_MD5'];
			if ($hash !== '')
			{
				$hashes[$hash] = $hash;
			}
		}

		return array_values($hashes);
	}

	/**
	 * @param int[] $messageIds
	 * @return string[]
	 */
	private function readAddresses(int $mailboxId, array $messageIds): array
	{
		$rows = MailMessageTable::query()
			->setSelect(['ID', ...self::ADDRESS_FIELDS])
			->where('MAILBOX_ID', $mailboxId)
			->whereIn('ID', $messageIds)
			->fetchAll()
		;
		$rows = LetterAddressFields::restoreTruncated($mailboxId, $rows, self::ADDRESS_FIELDS);

		$emails = [];
		foreach ($rows as $row)
		{
			foreach (self::ADDRESS_FIELDS as $field)
			{
				foreach ($this->parseAddresses((string)$row[$field]) as $email)
				{
					$emails[$email] = $email;
				}
			}
		}

		return array_values($emails);
	}

	/**
	 * The same split as the address book collection uses, so both sides agree on what an address is.
	 *
	 * @return string[]
	 */
	private function parseAddresses(string $field): array
	{
		if (trim($field) === '')
		{
			return [];
		}

		$emails = [];
		foreach (explode(',', $field) as $item)
		{
			$address = new Address(trim($item));
			if ($address->validate())
			{
				$email = trim((string)$address->getEmail());
				if ($email !== '')
				{
					// The book keeps an address as it was written; a case-sensitive comparison needs that form too.
					$emails[] = mb_strtolower($email);
					$emails[] = $email;
				}
			}
		}

		return $emails;
	}
}
