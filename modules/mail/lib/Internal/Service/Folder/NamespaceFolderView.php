<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\Enum\Mailbox\EntityOptionsType;
use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\Helper\Mailbox\Options\EntityDataHelper;
use Bitrix\Mail\Imap;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;
use Bitrix\Mail\MailboxDirectory as MailboxDirectoryRepository;

/**
 * How the folders of a Mail24 mailbox are shown when the server keeps the personal folders inside the inbox
 * (the namespace "INBOX."): the folders of that namespace stand at the top of the tree, next to the inbox, while the
 * portal keeps them under the inbox as the server does. A folder of the namespace is shown one level higher than it
 * is stored, so the limit of nesting counts the levels the user sees.
 *
 * The namespace is the one the server announced the last time the portal asked it (NAMESPACE, RFC 2342); before
 * that it is guessed from the system folders kept inside the inbox. Off when folder management is off or the mailbox
 * is not a Mail24 one: the tree is then shown as it is stored.
 */
final class NamespaceFolderView
{
	public const PROPERTY_NAME = 'FOLDER_NAMESPACE_PREFIX';
	private const SYSTEM_PATH_TYPES = ['isOutcome', 'isTrash', 'isSpam', 'isDraft'];

	private function __construct(
		private readonly ?MailboxDirectory $namespaceDir,
	)
	{
	}

	/**
	 * @param MailboxDirectory[]|null $dirs the folders of the mailbox, read from the portal when not given
	 * @param null|\Closure(int): bool $isEnabled whether the view applies to the mailbox, by its id
	 */
	public static function forMailbox(int $mailboxId, ?array $dirs = null, ?\Closure $isEnabled = null): self
	{
		$isEnabled ??= self::isEnabledFor(...);
		if ($mailboxId <= 0 || !$isEnabled($mailboxId))
		{
			return new self(null);
		}

		$dirs ??= array_values(MailboxDirectoryRepository::fetchAll($mailboxId) ?? []);

		return new self(self::findNamespaceDir($dirs, self::readPrefix($mailboxId)));
	}

	/**
	 * Keeps the prefix of the personal namespace the server announced; an empty one when it has none.
	 */
	public static function rememberPrefix(int $mailboxId, string $prefix): void
	{
		if ($mailboxId <= 0 || self::readPrefix($mailboxId) === $prefix)
		{
			return;
		}

		EntityDataHelper::setValue(
			$mailboxId,
			EntityOptionsType::Mailbox,
			(string)$mailboxId,
			self::PROPERTY_NAME,
			$prefix,
		);
	}

	/**
	 * Asks the server for its personal namespace once, when the portal has not learned it yet: a server that keeps
	 * the folders inside the inbox shows only the inbox to the synchronization of the tree.
	 *
	 * @param null|\Closure(int): ?Imap $clientFactory the IMAP client of the mailbox
	 * @param null|\Closure(int): bool $isEnabled whether the view applies to the mailbox, by its id
	 */
	public static function learnFromServer(
		int $mailboxId,
		?\Closure $clientFactory = null,
		?\Closure $isEnabled = null,
	): void
	{
		$isEnabled ??= self::isEnabledFor(...);
		if ($mailboxId <= 0 || self::readPrefix($mailboxId) !== null || !$isEnabled($mailboxId))
		{
			return;
		}

		$client = ($clientFactory ?? self::createClient(...))($mailboxId);
		$namespace = $client?->getNamespace($error);
		if ($namespace !== null)
		{
			self::rememberPrefix($mailboxId, (string)$namespace['prefix']);
		}
	}

	private static function createClient(int $mailboxId): ?Imap
	{
		$mailbox = Mailbox::prepareMailbox(['=ID' => $mailboxId, '=ACTIVE' => 'Y']);
		if (empty($mailbox))
		{
			return null;
		}

		return new Imap(
			$mailbox['SERVER'],
			$mailbox['PORT'],
			$mailbox['USE_TLS'] === 'Y' || $mailbox['USE_TLS'] === 'S',
			$mailbox['USE_TLS'] === 'Y',
			$mailbox['LOGIN'],
			$mailbox['PASSWORD'],
		);
	}

	private static function readPrefix(int $mailboxId): ?string
	{
		$value = EntityDataHelper::getValue(
			$mailboxId,
			EntityOptionsType::Mailbox,
			(string)$mailboxId,
			self::PROPERTY_NAME,
		);

		return $value === null ? null : (string)$value;
	}

	public static function off(): self
	{
		return new self(null);
	}

	public function isActive(): bool
	{
		return $this->namespaceDir !== null;
	}

	public function getNamespaceDirId(): ?int
	{
		return $this->namespaceDir === null ? null : (int)$this->namespaceDir->getId();
	}

	/**
	 * The parent the folder is shown under: a folder right under the namespace is shown at the top, 0.
	 */
	public function visibleParentId(MailboxDirectory $dir): int
	{
		$parentId = (int)$dir->getParentId();
		if ($this->namespaceDir !== null && $parentId === (int)$this->namespaceDir->getId())
		{
			return 0;
		}

		return $parentId;
	}

	/**
	 * The level the folder is shown at, 1 for the top.
	 */
	public function visibleLevel(MailboxDirectory $dir): int
	{
		return max(1, (int)$dir->getLevel() - $this->levelShift((string)$dir->getPath()));
	}

	/**
	 * How many levels a folder of the given path is shown above the level it is stored at.
	 */
	public function levelShift(string $path): int
	{
		if ($this->namespaceDir === null)
		{
			return 0;
		}

		return str_starts_with($path, $this->namespacePrefix()) ? (int)$this->namespaceDir->getLevel() : 0;
	}

	/**
	 * Whether the folder is the namespace itself: it is shown without the folders it holds.
	 */
	public function isNamespaceDir(MailboxDirectory|int $dir): bool
	{
		$id = $dir instanceof MailboxDirectory ? (int)$dir->getId() : $dir;

		return $this->namespaceDir !== null && $id === (int)$this->namespaceDir->getId();
	}

	private function namespacePrefix(): string
	{
		return $this->namespaceDir->getPath() . $this->namespaceDir->getDelimiter();
	}

	private static function isEnabledFor(int $mailboxId): bool
	{
		return Feature::isMail24FolderManagementAvailable() && (new FolderManagementPolicy())->isMail24Mailbox($mailboxId);
	}

	/**
	 * The inbox is the namespace of the personal folders when the server said so, or, until it has, when the system
	 * folders of the server live inside it, as the settings and the creation of a folder judge it.
	 *
	 * @param MailboxDirectory[] $dirs
	 * @param string|null $announcedPrefix the prefix the server announced, null when it was not asked yet
	 */
	private static function findNamespaceDir(array $dirs, ?string $announcedPrefix): ?MailboxDirectory
	{
		$income = null;
		foreach ($dirs as $dir)
		{
			if ($dir instanceof MailboxDirectory && $dir->isIncome())
			{
				$income = $dir;
				break;
			}
		}

		if ($income === null || (string)$income->getDelimiter() === '')
		{
			return null;
		}

		$prefix = $income->getPath() . $income->getDelimiter();
		if ($announcedPrefix !== null)
		{
			return $announcedPrefix === $prefix ? $income : null;
		}

		foreach ($dirs as $dir)
		{
			if (!$dir instanceof MailboxDirectory || !str_starts_with((string)$dir->getPath(), $prefix))
			{
				continue;
			}

			foreach (self::SYSTEM_PATH_TYPES as $type)
			{
				if ($dir->$type())
				{
					return $income;
				}
			}
		}

		return null;
	}
}
