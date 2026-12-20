<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Internal\Service\FolderRoleMap;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;

/** What a row asks of its folder. A folder the screen does not know answers as an ordinary one. */
final class DirectoryFlags
{
	public function __construct(
		public readonly bool $isSpam = false,
		public readonly bool $isTrash = false,
	)
	{
	}

	public static function fromDirectory(?MailboxDirectory $directory): self
	{
		if ($directory === null)
		{
			return new self();
		}

		return new self($directory->isSpam(), $directory->isTrash());
	}

	/**
	 * The folder of a row of the all mail list, asked of the mailbox the row belongs to: one path may be
	 * the spam of one mailbox and an ordinary folder of another.
	 */
	public static function fromFolderRoles(FolderRoleMap $roles, int $mailboxId, string $dirMd5): self
	{
		return new self($roles->isSpam($mailboxId, $dirMd5), $roles->isTrash($mailboxId, $dirMd5));
	}
}
