<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message\Avatar;

use Bitrix\Mail\Internal\Service\MessageList\AvatarConfigLoader;
use Bitrix\Mail\Internal\Service\MessageList\AvatarPresenter;
use Bitrix\Mail\Internal\Service\MessageList\SenderPresenter;
use Bitrix\Mail\Helper\Message;
use Bitrix\Mail\Message as MailMessage;
use Bitrix\Mail\MessageView\AvatarManager;
use Bitrix\Main\Mail\Address;

/**
 * Photo of the person a list row names, for clients that draw the row themselves: the sender of an incoming
 * message, the first recipient of an outgoing one. The choice and its priorities are those of the web list.
 * The caller has already checked access to the messages; the shared sender photo checks its own grounds.
 */
final class MessageAvatarService
{
	public const DEFAULT_SIZE = 120;

	/** @var \Closure(array $rows, int $userId, string $messageAccessToken): array */
	private readonly \Closure $avatarConfigsLoader;

	public function __construct(
		?\Closure $avatarConfigsLoader = null,
		private readonly SenderPresenter $senderPresenter = new SenderPresenter(),
	)
	{
		$this->avatarConfigsLoader = $avatarConfigsLoader
			?? static fn (array $rows, int $userId, string $messageAccessToken): array => (new AvatarConfigLoader(
				new AvatarManager($userId, $messageAccessToken, resolveRecipientAvatars: true),
			))->load($rows)
		;
	}

	/**
	 * @param array[] $rows `MESSAGE_ID`, `MAILBOX_ID`, `MAILBOX_EMAIL`, `FIELD_FROM`, `FIELD_TO`, `FIELD_CC`,
	 *                      `FIELD_BCC` of each message
	 * @param string $messageAccessToken Token the messages were opened with when the user reads them through
	 *                                   a binding (CRM) rather than a mailbox: the photo URL then carries it
	 * @return array<int, array{email: string, src: string, cacheIdentity?: string}> Only messages whose person
	 *         has a picture; `email` is the lowercased address of that person
	 */
	public function presentPrimary(
		array $rows,
		int $userId,
		int $size = self::DEFAULT_SIZE,
		string $messageAccessToken = '',
	): array
	{
		if ($rows === [])
		{
			return [];
		}

		$configs = ($this->avatarConfigsLoader)($rows, $userId, $messageAccessToken);
		$avatars = [];
		foreach ($rows as $row)
		{
			$messageId = (int)($row['MESSAGE_ID'] ?? 0);
			$mailboxEmail = (string)($row['MAILBOX_EMAIL'] ?? '');
			$avatar = $this->senderPresenter->present($row, $mailboxEmail, $configs, avatarSize: $size)['avatar'];
			$email = $this->resolvePersonEmail($row, $mailboxEmail);
			if (
				$messageId <= 0
				|| $email === null
				|| ($avatar['kind'] ?? null) !== AvatarPresenter::KIND_IMAGE
				|| empty($avatar['src'])
			)
			{
				continue;
			}

			$presented = ['email' => mb_strtolower($email), 'src' => (string)$avatar['src']];
			if (!empty($avatar['cacheIdentity']))
			{
				$presented['cacheIdentity'] = (string)$avatar['cacheIdentity'];
			}
			$avatars[$messageId] = $presented;
		}

		return $avatars;
	}

	/**
	 * The person a row names, as the web list names it: the first recipient of a letter the mailbox sent,
	 * otherwise the sender.
	 *
	 * @param array $row `MAILBOX_EMAIL`, `FIELD_FROM`, `FIELD_TO` of the letter
	 * @return array{email: string, name: string}|null Lowercased address and the display name, null when unreadable
	 */
	public function resolvePrimaryPerson(array $row): ?array
	{
		$mailboxEmail = (string)($row['MAILBOX_EMAIL'] ?? '');
		$email = $this->resolvePersonEmail($row, $mailboxEmail);
		if ($email === null)
		{
			return null;
		}

		$sender = AvatarManager::getAvatarKeyByString((string)($row['FIELD_FROM'] ?? ''));
		$field = $sender === $email ? (string)($row['FIELD_FROM'] ?? '') : (string)($row['FIELD_TO'] ?? '');
		foreach (Message::parseAddressList($field) as $candidate)
		{
			$address = new Address($candidate);
			if ($address->validate() && $address->getEmail() === $email)
			{
				$name = $address->getName() ? MailMessage::stripQuotes($address->getName()) : '';

				return ['email' => mb_strtolower($email), 'name' => (string)$name];
			}
		}

		return ['email' => mb_strtolower($email), 'name' => ''];
	}

	/** The same person SenderPresenter names: the first recipient only when the mailbox sent the message. */
	private function resolvePersonEmail(array $row, string $mailboxEmail): ?string
	{
		$from = (string)($row['FIELD_FROM'] ?? '');
		$to = (string)($row['FIELD_TO'] ?? '');
		$sender = AvatarManager::getAvatarKeyByString($from);
		$isOutgoing = $sender !== null && $sender === $mailboxEmail;

		return $isOutgoing && $to !== '' ? AvatarManager::getAvatarKeyByString($to) : $sender;
	}
}
