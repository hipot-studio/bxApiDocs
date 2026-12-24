<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\Imap;
use Bitrix\Mail\Internal\Service\SourceGeneration\GenerationScope;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;
use Bitrix\Mail\Internals\MailboxDirectoryTable;
use Bitrix\Mail\MailboxDirectory as MailboxDirectoryRepository;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Result;
use Bitrix\Main\Text\Emoji;
use Psr\Log\LoggerInterface;

/**
 * Creates the folders of a Mail24 mailbox with the IMAP commands of the module.
 *
 * The server is asked first and the portal follows its answer: a refusal leaves the tree of the portal as it was.
 * The folder is created under the sync lock of the mailbox, so a synchronization of the tree does not come between
 * the server and the portal. Access to the mailbox is the business of the caller (FolderManagementPolicy::check).
 */
final class FolderService
{
	private const LOGGER_ID = 'mail.Folder';
	private const HAS_NO_CHILDREN = '\HasNoChildren';
	private const HAS_CHILDREN = '\HasChildren';

	private readonly \Closure $clientFactory;
	private readonly FolderTreeValidator $validator;
	private readonly \Closure $treeBuilder;
	private readonly FolderTreePublisher $publisher;
	private readonly FailedSubscriptions $failedSubscriptions;
	private readonly ?LoggerInterface $logger;
	private readonly \Closure $namespaceView;

	/**
	 * @param null|\Closure(int): ?Imap $clientFactory the IMAP client of the mailbox
	 * @param null|\Closure(int): array $treeBuilder the tree of the left menu of the mailbox
	 * @param null|\Closure(int, MailboxDirectory[]): NamespaceFolderView $namespaceView how the tree of the mailbox
	 *     is shown, by the mailbox and its folders
	 */
	public function __construct(
		?\Closure $clientFactory = null,
		?FolderTreeValidator $validator = null,
		?FolderManagementPolicy $policy = null,
		?\Closure $treeBuilder = null,
		?FolderTreePublisher $publisher = null,
		?LoggerInterface $logger = null,
		?FailedSubscriptions $failedSubscriptions = null,
		?\Closure $namespaceView = null,
	)
	{
		$this->namespaceView = $namespaceView
			?? static fn (int $mailboxId, array $tree): NamespaceFolderView
				=> NamespaceFolderView::forMailbox($mailboxId, $tree);
		$this->clientFactory = $clientFactory ?? self::createClient(...);
		$this->validator = $validator ?? new FolderTreeValidator($policy ?? new FolderManagementPolicy());
		$this->treeBuilder = $treeBuilder ?? self::buildTree(...);
		$this->publisher = $publisher ?? new FolderTreePublisher();
		$this->logger = $logger ?? (new LoggerFactory())->createById(self::LOGGER_ID);
		$this->failedSubscriptions = $failedSubscriptions ?? new FailedSubscriptions($this->logger);
	}

	/**
	 * @param int $parentId 0 for a folder at the top of the personal folders
	 * @return Result data on success: ['folder' => array, 'tree' => array]; MAIL_FOLDER_OPERATION_IN_PROGRESS
	 *     while a synchronization of the mailbox holds its lock
	 */
	public function create(int $mailboxId, string $name, int $parentId): Result
	{
		if (!MailboxLock::acquire($mailboxId))
		{
			return self::refuse(FolderErrorCode::OperationInProgress);
		}

		try
		{
			return $this->createLocked($mailboxId, trim($name), $parentId);
		}
		finally
		{
			MailboxLock::release($mailboxId);
		}
	}

