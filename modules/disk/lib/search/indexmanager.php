<?php

namespace Bitrix\Disk\Search;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Disk\Internals\Index\ObjectExtendedIndexTable;
use Bitrix\Disk\Internals\Index\ObjectHeadIndexTable;
use Bitrix\Disk\Internals\ObjectSaveIndexTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Sync\Journal\ChangeType;
use Bitrix\Disk\Internal\Service\Sync\Journal\JournalWriter;
use Bitrix\Disk\ProxyType\Group;
use Bitrix\Disk\Search\Reindex\HeadIndex;
use Bitrix\Disk\Search\Messenger\IndexBoardMessage;
use Bitrix\Disk\Storage;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Application;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\MysqlCommonConnection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Messenger\Internals\Exception\Broker\SendFailedException;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use CSearch;

final class IndexManager
{
	private const BOARD_RENAME_SAVEPOINT = 'DISK_BOARD_RENAME_INDEX';

	/** @var  ErrorCollection */
	protected $errorCollection;
	/** @var ContentManager */
	protected $contentManager;
	protected $useSearchModule = true;
	protected $allowUseExtendedFullText = true;
	private JournalWriter $journalWriter;
	/** @var array<int, string> Heads of the committed names of boards locked for their rename, by object id. */
	private array $boardHeadsBeforeRename = [];
	/** @var array<int, true> Boards whose extended index got the new head in the transaction of their rename. */
	private array $boardHeadsChangedInRename = [];

	/**
	 * Constructor IndexManager.
	 */
	public function __construct(?JournalWriter $journalWriter = null)
	{
		$this->errorCollection = new ErrorCollection;
		$this->contentManager = new ContentManager;
		$this->journalWriter = $journalWriter ?? new JournalWriter();

		$this->initDefaultConfiguration();
	}

	public function initDefaultConfiguration()
	{
		$this->allowUseExtendedFullText = Configuration::allowUseExtendedFullText();
	}

	/**
	 * Disables using search module.
	 * @return $this
	 */
	public function disableUsingSearchModule()
	{
		$this->useSearchModule = false;

		return $this;
	}

	public function disableUsingExtendedFullText()
	{
		$this->allowUseExtendedFullText = false;

		return $this;
	}

	protected function saveExtendedFullTextByContent(BaseObject $object, $content = null)
	{
		$textBuilder = $this->getTextBuilder($object);

		if ($object instanceof Folder)
		{
			ObjectExtendedIndexTable::upsert(
				$object->getId(),
				$textBuilder->getSearchValue(),
				ObjectExtendedIndexTable::STATUS_EXTENDED
			);

			return;
		}

		$status = $content ? ObjectExtendedIndexTable::STATUS_EXTENDED : ObjectExtendedIndexTable::STATUS_SHORT;
		if ($status === ObjectExtendedIndexTable::STATUS_EXTENDED)
		{
			//try to update by short version of search index
			ObjectExtendedIndexTable::upsert(
				$object->getId(),
				$textBuilder->getSearchValue(),
				ObjectExtendedIndexTable::STATUS_EXTENDED
			);
		}

		if (is_callable($content))
		{
			$content = $content();
		}

		ObjectExtendedIndexTable::upsert(
			$object->getId(),
			$textBuilder->addText($content)->getSearchValue(),
			$status
		);
	}

	protected function getTextBuilder(BaseObject $object)
	{
		return FullTextBuilder::create()
			->addText($object->getName())
			->addUser($object->getCreatedBy())
		;
	}

	/**
	 * @param BaseObject $object
	 * @deprecated
	 */
	protected function saveOldFullText(BaseObject $object)
	{
		$textBuilder = $this->getTextBuilder($object);
		if (!ModuleManager::isModuleInstalled('bitrix24') && ($object instanceof File))
		{
			$content = $this->getFileContent($object);
			$maxIndexSize = Configuration::getMaxIndexSize();
			if ($maxIndexSize > 0)
			{
				$content = mb_strcut($content, 0, (int)$maxIndexSize, 'UTF-8');
			}

			$textBuilder->addText($content);
		}

		try
		{
			ObjectSaveIndexTable::update($object->getId(), array(
				'SEARCH_INDEX' => $textBuilder->getSearchValue(),
			));
		}
		catch (SqlQueryException $exception)
		{
			if (!$this->isDroppedLegacyColumnFailure($exception))
			{
				throw $exception;
			}
		}
	}

	/**
	 * The head index migration may drop the legacy column after the caller has found it in the cached metadata.
	 */
	private function isDroppedLegacyColumnFailure(SqlQueryException $exception): bool
	{
		$connection = Application::getConnection();
		if (!($connection instanceof MysqlCommonConnection))
		{
			return false;
		}

		$tableName = ObjectTable::getTableName();
		$helper = $connection->getSqlHelper();
		$legacyWrite = 'UPDATE ' . $helper->quote($tableName) . ' SET ' . $helper->quote('SEARCH_INDEX') . ' = ';
		$databaseMessage = (string)$exception->getDatabaseMessage();
		if (
			!str_starts_with((string)$exception->getQuery(), $legacyWrite)
			|| !str_starts_with($databaseMessage, '(1054) ')
			|| !str_contains($databaseMessage, "'SEARCH_INDEX'")
		)
		{
			return false;
		}

		$connection->clearCaches($tableName);

		return $connection->getTableField($tableName, 'SEARCH_INDEX') === null;
	}

	protected function saveFullTextByHead(BaseObject $object)
	{
		ObjectHeadIndexTable::upsert(
			$object->getId(),
			$this->getTextBuilder($object)->getSearchValue()
		);
	}

