<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\AddressBook;

use Bitrix\Mail\Helper\MailContact;
use Bitrix\Mail\Internal\Repository\AddressBook\ContactMailboxLinkRepository;
use Bitrix\Mail\Internal\Repository\AddressBook\ContactTouchRepository;
use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\FinderDestTable;
use Bitrix\Main\Mail\Address;
use Bitrix\Main\Result;

/**
 * The touch of a contact of the personal address book: the contact the user sent a letter to, got from the
 * owner of a shared mailbox, or added by hand becomes visible. A contact the user already has keeps its ID.
 */
final class ContactTouchService
{
	public const ERROR_INVALID_USER = 'INVALID_USER';
	public const ERROR_INVALID_EMAIL = 'INVALID_EMAIL';
	public const ERROR_EMAIL_EXISTS = 'CONTACT_EMAIL_ALREADY_EXISTS';
	public const ERROR_CONTACT_NOT_FOUND = 'CONTACT_NOT_FOUND';

	private const LAST_RECIPIENTS_CONTEXT = 'MAIL_LAST_RCPT';
	private const LAST_RECIPIENT_CODE_PREFIX = 'MC';

	private const ICON_INITIALS_MAX_LENGTH = 3;

	private const RECIPIENT_FIELDS = [
		MailContactTable::ADDED_TYPE_TO,
		MailContactTable::ADDED_TYPE_CC,
		MailContactTable::ADDED_TYPE_BCC,
	];

	private readonly ContactTouchRepository $repository;
	private readonly ContactMailboxLinkRepository $linkRepository;

	public function __construct(
		?ContactTouchRepository $repository = null,
		?ContactMailboxLinkRepository $linkRepository = null,
	)
	{
		$this->repository = $repository ?? new ContactTouchRepository();
		$this->linkRepository = $linkRepository ?? new ContactMailboxLinkRepository();
	}

	/**
	 * @param list<array{EMAIL: string, NAME?: string, ICON?: array}> $contacts Invalid addresses are skipped.
	 * @return Result data `['ids' => array<string, int>, 'names' => array<string, string>]`: lower-cased address =>
	 *                ID and stored name of the contact.
	 */
	public function touch(int $userId, array $contacts, TouchMode $mode): Result
	{
		$result = new Result();
		if ($userId <= 0)
		{
			return $result->addError(new Error('The owner of the address book is not set', self::ERROR_INVALID_USER));
		}

		$rows = $this->normalizeContacts($contacts, $mode);
		if ($rows === [])
		{
			return $result->setData(['ids' => [], 'names' => []]);
		}

		$stored = $this->repository->upsert(
			$userId,
			array_values($rows),
			$mode->overwritesData(),
			$mode->isSafeFromRecount(),
		);

		return $result->setData([
			'ids' => array_map(static fn(array $contact): int => $contact['ID'], $stored),
			'names' => array_map(static fn(array $contact): string => $contact['NAME'], $stored),
		]);
	}

	/**
	 * Touches the addressees of a letter that was actually sent and puts them on top of the last recipients.
	 *
	 * @param array $rawRecipientFields The To, Cc and Bcc values of the sent letter, keyed by the field name or
	 *                                  listed in that order; a value is a comma-separated header or a list of them.
	 * @param int|null $mailboxId The mailbox the letter left from: the touched contacts of the author are linked
	 *                            with it. A failed link is logged only, the touch stands.
	 */
	public function touchSent(int $authorId, array $rawRecipientFields, ?int $mailboxId = null): Result
	{
		$contacts = [];
		$position = 0;
		foreach ($rawRecipientFields as $field => $value)
		{
			$addedFrom = $this->resolveRecipientField($field, $position++);
			foreach ($this->parseRecipients($value) as $email => $name)
			{
				$contacts[$email] ??= ['EMAIL' => $email, 'NAME' => $name, 'ADDED_FROM' => $addedFrom];
			}
		}

		$result = $this->touch($authorId, array_values($contacts), TouchMode::Send);
		if ($result->isSuccess())
		{
			$ids = $result->getData()['ids'] ?? [];
			$this->updateLastRecipients($authorId, $ids);
			if ($mailboxId > 0)
			{
				$this->linkWithMailbox($authorId, $ids, $mailboxId);
			}
		}

		return $result;
	}

