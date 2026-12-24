<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message\Dto;

/**
 * Folder scopes of the favorites section of several mailboxes, keyed by mailbox: DIR_MD5 is a hash of the path
 * alone, so one path may be the spam of one mailbox and an ordinary folder of another.
 * Both lists are in the shape of MessageFilter::addDirectoryScopes(); a mailbox without such folders is left out.
 */
final class FavoriteFolderScopes
{
	/**
	 * @param array<int, string[]> $allMailByMailbox Mailbox id => DIR_MD5 of its folders of the all mail set.
	 * @param array<int, string[]> $excludedByMailbox Mailbox id => DIR_MD5 of its spam and trash folders.
	 */
	public function __construct(
		public readonly array $allMailByMailbox,
		public readonly array $excludedByMailbox,
	)
	{
	}
}