	private function createLocked(int $mailboxId, string $name, int $parentId): Result
	{
		$tree = $this->loadTree($mailboxId);
		$client = ($this->clientFactory)($mailboxId);
		if ($client === null)
		{
			return self::refuse(FolderErrorCode::ServerUnavailable);
		}

		$place = $this->resolvePlace($client, $tree, $parentId, $mailboxId);
		$delimiter = $place['parent'] !== null
			? (string)$place['parent']->getDelimiter()
			: self::findDelimiter($tree);

		$code = $this->validator->validateName($name, $delimiter)
			?? $this->validator->validatePlacement(
				$tree,
				$parentId > 0 ? $parentId : $place['parent']?->getId(),
				$name,
				$place['namespaceDir']?->getId(),
				($this->namespaceView)($mailboxId, $tree),
			);
		if ($code === null && $place['parent'] !== null && $delimiter === '')
		{
			$code = FolderErrorCode::ParentInvalid;
		}
		if ($code !== null)
		{
			return self::refuse($code);
		}

		$parent = $place['parent'];
		$path = $parent !== null ? $parent->getPath() . $delimiter . $name : $place['prefix'] . $name;

		if (!$client->createMailbox($path, $error, $refusal))
		{
			return $this->serverError('CREATE', $path, $refusal, $error);
		}

		$added = MailboxDirectoryTable::add([
			'MAILBOX_ID' => $mailboxId,
			'GENERATION_ID' => GenerationScope::servingMailbox($mailboxId)->getStampGenerationId(),
			'NAME' => Emoji::encode($name),
			'PATH' => Emoji::encode($path),
			'LEVEL' => $parent !== null ? (int)$parent->getLevel() + 1 : 1,
			'PARENT_ID' => $parent?->getId(),
			'ROOT_ID' => $parent !== null ? ((int)$parent->getRootId() ?: (int)$parent->getId()) : null,
			'FLAGS' => self::HAS_NO_CHILDREN,
			'DELIMITER' => $delimiter,
			'DIR_MD5' => md5(Emoji::encode($path)),
			'IS_SYNC' => MailboxDirectoryTable::ACTIVE,
			'IS_INCOME' => MailboxDirectoryTable::INACTIVE,
			'IS_OUTCOME' => MailboxDirectoryTable::INACTIVE,
			'IS_DRAFT' => MailboxDirectoryTable::INACTIVE,
			'IS_TRASH' => MailboxDirectoryTable::INACTIVE,
			'IS_SPAM' => MailboxDirectoryTable::INACTIVE,
			'IS_DISABLED' => MailboxDirectoryTable::INACTIVE,
		]);
		if (!$added->isSuccess())
		{
			// The folder is on the server already; the next synchronization of the tree writes it down
			$this->logger?->error('Created folder is not written down', [
				'mailboxId' => $mailboxId,
				'errors' => $added->getErrorMessages(),
			]);

			return (new Result())->addErrors($added->getErrors());
		}

		if ($parent !== null)
		{
			self::markHasChildren($parent);
		}

		$this->subscribe($client, $mailboxId, $path);

		MailboxDirectoryRepository::invalidateCache($mailboxId);
		$this->publisher->publish($mailboxId, (int)$added->getId(), FolderTreePublisher::ACTION_CREATED);

		return (new Result())->setData([
			'folder' => self::folderData((int)$added->getId()),
			'tree' => ($this->treeBuilder)($mailboxId),
		]);
	}

	/**
	 * Where a folder goes: under the given parent, or at the top of the personal folders, which may be a
	 * namespace inside another folder of the server (RFC 2342). The NAMESPACE answer of the server decides the
	 * prefix; without it the prefix is guessed from the paths of the system folders, as the settings do.
	 *
	 * @param MailboxDirectory[] $tree
	 * @return array{parent: ?MailboxDirectory, namespaceDir: ?MailboxDirectory, prefix: string}
	 */
	private function resolvePlace(Imap $client, array $tree, int $parentId, int $mailboxId): array
	{
		if ($parentId > 0)
		{
			return ['parent' => self::findById($tree, $parentId), 'namespaceDir' => null, 'prefix' => ''];
		}

		$namespace = $client->getNamespace($error);
		if ($namespace !== null)
		{
			NamespaceFolderView::rememberPrefix($mailboxId, (string)$namespace['prefix']);
		}
		$prefix = $namespace !== null ? (string)$namespace['prefix'] : self::guessNamespacePrefix($tree);

		$namespaceDir = null;
		if ($prefix !== '')
		{
			foreach ($tree as $dir)
			{
				if ($dir->getPath() . $dir->getDelimiter() === $prefix)
				{
					$namespaceDir = $dir;
					break;
				}
			}
		}

		return [
			'parent' => $namespaceDir,
			'namespaceDir' => $namespaceDir,
			'prefix' => $namespaceDir === null ? $prefix : '',
		];
	}