	public function publishFileToHeadIndex(File $file): HeadIndexOperationResult
	{
		if (!Configuration::allowIndexFiles())
		{
			return $this->getSkippedHeadIndexOperationResult();
		}

		$result = ObjectHeadIndexTable::publishIfChanged(
			$file->getId(),
			$this->getTextBuilder($file)->getSearchValue(),
		);

		return HeadIndexOperationResult::fromPersistenceResult($result);
	}

	public function updateFileHeadIndexIfExists(File $file): HeadIndexOperationResult
	{
		if (!Configuration::allowIndexFiles())
		{
			return $this->getSkippedHeadIndexOperationResult();
		}

		$result = ObjectHeadIndexTable::updateIfExistsAndChanged(
			$file->getId(),
			$this->getTextBuilder($file)->getSearchValue(),
		);

		return HeadIndexOperationResult::fromPersistenceResult($result);
	}

	private function getSkippedHeadIndexOperationResult(): HeadIndexOperationResult
	{
		$result = new Result();
		$result->setData(['outcome' => HeadIndexOperationResult::OUTCOME_SKIPPED]);

		return HeadIndexOperationResult::fromPersistenceResult($result);
	}

	/**
	 * Runs index by file.
	 *
	 * @param File $file Target file.
	 * @param array $additionalData
	 *
	 * @return void
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\LoaderException
	 * @throws \Exception
	 */
	public function indexFile(File $file, array $additionalData = array())
	{
		if (!$this->allowIndex($file))
		{
			return;
		}

		$this->saveFullTextByHead($file);
		$this->updateFileContent($file);
		$this->indexFileByModuleSearch($file);
	}

	/**
	 * @param File $file
	 * @deprecated
	 */
	public function indexFileByModuleSearch(File $file)
	{
		if (!$this->useSearchModule)
		{
			return;
		}

		if (!Loader::includeModule('search'))
		{
			return;
		}

		$this->saveFileToModuleSearch(
			$file,
			strip_tags($file->getCreateUser()->getFormattedName()) . "\r\n" . $this->getFileContent($file),
		);
	}

	private function saveFileToModuleSearch(File $file, string $body): void
	{
		$storage = $file->getStorage();
		$searchData = array(
			'LAST_MODIFIED' => $file->getUpdateTime()?: $file->getCreateTime(),
			'TITLE' => $file->getName(),
			'PARAM1' => $file->getStorageId(),
			'PARAM2' => $file->getParentId(),
			'SITE_ID' => self::resolveSiteId($storage),
			'URL' => $this->getDetailUrl($file),
			'PERMISSIONS' => $this->getSimpleRights($file),
			//CSearch::killTags
			'BODY' => $body,
		);
		if ($storage->getProxyType() instanceof Group)
		{
			$searchData['PARAMS'] = array(
				'socnet_group' => $storage->getEntityId(),
				'entity' => 'socnet_group',
			);
		}

		$maxIndexSize = Configuration::getMaxIndexSize();
		if ($maxIndexSize > 0)
		{
			$searchData['BODY'] = mb_strcut($searchData['BODY'], 0, (int)$maxIndexSize, 'UTF-8');
		}


		CSearch::index(Driver::INTERNAL_MODULE_ID, $this->getItemId($file), $searchData, true);
	}

	private function allowIndex(BaseObject $object)
	{
		//here we place configuration by Module (Options). Example, we can deactivate index for big files in Disk.
		if (!Configuration::allowIndexFiles())
		{
			return false;
		}

		$storage = $object->getStorage();
		if (!$storage)
		{
			return false;
		}

		$moduleId = $storage->getModuleId();
		if ($moduleId !== Driver::INTERNAL_MODULE_ID && !Loader::includeModule($moduleId))
		{
			return false;
		}

		if (!$storage->getProxyType()->canIndexBySearch())
		{
			return false;
		}

		return true;
	}

	public function updateFileContent(File $file)
	{
		$canIndex = $this->allowIndex($file);
		$isBoard = (int)$file->getTypeFile() === TypeFile::BOARD;
		if (!$isBoard && (!$canIndex || !$this->allowUseExtendedFullText))
		{
			ObjectExtendedIndexTable::invalidateContentIfExists(
				(int)$file->getId(),
				$this->getTextBuilder($file)->getSearchValue(),
			);
		}
		if (!$canIndex)
		{
			return;
		}

		$connection = Application::getConnection();
		if (!HeadIndex::isReady() && $connection->getTableField(ObjectTable::getTableName(), 'SEARCH_INDEX'))
		{
			$this->saveOldFullText($file);
		}

		if ($this->allowUseExtendedFullText && !$isBoard)
		{
			$this->saveExtendedFullTextByContent($file);
		}
	}

	public function scheduleBoardIndex(File $file, int $globalContentVersion): void
	{
		if (
			!$this->allowIndex($file)
			|| !Configuration::isBoardIndexEnabled()
			|| !Configuration::allowUseExtendedFullText()
			|| (int)$file->getTypeFile() !== TypeFile::BOARD
		)
		{
			return;
		}

		try
		{
			ObjectExtendedIndexTable::markBoardWaiting(
				(int)$file->getId(),
				$this->getTextBuilder($file)->getSearchValue(),
			);
		}
		catch (\Throwable $exception)
		{
			$this->logBoardIndexFailure('waiting', $file, $globalContentVersion, $exception);

			return;
		}

		try
		{
			(new IndexBoardMessage((int)$file->getId(), $globalContentVersion))->schedule();
		}
		catch (ConfigurationException|SendFailedException $exception)
		{
			$this->logBoardIndexFailure('schedule', $file, $globalContentVersion, $exception);
		}
	}