	/**
	 * Saves an existing contact edited by hand: the address may change, and the contact becomes visible.
	 * The address of another contact of the same book is refused, the two records are never merged.
	 *
	 * @param array{EMAIL: string, NAME?: string, ICON?: array} $contact
	 * @return Result data `['ids' => array<string, int>, 'names' => array<string, string>]`; an error
	 *                CONTACT_EMAIL_ALREADY_EXISTS carries customData
	 *                `['lastFound' => [['ID' => int, 'NAME' => string, 'EMAIL' => string]]]`.
	 */
	public function edit(int $userId, int $contactId, array $contact): Result
	{
		$result = new Result();
		if ($userId <= 0)
		{
			return $result->addError(new Error('The owner of the address book is not set', self::ERROR_INVALID_USER));
		}

		$stored = $this->repository->findById($contactId);
		if ($stored === null || $stored['USER_ID'] !== $userId)
		{
			return $result->addError(new Error('The contact is not found', self::ERROR_CONTACT_NOT_FOUND));
		}

		$email = self::normalizeEmail((string)($contact['EMAIL'] ?? ''));
		if (!self::isValidEmail($email))
		{
			return $result->addError(new Error('The address is invalid', self::ERROR_INVALID_EMAIL));
		}

		$holder = $this->repository->findOtherByEmail($userId, $email, $contactId);
		if ($holder !== null)
		{
			return $result->addError($this->createEmailExistsError($holder));
		}

		$name = self::resolveName($contact['NAME'] ?? null, $email);
		$data = [
			'EMAIL' => $email,
			'NAME' => $name,
			'ICON' => is_array($contact['ICON'] ?? null)
				? self::sanitizeIcon($contact['ICON'], $email, $name)
				: null,
		];

		try
		{
			$updated = $this->repository->updateManual($contactId, $data);
		}
		catch (SqlQueryException)
		{
			// Another request took the address between the check and the update.
			$holder = $this->repository->findOtherByEmail($userId, $email, $contactId);

			return $result->addError(
				$holder !== null
					? $this->createEmailExistsError($holder)
					: new Error('The contact is not saved', self::ERROR_CONTACT_NOT_FOUND)
			);
		}

		if (!$updated)
		{
			return $result->addError(new Error('The contact is not saved', self::ERROR_CONTACT_NOT_FOUND));
		}

		return $result->setData(['ids' => [$email => $contactId], 'names' => [$email => $data['NAME']]]);
	}

	public static function isValidEmail(string $email): bool
	{
		return $email !== '' && check_email($email, true);
	}

	public static function normalizeEmail(string $email): string
	{
		return MailContactTable::normalizeEmail($email);
	}

	/**
	 * @return array<string, array{EMAIL: string, NAME: string, ICON: array|null, ADDED_FROM: string, KEEP_NAME: bool}>
	 */
	private function normalizeContacts(array $contacts, TouchMode $mode): array
	{
		$rows = [];
		foreach ($contacts as $contact)
		{
			if (!is_array($contact))
			{
				continue;
			}

			$email = self::normalizeEmail((string)($contact['EMAIL'] ?? ''));
			if (!self::isValidEmail($email))
			{
				continue;
			}

			$name = self::resolveName($contact['NAME'] ?? null, $email);

			$rows[$email] = [
				'EMAIL' => $email,
				'NAME' => $name,
				'ICON' => self::sanitizeIcon($contact['ICON'] ?? null, $email, $name),
				'ADDED_FROM' => $this->resolveAddedFrom($contact['ADDED_FROM'] ?? null, $mode),
				'KEEP_NAME' => !self::carriesName($contact['NAME'] ?? null, $email),
			];
		}

		return $rows;
	}

	/**
	 * The icon comes from the client and is copied to the books of other users: only a hex color and a few
	 * letters of the initials are kept, the rest is built anew. No icon at all gives a new one.
	 *
	 * @return array{INITIALS: string, COLOR: string}
	 */
	private static function sanitizeIcon(mixed $icon, string $email, string $name): array
	{
		$generated = MailContact::getIconData($email, $name);
		if (!is_array($icon))
		{
			return $generated;
		}

		$color = is_string($icon['COLOR'] ?? null) ? trim($icon['COLOR']) : '';
		if (!preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $color))
		{
			$color = (string)$generated['COLOR'];
		}