	/**
	 * @param MailboxDirectory[] $tree
	 */
	private static function guessNamespacePrefix(array $tree): string
	{
		$income = null;
		$systemPaths = [];
		foreach ($tree as $dir)
		{
			if ($dir->isIncome())
			{
				$income = $dir;
			}
			elseif ($dir->isOutcome() || $dir->isTrash() || $dir->isSpam())
			{
				$systemPaths[] = (string)$dir->getPath();
			}
		}

		if ($income === null || (string)$income->getDelimiter() === '')
		{
			return '';
		}

		$prefix = $income->getPath() . $income->getDelimiter();
		foreach ($systemPaths as $path)
		{
			if (str_starts_with($path, $prefix))
			{
				return $prefix;
			}
		}

		return '';
	}

	/**
	 * @return MailboxDirectory[]
	 */
	private function loadTree(int $mailboxId): array
	{
		MailboxDirectoryRepository::invalidateCache($mailboxId);

		return array_values(MailboxDirectoryRepository::fetchAll($mailboxId) ?? []);
	}

	/**
	 * @param MailboxDirectory[] $tree
	 */
	private static function findById(array $tree, int $dirId): ?MailboxDirectory
	{
		foreach ($tree as $dir)
		{
			if ((int)$dir->getId() === $dirId)
			{
				return $dir;
			}
		}

		return null;
	}

	/**
	 * @param MailboxDirectory[] $tree
	 */
	private static function findDelimiter(array $tree): string
	{
		foreach ($tree as $dir)
		{
			if ($dir->isIncome() && (string)$dir->getDelimiter() !== '')
			{
				return (string)$dir->getDelimiter();
			}
		}

		foreach ($tree as $dir)
		{
			if ((string)$dir->getDelimiter() !== '')
			{
				return (string)$dir->getDelimiter();
			}
		}

		return '';
	}

	/**
	 * FolderDto of the clients.
	 */
	private static function folderData(int $dirId): array
	{
		$row = MailboxDirectoryTable::getRow([
			'select' => ['ID', 'NAME', 'PATH', 'LEVEL', 'PARENT_ID'],
			'filter' => ['=ID' => $dirId],
		]) ?? [];

		return [
			'id' => $dirId,
			'dirId' => $dirId,
			'name' => (string)($row['NAME'] ?? ''),
			'path' => (string)($row['PATH'] ?? ''),
			'level' => (int)($row['LEVEL'] ?? 0),
			'parentId' => (int)($row['PARENT_ID'] ?? 0),
		];
	}

	private function serverError(string $command, string $path, ?array $refusal, mixed $error): Result
	{
		if ($refusal !== null)
		{
			return self::refuse(FolderErrorCode::ServerRefused, [
				'serverText' => (string)$refusal['text'],
				'serverCode' => $refusal['code'],
			]);
		}

		$this->logger?->warning('Folder command failed', [
			'command' => $command,
			'path' => $path,
			'error' => is_scalar($error) ? (string)$error : '',
		]);

		return self::refuse(FolderErrorCode::ServerUnavailable);
	}

	/**
	 * A failed subscription is repeated by the next synchronization of the tree.
	 */
	private function subscribe(Imap $client, int $mailboxId, string $path): void
	{
		if ($client->subscribe($path, $error))
		{
			$this->failedSubscriptions->unmark($mailboxId, $path);

			return;
		}

		// The folder stands; the subscription is repeated by the next synchronization of the tree
		$this->logger?->warning('Folder subscription failed', [
			'mailboxId' => $mailboxId,
			'path' => $path,
			'error' => is_scalar($error) ? (string)$error : '',
		]);
		$this->failedSubscriptions->mark($mailboxId, $path);
	}

	private static function markHasChildren(MailboxDirectory $dir): void
	{
		$flags = trim((string)$dir->getFlags());
		if (preg_match('/(^|\s)\\\\HasChildren(\s|$)/i', $flags))
		{
			return;
		}

		$flags = trim((string)preg_replace('/(^|\s)\\\\HasNoChildren(?=\s|$)/i', '', $flags));
		MailboxDirectoryTable::update((int)$dir->getId(), [
			'FLAGS' => trim($flags . ' ' . self::HAS_CHILDREN),
		]);
	}

	private static function refuse(FolderErrorCode $code, array $customData = []): Result
	{
		return (new Result())->addError($code->toError($customData));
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

	private static function buildTree(int $mailboxId): array
	{
		// The tree of the left menu is built for the current user, so a run without one has no tree
		if (!is_object($GLOBALS['USER'] ?? null))
		{
			return [];
		}

		return (new FolderTreeBuilder())->build($mailboxId, (int)$GLOBALS['USER']->getId());
	}
}