	/**
	 * @param list<string> $fragments
	 */
	public function publishBoardIndex(int $objectId, int $expectedVersion, array $fragments): bool
	{
		if (!Configuration::isBoardIndexEnabled())
		{
			return false;
		}

		$truncation = null;
		$publishedObject = null;
		$published = $this->runBoardIndexTransition(
			function () use ($objectId, $expectedVersion, $fragments, &$truncation, &$publishedObject): bool {
				return $this->publishCurrentBoardIndex(
					$objectId,
					$expectedVersion,
					$fragments,
					$truncation,
					$publishedObject,
				);
			},
		);
		if ($publishedObject !== null)
		{
			$this->journalWriter->publishObjectChange($publishedObject, ChangeType::IndexUpdated);
		}
		if ($published && $truncation !== null)
		{
			ServiceLocator::getInstance()->get('disk.boardIndexingLogger')->warning(
				'Board index truncated: objectId={objectId}, version={version}, '
				. 'originalBytes={originalBytes}, indexedBytes={indexedBytes}, limitBytes={limitBytes}',
				[
					'objectId' => $objectId,
					'version' => $expectedVersion,
					...$truncation,
				],
			);
		}

		return $published;
	}

	public function markBoardIndexFailed(int $objectId, int $expectedVersion): bool
	{
		return $this->runBoardIndexTransition(
			fn(): bool => $this->markCurrentBoardIndexFailed($objectId, $expectedVersion),
		);
	}

	private function runBoardIndexTransition(callable $transition): bool
	{
		$connection = Application::getConnection();
		$pool = Application::getInstance()->getConnectionPool();
		$wasMasterOnly = $pool->isMasterOnly();
		$pool->useMasterOnly(true);
		try
		{
			$connection->startTransaction();
			try
			{
				$result = $transition();
				$connection->commitTransaction();

				return $result;
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				throw $exception;
			}
		}
		finally
		{
			$pool->useMasterOnly($wasMasterOnly);
		}
	}

	/**
	 * @param list<string> $fragments
	 */
	private function publishCurrentBoardIndex(
		int $objectId,
		int $expectedVersion,
		array $fragments,
		?array &$truncation,
		?File &$publishedObject,
	): bool
	{
		$connection = Application::getConnection();
		$object = $connection->query((new SqlExpression(
			'SELECT ID, NAME, CREATED_BY, TYPE, TYPE_FILE, REAL_OBJECT_ID, DELETED_TYPE, GLOBAL_CONTENT_VERSION'
			. ' FROM ?# WHERE ID = ?i FOR UPDATE',
			ObjectTable::getTableName(),
			$objectId,
		))->compile())->fetch();
		$index = $connection->query((new SqlExpression(
			'SELECT STATUS FROM ?# WHERE OBJECT_ID = ?i FOR UPDATE',
			ObjectExtendedIndexTable::getTableName(),
			$objectId,
		))->compile())->fetch();

		if (
			!$object
			|| !$index
			|| (int)$object['TYPE'] !== ObjectTable::TYPE_FILE
			|| (int)$object['TYPE_FILE'] !== TypeFile::BOARD
			|| ((int)$object['REAL_OBJECT_ID'] !== 0 && (int)$object['REAL_OBJECT_ID'] !== $objectId)
			|| (int)$object['DELETED_TYPE'] !== ObjectTable::DELETED_TYPE_NONE
			|| !Configuration::allowUseExtendedFullText()
			|| (int)$object['GLOBAL_CONTENT_VERSION'] !== $expectedVersion
			|| (int)$index['STATUS'] !== ObjectExtendedIndexTable::STATUS_BOARD_WAITING
		)
		{
			return false;
		}

		$textBuilder = $this->getTextBuilder(File::buildFromArray($object));
		foreach ($fragments as $fragment)
		{
			$textBuilder->addText($fragment);
		}
		ObjectExtendedIndexTable::publishBoardIndex($objectId, $textBuilder->getSearchValue(), $truncation);
		$publishedObject = File::buildFromArray($object);

		return true;
	}

	private function markCurrentBoardIndexFailed(int $objectId, int $expectedVersion): bool
	{
		$connection = Application::getConnection();
		$object = $connection->query((new SqlExpression(
			'SELECT ID, GLOBAL_CONTENT_VERSION FROM ?# WHERE ID = ?i FOR UPDATE',
			ObjectTable::getTableName(),
			$objectId,
		))->compile())->fetch();
		$index = $connection->query((new SqlExpression(
			'SELECT STATUS FROM ?# WHERE OBJECT_ID = ?i FOR UPDATE',
			ObjectExtendedIndexTable::getTableName(),
			$objectId,
		))->compile())->fetch();

		if (
			!$object
			|| !$index
			|| (int)$object['GLOBAL_CONTENT_VERSION'] !== $expectedVersion
			|| (int)$index['STATUS'] !== ObjectExtendedIndexTable::STATUS_BOARD_WAITING
		)
		{
			return false;
		}

		ObjectExtendedIndexTable::markBoardIndexFailed($objectId);

		return true;
	}

