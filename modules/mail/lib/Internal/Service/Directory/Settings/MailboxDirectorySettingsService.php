<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Directory\Settings;

use Bitrix\Mail\Helper\Dto\MailboxConnect\GeneralSettingsPatch;
use Bitrix\Mail\Helper\MailboxDirectoryHelper;
use Bitrix\Mail\Integration\MailService\MigrationStatusProvider;
use Bitrix\Mail\Internal\Entity\Directory\DirectoriesSettings;
use Bitrix\Mail\Internal\Entity\Directory\DirectoryItem;
use Bitrix\Mail\Internal\Service\Directory\ChildrenLoader;
use Bitrix\Mail\Internal\Service\Directory\SyncFlagsUpdater;
use Bitrix\Mail\Internal\Service\Directory\TypesAssigner;
use Bitrix\Mail\Internal\Service\Folder\FolderErrorCode;
use Bitrix\Mail\Internal\Service\Folder\FolderManagementPolicy;
use Bitrix\Mail\Internal\Service\Folder\NamespaceFolderView;
use Bitrix\Mail\Internal\Service\Mailbox\GeneralSettingsService;
use Bitrix\Mail\Internal\Service\Mailbox\SettingsWriteCoordinator;
use Bitrix\Mail\Internal\Service\SourceGeneration\GenerationScope;
use Bitrix\Mail\Internal\Service\SourceGeneration\MigrationActionGuard;
use Bitrix\Mail\Internals\Entity\MailboxDirectory as MailboxDirectoryEntity;
use Bitrix\Mail\MailboxDirectory;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

