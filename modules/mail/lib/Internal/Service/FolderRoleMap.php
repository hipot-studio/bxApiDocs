<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service;

/**
 * Roles of the folders of several mailboxes, keyed by mailbox: DIR_MD5 is a hash of the path alone,
 * so one path may be the spam of one mailbox and an ordinary folder of another.
 */
final class FolderRoleMap
{
	/** @var array<int, array<string, true>> */
	private readonly array $spam;

	/** @var array<int, array<string, true>> */
	private readonly array $trash;

	/** @var array<int, array<string, true>> */
	private readonly array $allMail;

	/**
	 * @param array<int, string[]> $spam Mailbox id => DIR_MD5 of its spam folders.
	 * @param array<int, string[]> $trash Mailbox id => DIR_MD5 of its trash folders.
	 * @param array<int, string[]> $allMail Mailbox id => DIR_MD5 of its folders of the all mail set.
	 */
	public function __construct(array $spam, array $trash, array $allMail = [])
	{
		$this->spam = self::index($spam);
		$this->trash = self::index($trash);
		$this->allMail = self::index($allMail);
	}

	public function isSpam(int $mailboxId, string $dirMd5): bool
	{
		return isset($this->spam[$mailboxId][$dirMd5]);
	}

	public function isTrash(int $mailboxId, string $dirMd5): bool
	{
		return isset($this->trash[$mailboxId][$dirMd5]);
	}

	/**
	 * Whether the folder is the spam or the trash of the mailbox.
	 */
	public function isExcluded(int $mailboxId, string $dirMd5): bool
	{
		return $this->isSpam($mailboxId, $dirMd5) || $this->isTrash($mailboxId, $dirMd5);
	}

	/**
	 * The spam and trash folders of every mailbox, in the shape of MessageFilter::addDirectoryScopes().
	 *
	 * @return array<int, string[]> Mailbox id => DIR_MD5 list; a mailbox without such folders is left out.
	 */
	public function excludedByMailbox(): array
	{
		return self::lists(array_replace_recursive($this->spam, $this->trash));
	}

	/**
	 * The folders of the all mail set of every mailbox: the synced ones that are neither spam, trash, sent
	 * nor drafts - the rule of MailboxDirectoryHelper::getSyncDirsMd5().
	 *
	 * @return array<int, string[]> Mailbox id => DIR_MD5 list; a mailbox without such folders is left out.
	 */
	public function allMailByMailbox(): array
	{
		return self::lists($this->allMail);
	}

	/**
	 * The arguments of MessageFilter::addDirectoryScopes() for the favorites section: on the all mail screen
	 * only the folders of the all mail set of each mailbox, on the screen of one mailbox all but its spam
	 * and trash.
	 *
	 * @return array{0: array<int, string[]>, 1: array<int, string[]>|null}
	 */
	public function favoritesScopes(bool $isAllMailMode): array
	{
		if ($isAllMailMode)
		{
			return [[], $this->allMailByMailbox()];
		}

		return [$this->excludedByMailbox(), null];
	}

	/**
	 * @param array<int, string[]> $hashesByMailbox
	 * @return array<int, array<string, true>>
	 */
	private static function index(array $hashesByMailbox): array
	{
		$index = [];
		foreach ($hashesByMailbox as $mailboxId => $hashes)
		{
			foreach ($hashes as $hash)
			{
				if (is_string($hash) && $hash !== '')
				{
					$index[(int)$mailboxId][$hash] = true;
				}
			}
		}

		return $index;
	}

	/**
	 * @param array<int, array<string, true>> $index
	 * @return array<int, string[]>
	 */
	private static function lists(array $index): array
	{
		return array_map(
			static fn (array $hashes): array => array_map('strval', array_keys($hashes)),
			$index,
		);
	}
}