	private function logBoardIndexFailure(
		string $stage,
		File $file,
		int $globalContentVersion,
		\Throwable $exception,
	): void
	{
		ServiceLocator::getInstance()->get('disk.boardIndexingLogger')->error(
			'Board indexing failed: stage={stage}, objectId={objectId}, '
			. 'globalContentVersion={globalContentVersion}, queueId={queueId}, exception={exception}',
			[
				'stage' => $stage,
				'objectId' => (int)$file->getId(),
				'globalContentVersion' => $globalContentVersion,
				'queueId' => 'index_board',
				'exception' => $exception::class,
			],
		);
	}

	public function indexFolderWithExtendedIndex(Folder $folder)
	{
		if (!$this->allowIndex($folder) || !$this->allowUseExtendedFullText)
		{
			return;
		}

		$this->saveExtendedFullTextByContent($folder);
	}

	public function indexFileWithExtendedIndex(File $file)
	{
		if (
			(int)$file->getTypeFile() === TypeFile::BOARD
			|| !$this->allowIndex($file)
			|| !$this->allowUseExtendedFullText
		)
		{
			return;
		}

		$this->saveExtendedFullTextByContent($file, function() use ($file) {
			return $this->getFileContent($file);
		});
	}

	/**
	 * Runs index by folder.
	 * @param Folder $folder Target folder.
	 * @throws \Bitrix\Main\LoaderException
	 * @return void
	 */
	public function indexFolder(Folder $folder)
	{
		if (!$this->allowIndex($folder))
		{
			return;
		}

		$connection = Application::getConnection();
		if (!HeadIndex::isReady() && $connection->getTableField(ObjectTable::getTableName(), 'SEARCH_INDEX'))
		{
			$this->saveOldFullText($folder);
		}

		$this->saveFullTextByHead($folder);
		if ($this->allowUseExtendedFullText)
		{
			$this->saveExtendedFullTextByContent($folder);
		}
		$this->indexFolderByModuleSearch($folder);
	}

	/**
	 * @param Folder $folder
	 * @deprecated
	 */
	public function indexFolderByModuleSearch(Folder $folder)
	{
		if (!$this->useSearchModule)
		{
			return;
		}

		if (!Loader::includeModule('search'))
		{
			return;
		}

		$storage = $folder->getStorage();
		$searchData = array(
			'LAST_MODIFIED' => $folder->getUpdateTime()?: $folder->getCreateTime(),
			'TITLE' => $folder->getName(),
			'PARAM1' => $folder->getStorageId(),
			'PARAM2' => $folder->getParentId(),
			'SITE_ID' => self::resolveSiteId($storage),
			'URL' => $this->getDetailUrl($folder),
			'PERMISSIONS' => $this->getSimpleRights($folder),
			//CSearch::killTags
			'BODY' => $this->getTextBuilder($folder)->getSearchValue(),
		);
		if ($storage->getProxyType() instanceof Group)
		{
			$searchData['PARAMS'] = array(
				'socnet_group' => $storage->getEntityId(),
				'entity' => 'socnet_group',
			);
		}


		CSearch::index(Driver::INTERNAL_MODULE_ID, $this->getItemId($folder), $searchData, true);
	}

	/**
	 * Changes index after rename.
	 * @param BaseObject $object Target file or folder.
	 * @param string|null $oldName Name of the object before the rename.
	 * @throws \Bitrix\Main\LoaderException
	 * @return void
	 */
	public function changeName(BaseObject $object, ?string $oldName = null)
	{
		if ($object instanceof Folder)
		{
			$this->indexFolder($object);
		}
		elseif ($object instanceof File)
		{
			$this->changeFileName($object, $oldName);
		}
	}

	/**
	 * Replaces the name in the stored indexes of the file. The content is read again when the stored indexes
	 * cannot be proved to hold the text of the current version, built with the old name and kept whole.
	 */
	private function changeFileName(File $file, ?string $oldName): void
	{
		if (!$this->allowIndex($file))
		{
			return;
		}

		$previousHead = $this->getStoredSearchIndex(ObjectHeadIndexTable::class, $file);
		$this->saveFullTextByHead($file);

		$connection = Application::getConnection();
		if (!HeadIndex::isReady() && $connection->getTableField(ObjectTable::getTableName(), 'SEARCH_INDEX'))
		{
			$this->saveOldFullText($file);
		}

		$currentContent = null;
		if ($this->allowUseExtendedFullText)
		{
			if ((int)$file->getTypeFile() === TypeFile::BOARD)
			{
				if (!isset($this->boardHeadsChangedInRename[(int)$file->getId()]))
				{
					$this->changeNameInBoardIndex($file, $previousHead);
				}
				unset($this->boardHeadsChangedInRename[(int)$file->getId()]);
			}
			else
			{
				$currentContent = $this->changeNameInExtendedIndex($file, $previousHead, $oldName);
			}
		}

		$this->changeNameInModuleSearch($file, $currentContent);
	}

	/**
	 * @return string|null The content of the file as the extended index held it before the rename, when it is the
	 * text of the current version and the name in the index is replaced; null when the file is queued for the index.
	 */
	private function changeNameInExtendedIndex(File $file, ?string $previousHead, ?string $oldName): ?string
	{
		$row = $this->getStoredExtendedIndex($file);
		$content = $row === null ? null : $this->getReusableExtendedContent($file, $row, $previousHead, $oldName);
		if ($content === null)
		{
			// The stored index cannot be reused: queue the file for the extended index again.
			$this->saveExtendedFullTextByContent($file);

			return null;
		}

		$previousName = self::getNameSearchValue((string)$oldName);
		$searchIndex = trim(
			$this->getTextBuilder($file)->getSearchValue()
			. ' ' . self::getNameSearchValue($file->getName())
			. substr($content, strlen($previousName))
		);
		$replaced = ObjectExtendedIndexTable::replaceIfUnchanged(
			(int)$file->getId(),
			$row,
			['SEARCH_INDEX' => $searchIndex, 'UPDATE_TIME' => new DateTime()],
		);
		if ($replaced === false)
		{
			// The index was changed in between, for example by a new version or by the stepper.
			$this->saveExtendedFullTextByContent($file);
		}

		return $replaced ? $content : null;
	}

