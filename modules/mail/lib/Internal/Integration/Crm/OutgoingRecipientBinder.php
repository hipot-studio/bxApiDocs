<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Integration\Crm;

use Bitrix\Mail\Helper\Mailbox\CrmImapFilter;
use Bitrix\Mail\Internals\MessageAccessTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\Mail\Address;
use Bitrix\Main\Type\Date;

/**
 * Binds a sent letter to CRM the way the CRM settings of its mailbox say.
 *
 * The recipients picked in the form carry no weight: a CRM contact chosen in the selector and an address
 * typed by hand are treated alike, and the mailbox alone decides whether the letter goes to CRM, which
 * entities it is bound to and whether a new one is created. A letter that is already bound is left as it is.
 */
class OutgoingRecipientBinder
{
	private const RECIPIENT_FIELDS = [
		'to' => 'FIELD_TO',
		'cc' => 'FIELD_CC',
		'bcc' => 'FIELD_BCC',
	];

	/**
	 * @param array{to?: string[], cc?: string[], bcc?: string[]} $recipientEmails Addresses the letter was
	 *     sent to, as "Name <email>" or a bare address. The stored header fields are cut at 255 characters,
	 *     so the full lists come from the send itself.
	 */
	public function bindAfterSend(int $mailboxId, int $messageId, array $recipientEmails): void
	{
		if ($mailboxId <= 0 || $messageId <= 0)
		{
			return;
		}

		try
		{
			if (!$this->isMailboxPolicyEnabled($mailboxId) || $this->hasCrmActivity($mailboxId, $messageId))
			{
				return;
			}

			$message = $this->loadMessage($mailboxId, $messageId);
			if ($message === null)
			{
				return;
			}

			$this->applyMailboxPolicy($this->prepareMessageFields($message, $recipientEmails));
		}
		catch (\Throwable $exception)
		{
			// The letter is already sent: a failure of the binding must not turn the send into an error
			(new LoggerFactory())->createById('mail.AddressBook')?->error(
				'Could not bind the sent message {messageId} of the mailbox {mailboxId} to CRM: {error}',
				[
					'mailboxId' => $mailboxId,
					'messageId' => $messageId,
					'error' => $exception->getMessage(),
				],
			);
		}
	}

	/**
	 * The letter a mailbox has just stored for the send, found by the Message-Id header it was sent with.
	 */
	public function findSentMessageId(int $mailboxId, string $messageIdHeader): int
	{
		$msgId = trim($messageIdHeader, " <>");
		if ($mailboxId <= 0 || $msgId === '')
		{
			return 0;
		}

		$row = MailMessageTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=MAILBOX_ID' => $mailboxId,
				'=MSG_ID' => $msgId,
			],
			'order' => ['ID' => 'DESC'],
			'limit' => 1,
		])->fetch();

		return $row ? (int)$row['ID'] : 0;
	}

	/**
	 * The actual gate of CRM mail processing of the mailbox: the same one its incoming letters go through.
	 */
	protected function isMailboxPolicyEnabled(int $mailboxId): bool
	{
		return Loader::includeModule('crm') && CrmImapFilter::isConnected($mailboxId);
	}

	protected function hasCrmActivity(int $mailboxId, int $messageId): bool
	{
		return MessageAccessTable::getCount([
			'=MAILBOX_ID' => $mailboxId,
			'=MESSAGE_ID' => $messageId,
			'=ENTITY_TYPE' => MessageAccessTable::ENTITY_TYPE_CRM_ACTIVITY,
		]) > 0;
	}

	/**
	 * CRM applies the settings of the mailbox itself: binding to found entities, creating a new one for an
	 * unknown address or refusing to, the employee and exclusion checks.
	 */
	protected function applyMailboxPolicy(array $message): void
	{
		$error = null;
		if (!\CCrmEMail::imapEmailMessageAdd($message, null, $error) && $error !== null)
		{
			throw new \RuntimeException($error instanceof \Bitrix\Main\Error ? $error->getMessage() : 'CRM error.');
		}
	}

	private function loadMessage(int $mailboxId, int $messageId): ?array
	{
		$message = MailMessageTable::getList([
			'select' => ['*'],
			'filter' => [
				'=ID' => $messageId,
				'=MAILBOX_ID' => $mailboxId,
			],
			'limit' => 1,
		])->fetch();

		return is_array($message) ? $message : null;
	}

	private function prepareMessageFields(array $message, array $recipientEmails): array
	{
		foreach ($message as $key => $value)
		{
			// CRM reads the dates the way the legacy mail filter hands them over: as strings of the site format
			if ($value instanceof Date)
			{
				$message[$key] = $value->toString();
			}
		}

		foreach (self::RECIPIENT_FIELDS as $field => $column)
		{
			$addresses = $this->normalizeAddresses((array)($recipientEmails[$field] ?? []));
			if ($addresses !== [])
			{
				$message[$column] = implode(', ', $addresses);
			}
		}

		$message['IS_OUTCOME'] = true;
		$message['IS_DRAFT'] = false;
		$message['IS_TRASH'] = false;
		$message['IS_SPAM'] = false;
		$message['IS_SEEN'] = true;

		return $message;
	}

	/**
	 * @return string[]
	 */
	private function normalizeAddresses(array $addresses): array
	{
		$result = [];

		foreach ($addresses as $item)
		{
			$address = new Address((string)$item);
			if (!$address->validate())
			{
				continue;
			}

			$email = mb_strtolower((string)$address->getEmail());
			if (isset($result[$email]))
			{
				continue;
			}

			$name = $this->decodeName(trim((string)$address->getName()));
			$result[$email] = $name === '' ? $email : sprintf('%s <%s>', $name, $email);
		}

		return array_values($result);
	}

	/**
	 * The send hands the addresses over MIME-encoded, while CRM names the entities it creates by these names.
	 */
	private function decodeName(string $name): string
	{
		if (!str_contains($name, '=?'))
		{
			return $name;
		}

		$decoded = mb_decode_mimeheader($name);

		return trim(is_string($decoded) ? $decoded : $name);
	}
}
