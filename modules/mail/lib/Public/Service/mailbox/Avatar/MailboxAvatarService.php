<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Mailbox\Avatar;

use Bitrix\Mail\Internal\Service\Mailbox\Avatar\AvatarService;
use Bitrix\Mail\MailboxTable;

/**
 * Photos of mailboxes for clients that draw them themselves. The feature flag and the access of the current
 * user to each mailbox are checked by the mail module: a mailbox without a photo, or one the user cannot see,
 * is simply absent from the result.
 */
final class MailboxAvatarService
{
	/** @var \Closure(int[] $mailboxIds): array */
	private readonly \Closure $displayDataLoader;
	/** @var \Closure(): array */
	private readonly \Closure $mailboxesLoader;

	public function __construct(?\Closure $displayDataLoader = null, ?\Closure $mailboxesLoader = null)
	{
		$this->displayDataLoader = $displayDataLoader
			?? static fn (array $mailboxIds): array => (new AvatarService())->getDisplayData($mailboxIds)
		;
		$this->mailboxesLoader = $mailboxesLoader ?? static fn (): array => MailboxTable::getUserMailboxes();
	}

	/**
	 * Photos of the mailboxes of the current user by their address: a client that names a sender by its address
	 * (the compose form, the signatures) finds the photo of the mailbox behind it.
	 *
	 * @return array<string, string> Lowercased address of the mailbox => relative URL of its photo
	 */
	public function getUrlsByEmail(): array
	{
		$emails = [];
		foreach (($this->mailboxesLoader)() as $mailbox)
		{
			$mailboxId = (int)($mailbox['ID'] ?? 0);
			$email = mb_strtolower(trim((string)($mailbox['EMAIL'] ?? '')));
			if ($mailboxId > 0 && $email !== '')
			{
				$emails[$mailboxId] = $email;
			}
		}

		$result = [];
		foreach ($this->getUrls(array_keys($emails)) as $mailboxId => $url)
		{
			$result[$emails[$mailboxId]] ??= $url;
		}

		return $result;
	}

	/**
	 * @param int[] $mailboxIds
	 * @return array<int, string> Relative URL of the photo by mailbox id
	 */
	public function getUrls(array $mailboxIds): array
	{
		if ($mailboxIds === [])
		{
			return [];
		}

		$urls = [];
		foreach (($this->displayDataLoader)($mailboxIds) as $mailboxId => $data)
		{
			$url = $data['url'] ?? null;
			if (is_string($url) && $url !== '')
			{
				$urls[(int)$mailboxId] = $url;
			}
		}

		return $urls;
	}
}