	/**
	 * The content of a file is reused only when it is extracted for the current version (a new version turns the
	 * index to the short status), is not cut by the size limit, starts with the old name line and was extracted
	 * by the rules of the same extension.
	 *
	 * @param array{SEARCH_INDEX: string, STATUS: int|string} $row
	 */
	private function getReusableExtendedContent(
		File $file,
		array $row,
		?string $previousHead,
		?string $oldName,
	): ?string
	{
		$index = (string)$row['SEARCH_INDEX'];
		if (
			(int)$row['STATUS'] !== ObjectExtendedIndexTable::STATUS_EXTENDED
			|| self::mayBeCut($index, (int)ObjectExtendedIndexTable::getMaxIndexSize())
			|| $previousHead === null
			|| !self::startsWithLine($index, $previousHead, ' ')
			|| $oldName === null
			|| mb_strtolower(getFileExtension($oldName)) !== mb_strtolower(getFileExtension($file->getName()))
		)
		{
			return null;
		}

		$content = ltrim(substr($index, strlen($previousHead)));
		// The content of a file starts with its name line, @see ContentManager::getFileContent().
		$previousName = self::getNameSearchValue($oldName);
		if ($previousName === '' || !self::startsWithLine($content, $previousName, "\r\n"))
		{
			return null;
		}

		return $content;
	}

	/**
	 * Locks the row of a board in the transaction of its rename, before the new name is written, and keeps the head
	 * of the name stored in it: a concurrent rename may have changed the name the caller has loaded.
	 *
	 * The publication of a board index takes the row of the object FOR UPDATE too, so till the commit of the rename
	 * the extended index stays built with that name: a publication has either finished before or starts after the
	 * commit and takes the new name. The text of the index alone cannot tell two heads apart when one of them is the
	 * start of the other.
	 *
	 * @internal Called by BaseObject::rename(), @see changeBoardHeadInRename().
	 */
	public function lockBoardBeforeRename(File $file): void
	{
		$objectId = (int)$file->getId();
		unset($this->boardHeadsBeforeRename[$objectId], $this->boardHeadsChangedInRename[$objectId]);
		if (!$this->isBoardIndexedOnRename($file))
		{
			return;
		}

		$this->runInSavepoint(function (Connection $connection) use ($objectId): void {
			$object = $connection->query((new SqlExpression(
				'SELECT ID, NAME, CREATED_BY, TYPE, TYPE_FILE FROM ?# WHERE ID = ?i FOR UPDATE',
				ObjectTable::getTableName(),
				$objectId,
			))->compile())->fetch();
			if ($object)
			{
				$this->boardHeadsBeforeRename[$objectId] = $this->getTextBuilder(File::buildFromArray($object))
					->getSearchValue()
				;
			}
		});
	}

	/**
	 * Replaces the head of the extended index of a board in the transaction of its rename, once the new name is
	 * written. A failed write is rolled back to its savepoint and does not cancel the rename, the index is then
	 * changed after the commit.
	 *
	 * @internal Called by BaseObject::rename(), @see lockBoardBeforeRename().
	 */
	public function changeBoardHeadInRename(File $file): void
	{
		$objectId = (int)$file->getId();
		$previousHead = $this->boardHeadsBeforeRename[$objectId] ?? null;
		unset($this->boardHeadsBeforeRename[$objectId]);
		if ($previousHead === null || !$this->isBoardIndexedOnRename($file))
		{
			return;
		}

		$changed = $this->runInSavepoint(function (Connection $connection) use ($file, $objectId, $previousHead): void {
			$row = $connection->query((new SqlExpression(
				'SELECT SEARCH_INDEX FROM ?# WHERE OBJECT_ID = ?i FOR UPDATE',
				ObjectExtendedIndexTable::getTableName(),
				$objectId,
			))->compile())->fetch();
			$searchIndex = $row
				? $this->getBoardIndexWithNewHead($file, (string)$row['SEARCH_INDEX'], $previousHead)
				: null
			;
			if ($searchIndex !== null)
			{
				ObjectExtendedIndexTable::replaceLockedSearchIndex($objectId, $searchIndex);
			}
		});
		if ($changed)
		{
			$this->boardHeadsChangedInRename[$objectId] = true;
		}
	}

	private function isBoardIndexedOnRename(File $file): bool
	{
		return (int)$file->getTypeFile() === TypeFile::BOARD
			&& $this->allowUseExtendedFullText
			&& $this->allowIndex($file)
		;
	}

	/**
	 * Every failed statement is rolled back to the savepoint: on PostgreSQL it leaves the transaction aborted till
	 * then, and the outer transaction could not save the rename. The savepoint is set explicitly, since a nested
	 * rollback of the connection throws on MySQL after it rolls back.
	 *
	 * @param callable(Connection): void $write
	 */
	private function runInSavepoint(callable $write): bool
	{
		$connection = Application::getConnection();
		if (!AuditTransaction::isActive($connection))
		{
			// Out of the transaction of a rename the index is changed after it, @see changeNameInBoardIndex().
			return false;
		}

		$connection->queryExecute('SAVEPOINT ' . self::BOARD_RENAME_SAVEPOINT);
		try
		{
			$write($connection);
		}
		catch (SqlQueryException)
		{
			$connection->queryExecute('ROLLBACK TO SAVEPOINT ' . self::BOARD_RENAME_SAVEPOINT);

			return false;
		}
		$connection->queryExecute('RELEASE SAVEPOINT ' . self::BOARD_RENAME_SAVEPOINT);

		return true;
	}