final readonly class MailboxDirectorySettingsService
{
	public const FOLDER_MAX_LEVEL = 5;
	public const FOLDER_MAX_NAME_LENGTH = 255;

	private const REFUSAL_REASONS = [
		FolderErrorCode::NotMail24->value => 'not_mail24',
		FolderErrorCode::AccessDenied->value => 'access_denied',
		FolderErrorCode::FeatureDisabled->value => 'feature_disabled',
		FolderErrorCode::MailboxBlocked->value => 'mailbox_blocked',
	];

	public function __construct(
		private SettingsReader $reader = new SettingsReader(),
		private ChildrenLoader $childrenLoader = new ChildrenLoader(),
		private SyncFlagsUpdater $syncUpdater = new SyncFlagsUpdater(),
		private TypesAssigner $typesAssigner = new TypesAssigner(),
		private FolderManagementPolicy $policy = new FolderManagementPolicy(),
		/** @var null|\Closure(int): NamespaceFolderView how the tree of the mailbox is shown, by the mailbox */
		private ?\Closure $namespaceView = null,
	)
	{
	}

	/**
	 * @param int|null $userId whose answer it is, the current user when not given
	 * @param bool $listServer false answers from the folders stored in the portal, with no connection to the
	 *                         mail server: the folder menu asks so on every page of the mail
	 * @return Result data on success: ['settings' => DirectoriesSettings]
	 */
	public function getSettings(int $mailboxId, ?int $userId = null, bool $listServer = true): Result
	{
		$access = $this->policy->check($mailboxId, $userId ?? (int)CurrentUser::get()->getId());

		$result = $this->reader->read($mailboxId, listServer: $listServer);
		if (!$result->isSuccess())
		{
			return $result;
		}

		/** @var DirectoriesSettings $settings */
		$settings = $result->getData()['settings'];
		$view = $this->namespaceView !== null
			? ($this->namespaceView)($mailboxId)
			: NamespaceFolderView::forMailbox($mailboxId);
		if ($view->isActive())
		{
			$settings = $settings->withItems($this->liftNamespace($settings->items, $view));
		}

		return $result->setData([
			'settings' => $this->addFolderManagement($settings, $mailboxId, $access),
		]);
	}

	/**
	 * @return Result data on success: ['items' => DirectoryItem[]]
	 */
	public function loadChildren(int $mailboxId, string $dirMd5): Result
	{
		return $this->childrenLoader->load($mailboxId, $dirMd5);
	}

	/**
	 * Saves the folder settings of the mailbox.
	 *
	 * @param array<int, array{dirMd5?: string, value?: int|string}> $dirs
	 * @param array<int, array{dirMd5?: string, type?: string}> $dirsTypes
	 */
	public function save(int $mailboxId, array $dirs, array $dirsTypes): Result
	{
		$result = new Result();

		if (empty($dirs) && empty($dirsTypes))
		{
			$result->addError(new Error('Error processing form', 'MAIL_CLIENT_FORM_ERROR'));

			return $result;
		}

		return (new SettingsWriteCoordinator())->execute(
			$mailboxId,
			function (array $state, array &$afterCommit) use ($mailboxId, $dirs, $dirsTypes): Result {
				$mailbox = $state['mailbox'];
				$access = (new GeneralSettingsService())->checkAccess($mailbox, GeneralSettingsPatch::fromArray([]));
				if (!$access->isSuccess())
				{
					return $access;
				}

				$operations = $state['operations'];
				$latest = $operations === [] ? null : $operations[array_key_last($operations)];
				if ((new MigrationStatusProvider())->fromRow($latest)?->visibility === 'active')
				{
					return (new Result())->addError(new Error(
						(string)Loc::getMessage('MAIL_MIGRATION_ACTION_UNAVAILABLE'),
						MigrationActionGuard::ERROR_ACTION_BLOCKED,
					));
				}

				$scope = GenerationScope::servingMailboxWithPointer(
					$mailboxId,
					(int)($state['sourceGenerationId'] ?? 0),
				);
				$syncResult = $this->syncUpdater->update($mailboxId, $dirs, $scope, activateSync: false);
				if (!$syncResult->isSuccess())
				{
					return $syncResult;
				}

				$typesResult = $this->typesAssigner->assign($mailboxId, $dirsTypes, $scope);
				if (!$typesResult->isSuccess())
				{
					return $typesResult;
				}

				$this->activateSyncWithinTransaction($mailbox);
				$afterCommit[] = static function () use ($mailboxId, $scope): void {
					MailboxDirectory::invalidateCache($mailboxId, $scope->getStampGenerationId());
					MailboxTable::cleanCachesByMailboxId($mailboxId);
					MailboxTable::cleanEntityCache();
				};

				return new Result();
			},
			withMigrationState: true,
		);
	}

	/**
	 * Whether the user may manage the folders of the mailbox and within which limits; with management
	 * available each folder also tells whether it is a system one.
	 */
	private function addFolderManagement(
		DirectoriesSettings $settings,
		int $mailboxId,
		Result $access,
	): DirectoriesSettings
	{
		$available = $access->isSuccess();
		$reason = $available ? null : (self::REFUSAL_REASONS[$access->getErrors()[0]->getCode()] ?? 'access_denied');

		$dirHelper = new MailboxDirectoryHelper($mailboxId);
		$dirs = [];
		foreach ($dirHelper->getDirs() as $dir)
		{
			$dirs[(int)$dir->getId()] = $dir;
		}
		$delimiter = $this->findDelimiter($dirHelper, $dirs);

		$folderManagement = [
			'available' => $available,
			'reason' => $reason,
			'delimiter' => $delimiter,
			'namespacePrefix' => $this->findNamespacePrefix($dirHelper, $delimiter),
			'maxLevel' => self::FOLDER_MAX_LEVEL,
			'maxNameLength' => self::FOLDER_MAX_NAME_LENGTH,
		];

		if (!$available)
		{
			return $settings->withFolderManagement($settings->items, $folderManagement);
		}

		return $settings->withFolderManagement($this->addItemManagement($settings->items, $dirs), $folderManagement);
	}

	/**
	 * The folders of the personal namespace kept inside the inbox stand next to it, on the levels the user sees.
	 *
	 * @param DirectoryItem[] $items
	 * @return DirectoryItem[]
	 */
	private function liftNamespace(array $items, NamespaceFolderView $view): array
	{
		$result = [];
		foreach ($items as $item)
		{
			if (!$view->isNamespaceDir($item->id))
			{
				$result[] = $item;

				continue;
			}

			$result[] = $item->withChildren([]);
			foreach ($item->children as $child)
			{
				$result[] = $this->shiftLevels($child, $view);
			}
		}

		return $result;
	}

	private function shiftLevels(DirectoryItem $item, NamespaceFolderView $view): DirectoryItem
	{
		return $item->withChildren(
			array_map(fn (DirectoryItem $child): DirectoryItem => $this->shiftLevels($child, $view), $item->children),
			$item->level - $view->levelShift($item->path),
		);
	}

	/**
	 * @param DirectoryItem[] $items
	 * @param array<int, MailboxDirectoryEntity> $dirs
	 * @return DirectoryItem[]
	 */
	private function addItemManagement(array $items, array $dirs): array
	{
		return array_map(
			fn (DirectoryItem $item): DirectoryItem => $item->withManagement(
				$this->addItemManagement($item->children, $dirs),
				[
					'isSystem' => isset($dirs[$item->id]) && !$this->policy->checkDir($dirs[$item->id])->isSuccess(),
				],
			),
			$items,
		);
	}

	/**
	 * @param array<int, MailboxDirectoryEntity> $dirs
	 */
	private function findDelimiter(MailboxDirectoryHelper $dirHelper, array $dirs): string
	{
		$income = $dirHelper->getIncome();
		if ($income instanceof MailboxDirectoryEntity && (string)$income->getDelimiter() !== '')
		{
			return (string)$income->getDelimiter();
		}

		foreach ($dirs as $dir)
		{
			if ((string)$dir->getDelimiter() !== '')
			{
				return (string)$dir->getDelimiter();
			}
		}

		return '';
	}

	/**
	 * A server that keeps the personal folders inside the inbox names them all with its path in front; the
	 * system folders show which way this server goes.
	 */
	private function findNamespacePrefix(MailboxDirectoryHelper $dirHelper, string $delimiter): string
	{
		$incomePath = (string)$dirHelper->getIncomePath();
		if ($incomePath === '' || $delimiter === '')
		{
			return '';
		}

		$prefix = $incomePath . $delimiter;
		foreach ([$dirHelper->getOutcomePath(), $dirHelper->getTrashPath(), $dirHelper->getSpamPath()] as $path)
		{
			if ($path !== null && str_starts_with((string)$path, $prefix))
			{
				return $prefix;
			}
		}

		return '';
	}

	private function activateSyncWithinTransaction(array $mailbox): void
	{
		$options = $mailbox['OPTIONS'];
		if (!isset($options['activateSync']) || $options['activateSync'] === true)
		{
			return;
		}

		$options['activateSync'] = true;
		$connection = Application::getConnection();
		[$update, $binds] = $connection->getSqlHelper()->prepareUpdate(MailboxTable::getTableName(), [
			'SYNC_LOCK' => 0,
			'OPTIONS' => serialize($options),
		]);
		$connection->queryExecute(sprintf(
			'UPDATE %s SET %s WHERE ID = %u',
			MailboxTable::getTableName(),
			$update,
			(int)$mailbox['ID'],
		), $binds);
	}
}