		$initials = is_string($icon['INITIALS'] ?? null) ? $icon['INITIALS'] : '';
		$initials = (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $initials);
		$initials = mb_substr($initials, 0, self::ICON_INITIALS_MAX_LENGTH);
		if ($initials === '')
		{
			$initials = (string)$generated['INITIALS'];
		}

		return ['INITIALS' => $initials, 'COLOR' => $color];
	}

	private function resolveAddedFrom(mixed $addedFrom, TouchMode $mode): string
	{
		if ($mode === TouchMode::Manual)
		{
			return MailContactTable::ADDED_TYPE_MANUAL;
		}

		return in_array($addedFrom, self::RECIPIENT_FIELDS, true) ? $addedFrom : MailContactTable::ADDED_TYPE_TO;
	}

	private static function resolveName(mixed $name, string $email): string
	{
		$name = is_string($name) ? trim($name) : '';

		return $name !== '' ? $name : explode('@', $email)[0];
	}

	/**
	 * The compose form adds a typed address with the address as the name: such a name names nobody.
	 */
	private static function carriesName(mixed $name, string $email): bool
	{
		$name = is_string($name) ? trim($name) : '';

		return $name !== '' && self::normalizeEmail($name) !== $email;
	}

	private function resolveRecipientField(int|string $field, int $position): string
	{
		$field = is_string($field) ? mb_strtoupper($field) : (self::RECIPIENT_FIELDS[$position] ?? '');

		return in_array($field, self::RECIPIENT_FIELDS, true) ? $field : MailContactTable::ADDED_TYPE_TO;
	}

	/**
	 * @return array<string, string> Lower-cased address => display name.
	 */
	private function parseRecipients(mixed $value): array
	{
		$headers = is_array($value) ? $value : [$value];

		$recipients = [];
		foreach ($headers as $header)
		{
			if (!is_string($header) || trim($header) === '')
			{
				continue;
			}

			foreach (explode(',', $header) as $item)
			{
				$address = new Address(trim($item));
				if (!$address->validate())
				{
					continue;
				}

				$email = self::normalizeEmail((string)$address->getEmail());
				$recipients[$email] ??= self::decodeName((string)$address->getName());
			}
		}

		return $recipients;
	}

	/**
	 * The outgoing agent writes names as MIME encoded-words.
	 */
	private static function decodeName(string $name): string
	{
		if (!str_contains($name, '=?'))
		{
			return trim($name);
		}

		$decoded = mb_decode_mimeheader($name);

		return trim(is_string($decoded) ? $decoded : $name);
	}

	/**
	 * @param array<string, int> $ids
	 */
	private function updateLastRecipients(int $userId, array $ids): void
	{
		if ($ids === [])
		{
			return;
		}

		FinderDestTable::merge([
			'USER_ID' => $userId,
			'CONTEXT' => self::LAST_RECIPIENTS_CONTEXT,
			'CODE' => array_map(
				static fn(int $id): string => self::LAST_RECIPIENT_CODE_PREFIX . $id,
				array_values($ids),
			),
		]);
	}

	/**
	 * @param array<string, int> $ids
	 */
	private function linkWithMailbox(int $userId, array $ids, int $mailboxId): void
	{
		try
		{
			$this->linkRepository->link($userId, array_values($ids), $mailboxId);
		}
		catch (\Throwable $exception)
		{
			(new LoggerFactory())->createById('mail.AddressBook')?->error(
				'Could not link the contacts of the user {userId} with the mailbox {mailboxId}: {error}',
				['userId' => $userId, 'mailboxId' => $mailboxId, 'error' => $exception->getMessage()],
			);
		}
	}

	/**
	 * @param array{ID: int, NAME: string, EMAIL: string} $holder
	 */
	private function createEmailExistsError(array $holder): Error
	{
		return new Error(
			'Another contact of the address book has this address',
			self::ERROR_EMAIL_EXISTS,
			['lastFound' => [$holder]],
		);
	}
}