	/**
	 * The extended index of a board holds the head and the text of its elements, which is published by the board
	 * indexing: only the head is replaced. Out of the transaction of a rename, @see changeBoardHeadInRename().
	 */
	private function changeNameInBoardIndex(File $file, ?string $previousHead): void
	{
		$row = $this->getStoredExtendedIndex($file);
		if ($row === null)
		{
			return;
		}

		$index = (string)$row['SEARCH_INDEX'];
		$head = $this->getTextBuilder($file)->getSearchValue();
		if (
			$previousHead !== null
			&& $head !== $previousHead
			&& self::startsWithLine($index, $previousHead, ' ')
			&& self::startsWithLine($index, $head, ' ')
			&& Configuration::isBoardIndexEnabled()
		)
		{
			// After the rename a publication may have put the new name already, and one head is a prefix of the other:
			// the text cannot tell which one it was built with, so the board keeps it till it is indexed again.
			$this->scheduleBoardIndex($file, (int)$file->getGlobalContentVersion());

			return;
		}

		$searchIndex = $this->getBoardIndexWithNewHead($file, $index, $previousHead);
		if ($searchIndex !== null)
		{
			// The recovery of board indexes counts the waiting time from UPDATE_TIME, so boards keep it.
			ObjectExtendedIndexTable::replaceIfUnchanged((int)$file->getId(), $row, ['SEARCH_INDEX' => $searchIndex]);
		}
	}

	/**
	 * @return string|null The index with the new head, null when it holds the new head already.
	 */
	private function getBoardIndexWithNewHead(File $file, string $index, ?string $previousHead): ?string
	{
		$head = $this->getTextBuilder($file)->getSearchValue();
		if ($previousHead !== null && self::startsWithLine($index, $previousHead, ' '))
		{
			$index = ltrim(substr($index, strlen($previousHead)));
		}
		elseif (self::startsWithLine($index, $head, ' '))
		{
			return null;
		}

		return trim($head . ' ' . $index);
	}

	/**
	 * @return array{SEARCH_INDEX: string, STATUS: int|string}|null
	 */
	private function getStoredExtendedIndex(File $file): ?array
	{
		try
		{
			$row = ObjectExtendedIndexTable::query()
				->setSelect(['SEARCH_INDEX', 'STATUS'])
				->where('OBJECT_ID', $file->getId())
				->fetch()
			;
		}
		catch (SqlQueryException)
		{
			return null;
		}

		return $row ?: null;
	}

	/**
	 * @param class-string<ObjectHeadIndexTable> $table
	 */
	private function getStoredSearchIndex(string $table, File $file): ?string
	{
		try
		{
			$row = $table::query()
				->setSelect(['SEARCH_INDEX'])
				->where('OBJECT_ID', $file->getId())
				->fetch()
			;
		}
		catch (SqlQueryException)
		{
			return null;
		}

		return $row ? (string)$row['SEARCH_INDEX'] : null;
	}

	private static function getNameSearchValue(string $name): string
	{
		return FullTextBuilder::create()->addText(strip_tags($name))->getSearchValue();
	}

	/**
	 * A value cut by mb_strcut() at the limit is shorter than the limit by less than one UTF-8 character.
	 */
	private static function mayBeCut(string $value, int $limit): bool
	{
		return $limit > 0 && strlen($value) > $limit - 4;
	}

	/**
	 * Stored indexes are trimmed, so a value may end right after the line.
	 */
	private static function startsWithLine(string $value, string $line, string $separator): bool
	{
		return $value === $line || str_starts_with($value, $line . $separator);
	}

	/**
	 * @param string|null $currentContent The content of the current version from the extended index, @see
	 * changeNameInExtendedIndex(). The body of the module search is not updated by a new version, so it is reused
	 * only when it holds the same text.
	 */
	private function changeNameInModuleSearch(File $file, ?string $currentContent): void
	{
		if (!$this->useSearchModule || !Loader::includeModule('search'))
		{
			return;
		}

		$stored = $currentContent === null ? null : $this->getStoredTitleAndBody($file);
		if ($stored === null)
		{
			$this->indexFileByModuleSearch($file);

			return;
		}

		$creatorName = strip_tags($file->getCreateUser()->getFormattedName());
		$creatorLine = $creatorName . "\r\n";
		$previousPrefix = $creatorLine . strip_tags($stored['TITLE']);
		if (
			self::mayBeCut($stored['BODY'], (int)Configuration::getMaxIndexSize())
			|| !self::startsWithLine($stored['BODY'], $previousPrefix, "\r\n")
			|| trim(str_rot13(substr($stored['BODY'], strlen($creatorLine)))) !== $currentContent
		)
		{
			$this->indexFileByModuleSearch($file);

			return;
		}

		$body = $creatorLine . strip_tags($file->getName()) . substr($stored['BODY'], strlen($previousPrefix));
		$this->saveFileToModuleSearch($file, $body);
	}

