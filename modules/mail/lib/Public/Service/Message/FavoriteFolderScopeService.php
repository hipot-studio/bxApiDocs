<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message;

use Bitrix\Mail\Internal\Service\FolderRoleMapReader;
use Bitrix\Mail\Public\Service\Message\Dto\FavoriteFolderScopes;

/**
 * Folder scopes of the favorites section for other modules, read from the same folder role map as the web list,
 * so the section and the star follow one rule everywhere.
 * The all mail set follows the rule of MailboxDirectoryHelper::getSyncDirsMd5(): the synced folders that are
 * neither spam, trash, sent nor drafts. Every folder is taken within the generation serving its mailbox
 * (GenerationScope::servingMailboxes()): the active one while the mailbox has a pointer, and all but the ones
 * it is preparing while it has none.
 * The caller chooses the mailboxes and checks the access to them; invalid ids are dropped without a query.
 */
final class FavoriteFolderScopeService
{
	public function __construct(
		private readonly FolderRoleMapReader $folderRolesReader = new FolderRoleMapReader(),
	)
	{
	}

	/**
	 * The scopes of the favorites section of the all mail screen: the all mail set to include and the spam and
	 * trash of every mailbox, by one read of the folders.
	 *
	 * @param int[] $mailboxIds
	 */
	public function getAllMailScopes(array $mailboxIds): FavoriteFolderScopes
	{
		$map = $this->folderRolesReader->read($mailboxIds);

		return new FavoriteFolderScopes($map->allMailByMailbox(), $map->excludedByMailbox());
	}

	/**
	 * The spam and trash folders of every mailbox, which a message may not be starred in.
	 *
	 * @param int[] $mailboxIds
	 * @return array<int, string[]> Mailbox id => DIR_MD5 list in the shape of MessageFilter::addDirectoryScopes();
	 *     a mailbox without such folders is left out.
	 */
	public function getExcludedByMailbox(array $mailboxIds): array
	{
		return $this->folderRolesReader->readSpamAndTrash($mailboxIds)->excludedByMailbox();
	}
}