	/**
	 * @return array{TITLE: string, BODY: string}|null
	 */
	private function getStoredTitleAndBody(File $file): ?array
	{
		// Search tables may live on a separate cluster node, so use the same connection as CSearch.
		$connection = \CDatabase::GetModuleConnection('search');
		$row = $connection->Query(
			"SELECT TITLE, BODY FROM b_search_content WHERE MODULE_ID = '"
			. $connection->ForSql(Driver::INTERNAL_MODULE_ID) . "' AND ITEM_ID = '"
			. $connection->ForSql(self::getItemId($file)) . "'"
		)->Fetch();

		if (!$row)
		{
			return null;
		}

		return [
			'TITLE' => (string)$row['TITLE'],
			'BODY' => (string)$row['BODY'],
		];
	}

	/**
	 * Delete information from Search by concrete file or folder.
	 * @param BaseObject $object Target object.
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function dropIndex(BaseObject $object)
	{
		ObjectHeadIndexTable::delete($object->getId());
		ObjectExtendedIndexTable::delete($object->getId());

		$this->dropIndexByModuleSearch($object);
	}

	/**
	 * @param BaseObject $object
	 * @deprecated
	 */
	public function dropIndexByModuleSearch(BaseObject $object)
	{
		if (!Loader::includeModule('search'))
		{
			return;
		}

		CSearch::deleteIndex(Driver::INTERNAL_MODULE_ID, $this->getItemId($object));
	}

	/**
	 * Recalculate rights in Search if it needs.
	 * @param BaseObject $object Target object (can be folder or file).
	 * @throws \Bitrix\Main\LoaderException
	 * @return void
	 * @deprecated
	 */
	public function recalculateRights(BaseObject $object)
	{
		if (!$this->useSearchModule)
		{
			return;
		}

		if(!Loader::includeModule('search'))
		{
			return;
		}
		if($object instanceof File)
		{

			CSearch::changePermission(
				Driver::INTERNAL_MODULE_ID,
				$this->getSimpleRights($object),
				self::getItemId($object)
			);
		}
		elseif($object instanceof Folder)
		{
			$simpleRights = $this->getSimpleRights($object);

			CSearch::changePermission(
				Driver::INTERNAL_MODULE_ID,
				$simpleRights,
				false,
				$object->getStorageId(),
				$object->getId()
			);

			CSearch::changePermission(
				Driver::INTERNAL_MODULE_ID,
				$simpleRights,
				self::getItemId($object)
			);
		}
	}

	/**
	 * Event listener which return url for resource by fields.
	 * @param array $fields Fields from search module.
	 * @return string
	 * @deprecated
	 */
	public static function onSearchGetUrl($fields)
	{
		if(!is_array($fields))
		{
			return '';
		}
		if($fields["MODULE_ID"] !== "disk" || mb_substr($fields["URL"], 0, 1) !== "=")
		{
			return $fields["URL"];
		}

		parse_str(ltrim($fields["URL"], "="), $data);
		if(empty($data['ID']))
		{
			return '';
		}
		$object = BaseObject::loadById($data['ID']);
		if(!$object)
		{
			return '';
		}
		$pathFileDetail = self::getDetailUrl($object);
		\CSearch::update($fields['ID'], array('URL' => $pathFileDetail));

		return $pathFileDetail;
	}

	/**
	 * Returns stored index in module search.
	 * @param BaseObject $object File or Folder.
	 *
	 * @return null|array
	 * @deprecated
	 */
	public function getStoredIndex(BaseObject $object)
	{
		if(!Loader::includeModule('search'))
		{
			return null;
		}

		$itemId = self::getItemId($object);
		$index = \CSearch::getIndex(Driver::INTERNAL_MODULE_ID, $itemId);

		return $index?: null;
	}

	/**
	 * Returns bodies of files which were stored in module search.
	 * @param File[] $files Files.
	 *
	 * @return array<int, string> File id => stored body. Files without stored body are omitted.
	 */
	public function getStoredBodies(array $files): array
	{
		$fileIdsByItemId = [];
		foreach ($files as $file)
		{
			if ($file instanceof File)
			{
				$fileIdsByItemId[self::getItemId($file)] = (int)$file->getId();
			}
		}

		if (!$fileIdsByItemId || !Loader::includeModule('search'))
		{
			return [];
		}

		// Search tables may live on a separate cluster node, so use the same connection as CSearch.
		$connection = \CDatabase::GetModuleConnection('search');
		$moduleId = $connection->ForSql(Driver::INTERNAL_MODULE_ID);

		$bodies = [];
		foreach (array_chunk(array_keys($fileIdsByItemId), 500) as $itemIds)
		{
			$itemIdsSql = implode(', ', array_map(
				static fn(string $itemId): string => "'" . $connection->ForSql($itemId) . "'",
				$itemIds,
			));

			$result = $connection->Query(
				"SELECT ITEM_ID, BODY FROM b_search_content WHERE MODULE_ID = '{$moduleId}' AND ITEM_ID IN ({$itemIdsSql})"
			);
			while ($row = $result->Fetch())
			{
				if (!empty($row['BODY']) && isset($fileIdsByItemId[$row['ITEM_ID']]))
				{
					$bodies[$fileIdsByItemId[$row['ITEM_ID']]] = $row['BODY'];
				}
			}
		}

		return $bodies;
	}

	/**
	 * Search re-index handler.
	 * @param array  $nextStepData Array with data about step.
	 * @param null   $searchObject Search object.
	 * @param string $method Method.
	 * @return array|bool
	 * @deprecated
	 */
	public static function onSearchReindex($nextStepData = array(), $searchObject = null, $method = "")
	{
		$result = array();
		$filter = array(
			'!PARENT_ID' => null,
		);

		if(isset($nextStepData['MODULE']) && ($nextStepData['MODULE'] === 'disk') && !empty($nextStepData['ID']))
		{
			$filter['>ID'] = self::getObjectIdFromItemId($nextStepData['ID']);
		}
		else
		{
			$filter['>ID'] = 0;
		}

		static $self = null;
		if($self === null)
		{
			$self = Driver::getInstance()->getIndexManager();
		}

		$query = BaseObject::getList([
			'filter' => $filter,
			'order' => ['ID' => 'ASC'],
			'limit' => 1000,
		]);
		while($fileData = $query->fetch())
		{
			/** @var BaseObject $object */
			$object = BaseObject::buildFromArray($fileData);
			if(!$object->getStorage())
			{
				continue;
			}

			$searchData = array(
				'ID' => self::getItemId($object),
				'LAST_MODIFIED' => $object->getUpdateTime() ?: $object->getCreateTime(),
				'TITLE' => $object->getName(),
				'PARAM1' => $object->getStorageId(),
				'PARAM2' => $object->getParentId(),
				'SITE_ID' => self::resolveSiteId($object->getStorage()),
				'URL' => self::getDetailUrl($object),
				'PERMISSIONS' => $self->getSimpleRights($object),
				//CSearch::killTags
				'BODY' => $self->getObjectContent($object),
			);

			if($searchObject)
			{
				$indexResult = call_user_func(array($searchObject, $method), $searchData);
				if(!$indexResult)
				{
					return $searchData["ID"];
				}
			}
			else
			{
				$result[] = $searchData;
			}
		}

		if($searchObject)
		{
			return false;
		}

		return $result;
	}

	private static function resolveSiteId(Storage $storage)
	{
		$siteId = $storage->getSiteId();
		if($siteId)
		{
			return array($siteId => '');
		}

		if(!Loader::includeModule('socialnetwork'))
		{
			return array(
				self::getDefaultSiteId()?: SITE_ID => ''
			);
		}

		if($storage->getProxyType() instanceof ProxyType\User)
		{
			$user = \Bitrix\Main\UserTable::getList(
				array(
					'select' => array('ID', 'UF_DEPARTMENT'),
					'filter' => array('ID' => $storage->getEntityId())
				)
			)->fetch();

			//user is intranet user
			if(
				!empty($user["UF_DEPARTMENT"])
				&& is_array($user["UF_DEPARTMENT"])
				&& intval($user["UF_DEPARTMENT"][0]) > 0
			)
			{
				$site = \CSocNetLogComponent::getSiteByDepartmentId($user["UF_DEPARTMENT"]);

				return $site["LID"];
			}

			if(Loader::includeModule('extranet'))
			{
				return array(
					self::getExtranetSiteId() => '',
				);
			}

			return array(
				self::getDefaultSiteId()?: SITE_ID => ''
			);
		}
		elseif($storage->getProxyType() instanceof ProxyType\Group)
		{
			$query = \CSocNetGroup::getSite($storage->getEntityId());
			$sites = array();
			while($groupSite = $query->fetch())
			{
				$sites[$groupSite['LID']] = '';
			}

			return $sites;
		}

		return array(
			self::getDefaultSiteId()?: SITE_ID => ''
		);
	}

	private static function getExtranetSiteId()
	{
		static $extranetSiteId = null;

		if($extranetSiteId)
		{
			return $extranetSiteId;
		}

		if(!Loader::includeModule('extranet'))
		{
			return null;
		}

		return \CExtranet::getExtranetSiteID();
	}

	private static function getDefaultSiteId()
	{
		static $defaultSite = null;

		if($defaultSite)
		{
			return $defaultSite['LID'];
		}

		$sites = \CSite::GetList('SORT', 'asc', array('ACTIVE' => 'Y'));
		while ($site = $sites->getNext())
		{
			if(!$defaultSite && $site['DEF'] == 'Y')
			{
				$defaultSite = $site;
			}
		}

		return $defaultSite['LID'];
	}

	private function getObjectContent(BaseObject $object, array $options = null)
	{
		return $this->contentManager->getObjectContent($object, $options);
	}

	private function getFileContent(File $file, array $options = null)
	{
		return $this->contentManager->getObjectContent($file, $options);
	}

	private function getSimpleRights(BaseObject $object)
	{
		return Driver::getInstance()->getRightsManager()->getSimpleRightAccessCodesForObject($object->getId());
	}

	/**
	 * Getting id for module search.
	 * @param BaseObject $object
	 * @return string
	 */
	private static function getItemId(BaseObject $object)
	{
		if($object instanceof File)
		{
			return 'FILE_' . $object->getId();
		}
		return 'FOLDER_' . $object->getId();
	}

	private static function getObjectIdFromItemId($itemId)
	{
		if(mb_substr($itemId, 0, 5) === 'FILE_')
		{
			return mb_substr($itemId, 5);
		}
		return mb_substr($itemId, 7);
	}

	private static function getDetailUrl(BaseObject $object)
	{
		$detailUrl = '';
		$urlManager = Driver::getInstance()->getUrlManager();
		if($object instanceof File)
		{
			$detailUrl = $urlManager->getUrlFocusController('openFileDetail', array('fileId' => $object->getId()));
		}
		elseif($object instanceof Folder)
		{
			$detailUrl = $urlManager->getUrlFocusController('openFolderList', array('folderId' => $object->getId()));
		}

		return $detailUrl;
	}
}
