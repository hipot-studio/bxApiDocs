<?php

namespace Bitrix\Disk\Bitrix24Disk\Legacy;

use Bitrix\Disk\Analytics\DiskAnalytics;
use Bitrix\Disk\Bitrix24Disk\PageState;
use Bitrix\Disk\Bitrix24Disk\TmpFile;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\SyncConflict\ConflictCopyLinker;
use Bitrix\Disk\Internal\Service\SyncConflict\ConflictCopyNotifier;
use Bitrix\Disk\Internal\Service\SyncConflict\OverwrittenVersionNotifier;
use Bitrix\Disk\Internal\Service\SyncConflict\SyncConflictMark;
use Bitrix\Disk\Internal\Service\SyncConflict\SyncConflictVersionPolicy;
use Bitrix\Disk\UrlManager;
use Bitrix\Disk\Internal\Service\Sharing\FolderLinkCoverage;
use Bitrix\Disk\Internals\Path;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\Public\Provider\ExternalLinkProvider;
use Bitrix\Disk\Public\Provider\ExternalLinkTariffProvider;
use Bitrix\Disk\Sharing;
use Bitrix\Disk\SpecificFolder;
use Bitrix\Disk\Storage;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\User;
use Bitrix\Disk\Version;
use Bitrix\Main\Application;
use Bitrix\Main\Data;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\FolderLink;
use Bitrix\Disk\Internals\ExternalLinkTable;
use Bitrix\Disk\Internals\ObjectNameKey;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Bitrix24Disk\Legacy\Exceptions\AccessDeniedException;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\IO;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use \Bitrix\Disk\Internals;
use Bitrix\Pull\Event;

class DiskStorage extends AbstractStorage
{
	const ERROR_CREATE_FORK_FILE = 'DS_F_22001';

	protected const LIVE_OBJECT_REFERENCE = 'LIVE_OBJECT';

	/** The longest tail of dots and spaces a Windows twin of a name is looked for with. */
	private const WINDOWS_TWIN_TAIL_LENGTH = 3;
	/**
	 * The head content changed between the check of the version and the write
	 * (@see File::EXPECTED_BASE_FILE_ID_OPTION).
	 */
	public const ERROR_CONTENT_VERSION_CONFLICT = 'content_version_conflict';

	/** @var  Storage */
	protected $storage;
	/** @var int */
	protected $userId;

	/** @var bool */
	protected $isEnabledObjectLock = false;
	/** @var \Bitrix\Main\DB\Connection */
	protected $connection;
	protected ExternalLinkProvider $externalLinkProvider;
	protected ExternalLinkTariffProvider $externalLinkTariffProvider;
	private $cacheBreadcrumbs = array();
	private $errorCollection = array();
	/** @var array */
	protected $sharedData = array();
	/** @var bool */
	private $isLoadedSharedStatuses = false;
	/** @var callable[]  */
	private $shutdownTasks = [];

	public function __construct($user = null)
	{
		$this->errorCollection = new ErrorCollection;
		$this->isEnabledObjectLock = Configuration::isEnabledObjectLock();

		global $USER;
		$this->userId = User::resolveUserId($user?: $USER);
		$this->connection = Application::getConnection();
		$this->externalLinkProvider = ServiceLocator::getInstance()->get(ExternalLinkProvider::class);
		$this->externalLinkTariffProvider = ServiceLocator::getInstance()->get(ExternalLinkTariffProvider::class);

		Application::getInstance()->addBackgroundJob([$this, 'finalize']);
	}

	public function finalize()
	{
		foreach ($this->shutdownTasks as $task)
		{
			if (is_callable($task))
			{
				$task();
			}
		}
	}

	/**
	 * @param \callable $callable
	 *
	 * @return DiskStorage
	 */
	public function addShutdownTask($callable)
	{
		$this->shutdownTasks[] = $callable;

		return $this;
	}

	public function getErrors()
	{
		return $this->errorCollection->toArray();
	}

	public function clearErrors()
	{
		$this->errorCollection->clear();
	}

	/**
	 * @param $storageId
	 * @return $this
	 */
	public function setStorageId($storageId)
	{
		$this->storageId = $storageId;
		$this->storage = Storage::loadById($storageId['IBLOCK_ID'], array('ROOT_OBJECT'));

		return $this;
	}

	/**
	 * @return \Bitrix\Disk\Storage
	 */
	public function getUserStorage()
	{
		return $this->storage;
	}

	public function getRootFolderId()
	{
		return $this->storage ? (int)$this->storage->getRootObjectId() : null;
	}

	/**
	 * @return string
	 */
	public function getStorageClassName()
	{
		return get_called_class();
	}

	public function parseStorageExtra(array $source)
	{
		return array(
			'iblockId' => empty($source['iblockId']) ? null : $source['iblockId'],
			'sectionId' => empty($source['sectionId']) ? null : $source['sectionId'],
		);
	}

	public function parseElementExtra(array $source)
	{
		return array(
			'id' => empty($source['id'])? null : (int)$source['id'],
			'iblockId' => empty($source['iblockId'])? null : (int)$source['iblockId'],
			'sectionId' => empty($source['sectionId'])? null : (int)$source['sectionId'],
			'rootSectionId' => empty($source['rootSectionId'])? null : (int)$source['rootSectionId'],
			'inSymlink' => empty($source['inSymlink'])? null : (int)$source['inSymlink'],
		);
	}

	/**
	 * @param array $element
	 * @return string
	 */
	public function generateId(array $element)
	{
		return implode('|', array(
			'st' . $this->getStringStorageId(), (empty($element['FILE'])? 's' : 'f') . $element['ID']
		));
	}

	private function walkAndBuildTree(Folder $rootFolder)
	{
		$sc = $this->storage->getSecurityContext($this->userId);
		$folders = array();
		$items = $rootFolder->getDescendants($sc, array('filter' => array('TYPE' => ObjectTable::TYPE_FOLDER)));
		$coveredLinkIds = $rootFolder->getId() == $this->storage->getRootObjectId()
			? array_flip($this->findCoveredLinkIds($items, $sc))
			: array();
		foreach($items as $item)
		{
			/** @var Folder $item */
			if($item->getCode() == Folder::CODE_FOR_UPLOADED_FILES)
			{
				continue;
			}
			if(isset($coveredLinkIds[$item->getId()]))
			{
				continue;
			}

			$folders[] = $item;
			if($item->isLink())
			{
				if($item->getRealObjectId() == $rootFolder->getRealObjectId())
				{
					continue;
				}

				$folders = array_merge($folders, $this->walkAndBuildTree($item));
			}
		}
		unset($item);

		return $folders;
	}

	/**
	 * Links of the storage whose folder is seen under another link: walked, they give the objects twice.
	 *
	 * @param BaseObject[] $items
	 * @return int[]
	 */
	private function findCoveredLinkIds(array $items, SecurityContext $securityContext): array
	{
		$realObjectIdByLinkId = array();
		foreach($items as $item)
		{
			if($item instanceof FolderLink)
			{
				$realObjectIdByLinkId[(int)$item->getId()] = (int)$item->getRealObjectId();
			}
		}

		return (new FolderLinkCoverage())->findCoveredLinkIds($realObjectIdByLinkId, $securityContext);
	}

	protected function flushTreeCache()
	{}

	protected function loadTree(): void
	{
		$this->loadFormattedFolderTreeAndBreadcrumbs();
	}

	/**
	 * Loads data which tells the object is shared or not by current user.
	 *
	 * @return void
	 */
	protected function loadSharedData()
	{
		if($this->isLoadedSharedStatuses)
		{
			return;
		}

		$cache = Data\Cache::createInstance();
		if($cache->initCache(15768000, 'storage_isshared_' . $this->storage->getId(), 'disk'))
		{
			[$this->sharedData,] = $cache->getVars();
		}
		else
		{
			$this->buildSharedData();

			$cache->startDataCache();
			$cache->endDataCache(array($this->sharedData,));
		}

		$this->isLoadedSharedStatuses = true;
	}

	protected function buildSharedData()
	{
		$storageId = $this->storage->getId();
		$rootObjectId = $this->storage->getRootObjectId();
		$fromEntity = $this->connection->getSqlHelper()->forSql(Sharing::CODE_USER . $this->storage->getEntityId());

		$query = new Internals\Entity\Query(Internals\SharingTable::getEntity());
		$query->addSelect('PATH.OBJECT_ID', 'OBJECT_ID');
		$query->registerRuntimeField('',
			new ReferenceField('PATH',
				Internals\ObjectPathTable::getEntity(),
				array('=this.REAL_OBJECT_ID' => 'ref.OBJECT_ID'),
				array('join_type' => 'INNER')
			)
		);
		$query->addFilter('REAL_STORAGE_ID', $storageId);
		$query->addFilter('PATH.PARENT_ID', $rootObjectId);
		$query->addFilter('=FROM_ENTITY', $fromEntity);
		$query->addFilter('!==TO_ENTITY', $fromEntity);

		foreach($query->exec() as $sharedRow)
		{
			$this->sharedData[$sharedRow['OBJECT_ID']] = true;
		}
	}

	protected function isSharedObject($objectId)
	{
		return isset($this->sharedData[$objectId]);
	}

	private function loadFormattedFolderTreeAndBreadcrumbs($returnTree = false)
	{
		$cache = Data\Cache::createInstance();
		// the key has the version of the tree: a tree cached before the covered links were left out is not read
		if($cache->initCache(15768000, 'storage_tr2_' . $this->storage->getId(), 'disk'))
		{
			[$formattedFolders, $this->cacheBreadcrumbs] = $cache->getVars();
		}
		else
		{
			$formattedFolders = array();
			foreach($this->walkAndBuildTree($this->storage->getRootObject()) as $folder)
			{
				/** @var Folder $folder */
				$formattedFolders[] = $this->formatFolderToResponse($folder);
			}
			unset($folder);

			$cache->startDataCache();
			$cache->endDataCache(array($formattedFolders, $this->cacheBreadcrumbs));
		}

		return $returnTree? $formattedFolders : null;
	}

	/**
	 * @param int            $version
	 * @param PageState|null $pageState
	 * @param PageState      $nextPageState
	 * @return array
	 */
	public function getSnapshot($version = 0, PageState $pageState = null, PageState &$nextPageState = null)
	{
		$internalVersion = $this->convertFromExternalVersion($version);
		$sc = $this->storage->getSecurityContext($this->userId);

		$response = $folderLinks = array();
		$folders = $this->loadFormattedFolderTreeAndBreadcrumbs(true);
		$foldersOfNewLinks = $internalVersion > 0 ? $this->findFoldersOfNewLinks($folders, $version) : array();
		foreach($folders as $folder)
		{
			if(empty($folder))
			{
				continue;
			}
			if(!empty($folder['isSymlinkDirectory']))
			{
				$folderLinks[] = $folder;
			}

			if($internalVersion <= 0)
			{
				$response[] = $folder;
			}
			elseif($internalVersion > 0 && $this->compareVersion($folder['version'], $version) >= 0)
			{
				$response[] = $folder;
			}
			elseif(isset($foldersOfNewLinks[$folder['id']]))
			{
				$response[] = $folder;
			}
		}
		unset($folder);

		$filter = array(
			'TYPE' => ObjectTable::TYPE_FILE,
		);
		if($internalVersion > 0)
		{
			$filter['>=SYNC_UPDATE_TIME'] = DateTime::createFromTimestamp($internalVersion);
		}
		$code = Folder::CODE_FOR_UPLOADED_FILES;
		$parameters = array(
			'filter' => $filter,
		);
		$parameters['runtime'] = array(new ExpressionField('NOT_UPLOADED',
			"CASE WHEN NOT EXISTS(SELECT 'x' FROM b_disk_object_path pp INNER JOIN b_disk_object oo ON oo.ID = pp.PARENT_ID AND oo.CODE = '{$code}' WHERE pp.OBJECT_ID = %1\$s AND pp.PARENT_ID = oo.ID AND oo.STORAGE_ID = %2\$s) THEN 1 ELSE 0 END", array('PARENT_ID', 'STORAGE_ID'))
		);
		$parameters['filter']['NOT_UPLOADED'] = true;

		if($this->isEnabledObjectLock)
		{
			$parameters['with'] = array('LOCK');
		}

		/**
		 * @var File $item
		 */
		foreach ($this
			->storage->getRootObject()
			->getDescendants($sc, $parameters) as $i => $item)
		{
			$format = $this->formatFileToResponse($item);
			if($format)
			{
				$response[] = $format;
			}
		}
		unset($item);

		return array_merge(
			$response,
			$this->getSnapshotFromLinks($folderLinks, $internalVersion),
			$this->getDeletedElements($internalVersion)
		);
	}

	/**
	 * A link newer than the version of the client is given with its whole subtree: getSnapshotFromLinks() gives
	 * all of its files, and its folders, older than the version, are given here. The client has not seen them:
	 * the link is new, or it comes back after the link covering it is gone (FolderLinkCoverage).
	 *
	 * @param array[] $folders Formatted folders of the tree.
	 * @return array<string, true> ids of the folders inside such links
	 */
	private function findFoldersOfNewLinks(array $folders, $version): array
	{
		$newLinkRealIds = array();
		$parentIdById = array();
		foreach($folders as $folder)
		{
			if(empty($folder))
			{
				continue;
			}
			$parentIdById[$folder['extra']['id']] = $folder['extra']['sectionId'];
			if(!empty($folder['isSymlinkDirectory']) && $this->compareVersion($folder['version'], $version) >= 0)
			{
				$newLinkRealIds[$folder['extra']['linkSectionId']] = true;
			}
		}
		if(!$newLinkRealIds)
		{
			return array();
		}

		$result = array();
		foreach($folders as $folder)
		{
			if(empty($folder) || !empty($folder['isSymlinkDirectory']))
			{
				continue;
			}
			$parentId = $folder['extra']['sectionId'];
			// the walk is bounded: the parents of the tree are taken from rows, not trusted to end
			for($step = 0; $parentId !== null && $step < 1000; $step++)
			{
				if(isset($newLinkRealIds[$parentId]))
				{
					$result[$folder['id']] = true;
					break;
				}
				$parentId = $parentIdById[$parentId] ?? null;
			}
		}

		return $result;
	}

	protected function getSnapshotFromLinks(array $folderLinks, $version)
	{
		$response = array();

		$sc = $this->storage->getSecurityContext($this->userId);
		foreach($folderLinks as $link)
		{

			$modelLink = FolderLink::buildFromArray(array(
				'ID' => $link['extra']['id'],
				'NAME' => $link['name'],
				'TYPE' => ObjectTable::TYPE_FOLDER,
				'STORAGE_ID' => $link['extra']['iblockId'],
				'REAL_OBJECT_ID' => $link['extra']['linkSectionId'],
				'PARENT_ID' => $link['extra']['sectionId'],
				'UPDATE_TIME' => DateTime::createFromTimestamp($this->convertFromExternalVersion($link['originalTimestamp'])),
				'SYNC_UPDATE_TIME' => DateTime::createFromTimestamp($this->convertFromExternalVersion($link['version'])),
				'CREATED_BY' => $link['createdBy'],
				'UPDATED_BY' => $link['modifiedBy'],
			));

			$filter = array(
				'TYPE' => ObjectTable::TYPE_FILE,
			);
			if($version > 0 && $this->compareVersion($link['version'], $version .'000') < 0)
			{
				$filter['>=SYNC_UPDATE_TIME'] = DateTime::createFromTimestamp($version);
			}
			$code = Folder::CODE_FOR_UPLOADED_FILES;
			$parameters = array(
				'filter' => $filter,
			);
			$parameters['runtime'] = array(new ExpressionField('NOT_UPLOADED',
				"CASE WHEN NOT EXISTS(SELECT 'x' FROM b_disk_object_path pp INNER JOIN b_disk_object oo ON oo.ID = pp.PARENT_ID AND oo.CODE = '{$code}' WHERE pp.OBJECT_ID = %1\$s AND pp.PARENT_ID = oo.ID AND oo.STORAGE_ID = %2\$s) THEN 1 ELSE 0 END", array('PARENT_ID', 'STORAGE_ID'))
			);
			$parameters['filter']['NOT_UPLOADED'] = true;

			if($this->isEnabledObjectLock)
			{
				$parameters['with'] = array('LOCK');
			}

			foreach($modelLink->getDescendants($sc, $parameters) as $item)
			{
				/** @var File $item */
				$format = $this->formatFileToResponse($item);
				if($format)
				{
					$response[] = $format;
				}
			}
			unset($item);
		}
		return $response;
	}

	protected function getDeletedElements($version)
	{
		$deletedItems = array();
		if($version <= 0)
		{
			return array();
		}
		//we have to flush to DB deleted log entries, which can be added on the hit.
		$deletedLogManager = Driver::getInstance()->getDeletedLogManager();
		$deletedLogManager->finalize();

		$q = $deletedLogManager->getEntries(array(
			'filter' => array(
				'STORAGE_ID' => $this->storage->getId(),
				'>=CREATE_TIME' => DateTime::createFromTimestamp($version),
				'=' . self::LIVE_OBJECT_REFERENCE . '.ID' => null,
			),
			'runtime' => array($this->makeLiveObjectReference()),
		));

		while($row = $q->fetch())
		{
			if(!$row)
			{
				continue;
			}
			$deletedItems[] = array(
				'id' => $this->generateId(array('FILE' => $row['TYPE'] == ObjectTable::TYPE_FILE, 'ID' => $row['OBJECT_ID'])),
				'isDirectory' => $row['TYPE'] == ObjectTable::TYPE_FOLDER,
				'deletedBy' => (string) (isset($row['USER_ID'])? $row['USER_ID'] : 0),
				'isDeleted' => true,
				'storageId' => $this->getStringStorageId(),
				'version' => $this->convertToExternalVersion($row['CREATE_TIME']->getTimestamp()),
			);
		}

		return $deletedItems;
	}


	/**
	 * The object of a row of the deletion log that is alive in the storage of the row now: it was deleted and
	 * brought back. Telling the client of that deletion would make it remove a live object. An object of
	 * another storage (inside a link) may be told deleted because the user lost the access to it: it is kept.
	 */
	protected function makeLiveObjectReference(): ReferenceField
	{
		return new ReferenceField(
			self::LIVE_OBJECT_REFERENCE,
			ObjectTable::class,
			Join::on('this.OBJECT_ID', 'ref.ID')
				->whereColumn('this.STORAGE_ID', 'ref.STORAGE_ID')
				->where('ref.DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			,
			array('join_type' => Join::TYPE_LEFT),
		);
	}

	/**
	 * @param array $items
	 * @param int   $version
	 * @return BaseObject[]
	 */
	protected function filterByVersion(array $items, $version = 0)
	{
		if($version == 0)
		{
			return $items;
		}

		/** @var \Bitrix\Disk\BaseObject $item */
		foreach ($items as $i => $item)
		{
			if($this->compareVersion($item->getSyncUpdateTime()->getTimestamp() . '000', $version) < 0)
			{
				unset($items[$i]);
			}
		}

		return $items;
	}

	/**
	 * @param       $id
	 * @param array $extra
	 * @param bool  $skipCheckId
	 * @return array|boolean
	 */
	public function getFile($id, array $extra, $skipCheckId = true)
	{
		if(!$skipCheckId && $this->generateId(array('ID' => $extra['id'], 'FILE' => true)) != $id)
		{
			return false;
		}
		$file = File::loadById($extra['id']);
		if(!$file)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . "  by id {$extra['id']}", 11145)));
			return array();
		}
		$this->loadTree();
		return $this->formatFileToResponse($file);
	}

	/**
	 * @param       $id
	 * @param array $extra
	 * @param bool  $skipCheckId
	 * @return array|boolean
	 */
	public function getDirectory($id, array $extra, $skipCheckId = true)
	{
		if(!$skipCheckId && $this->generateId(array('ID' => $extra['id'], 'FILE' => false)) != $id)
		{
			return false;
		}
		/** @var Folder $folder */
		$folder = Folder::loadById($extra['id']);
		if(!$folder)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . "  by id {$extra['id']}", 11146)));
			return array();
		}
		$this->loadTree();
		return $this->formatFolderToResponse($folder);
	}

	/**
	 * @param $file
	 * @throws AccessDeniedException
	 * @return bool|void
	 */
	public function sendFile($file)
	{
		/** @var File $file */
		$file = File::loadById($file['extra']['id']);
		if(!$file || !$file->canDownload($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		/** @noinspection PhpUndefinedClassInspection */
		/** @noinspection PhpVoidFunctionResultUsedInspection */
		return \CFile::viewByUser($file->getFile(), array("force_download" => true));
	}

	/**
	 * @param       $name
	 * @param       $parentDirectoryId
	 * @param array $data
	 * @return array|bool
	 * @throws AccessDeniedException
	 */
	public function addDirectory($name, $parentDirectoryId, array $data = array())
	{
		if(!$parentDirectoryId)
		{
			$folder = $this->storage->getRootObject();
		}
		else
		{
			$folder = Folder::loadById($parentDirectoryId);
		}

		if(!$folder)
		{
			$this->errorCollection->add(array(new Error("Could not find folder " . __METHOD__ . "  by  {$name}, {$parentDirectoryId}", 189146)));
			return array();
		}

		if(!$folder->canAdd($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		$folderData = array(
			'NAME' => $name,
			'CREATED_BY' => $this->getUser()->getId(),
		);
		if(!empty($data['originalTimestamp']))
		{
			$folderData['UPDATE_TIME'] = DateTime::createFromTimestamp($this->convertFromExternalVersion($data['originalTimestamp']));
		}

		if(isset($data['code']) && $data['code'] === 'saved_files')
		{
			$sub = $this->storage->getFolderForSavedFiles();
		}
		else
		{
			$sub = $folder->addSubFolder($folderData);
		}

		if($sub)
		{
			$this->loadTree();
			return $this->formatFolderToResponse($sub);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " , addSubFolder by name {$name}, parentId {$folder->getId()}", 199147)));
		$this->errorCollection->add($folder->getErrors());

		/** @var Folder $folder */
		$parentId = $folder->getRealObject()->getId();
		$folder = $this->loadSubFolderByName($parentId, $name);
		if($folder)
		{
			$this->loadTree();
			return $this->formatFolderToResponse($folder);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " , load Folder by name {$name}, parentId {$parentId}", 11147)));
		return array();
	}

	private function loadSubFolderByName(int $parentId, string $name): ?Folder
	{
		$row = ObjectNameKey::findSameName(
			[
				'select' => ['ID', 'NAME'],
				'filter' => [
					'=TYPE' => ObjectTable::TYPE_FOLDER,
					'=PARENT_ID' => $parentId,
				],
			],
			$name,
		);

		return $row ? Folder::loadById($row['ID']) : null;
	}

	/**
	 * @param $name
	 * @param $targetDirectoryId
	 * @param $newParentDirectoryId
	 * @internal param $parentDirectoryId
	 * @return array|bool
	 */
	public function moveDirectory($name, $targetDirectoryId, $newParentDirectoryId)
	{
		if(!$newParentDirectoryId)
		{
			$newParentFolder = $this->storage->getRootObject();
		}
		else
		{
			$newParentFolder = Folder::loadById($newParentDirectoryId);
		}
		/** @var Folder $sourceFolder */
		$sourceFolder = Folder::loadById($targetDirectoryId);
		if(!$sourceFolder || !$newParentFolder)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$targetDirectoryId}", 11148)));
			return false;
		}

		if(!$sourceFolder->canMove($this->storage->getSecurityContext($this->userId), $newParentFolder))
		{
			throw new AccessDeniedException;
		}

		$movedFolder = $sourceFolder->moveTo($newParentFolder, $this->getUser()->getId());
		if($movedFolder)
		{
			$this->flushTreeCache();
			$this->loadTree();
			return $this->getDirectory(null, array('id' => $movedFolder->getId()), true);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", moveTo to {$targetDirectoryId}", 11149)));
		$this->errorCollection->add($sourceFolder->getErrors());
		return array();
	}

	/**
	 * @param $name
	 * @param $targetElementId
	 * @param $newParentDirectoryId
	 * @internal param $parentDirectoryId
	 * @return array|bool
	 */
	public function moveFile($name, $targetElementId, $newParentDirectoryId)
	{
		if(!$newParentDirectoryId)
		{
			$parentFolder = $this->storage->getRootObject();
		}
		else
		{
			$parentFolder = Folder::loadById($newParentDirectoryId);
		}

		/** @var File $sourceFile */
		$sourceFile = File::loadById($targetElementId);
		if(!$sourceFile || !$parentFolder)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$targetElementId}", 11150)));
			return false;
		}

		if(!$sourceFile->canMove($this->storage->getSecurityContext($this->userId), $parentFolder))
		{
			throw new AccessDeniedException;
		}

		$movedFile = $sourceFile->moveTo($parentFolder, $this->getUser()->getId());
		if($movedFile)
		{
			$this->loadTree();
			return $this->getFile(null, array('id' => $movedFile->getId()), true);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", moveTo to {$targetElementId}", 11151)));
		$this->errorCollection->add($sourceFile->getErrors());

		return array();
	}

	/**
	 * @param         $name
	 * @param         $targetDirectoryId
	 * @param TmpFile $tmpFile
	 * @param array   $data
	 * @return array
	 * @throws AccessDeniedException
	 */
	public function addFile($name, $targetDirectoryId, TmpFile $tmpFile, array $data = array())
	{
		$this->addShutdownTask(function() use($tmpFile){
			$tmpFile->delete();
		});

		if(!$targetDirectoryId)
		{
			$folder = $this->storage->getRootObject();
		}
		else
		{
			$folder = $this->loadTargetFolder($targetDirectoryId);
		}
		/** @var Folder $folder */
		if(!$folder)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$targetDirectoryId}", 11152)));
			return array();
		}

		if(!$folder->canAdd($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		/** @var array $fileArray */
		if($tmpFile->isCloud() && $tmpFile->getContentType())
		{

			$uploadedFile = array(
				'name' => $tmpFile->getFilename(),
				'tmp_name' => $tmpFile->getAbsolutePath(),
				'type' => $tmpFile->getContentType(),
				'width' => $tmpFile->getWidth(),
				'height' => $tmpFile->getHeight(),
				'size' => $tmpFile->getSize(),
				'MODULE_ID' => Driver::INTERNAL_MODULE_ID,
			);

			// The bytes are still in the temporary file of the upload, so the format is judged here
			// and the mark left in $options keeps the write node away from the stored content.
			$writeOptions = array();
			$formatPolicyError = File::findFormatPolicyErrorForUpload(
				$uploadedFile,
				$name,
				(int)$this->getUser()->getId(),
				$writeOptions,
			);
			if($formatPolicyError)
			{
				$this->errorCollection->add(array($formatPolicyError));
				DiskAnalytics::sendBlockedUploadEvent((string)$formatPolicyError->getCode(), (int)$this->userId);

				return array();
			}

			// The content is judged before it is copied inside the bucket: the write node would
			// refuse it all the same, but only after the copy and the rows of the file are made.
			// A link hands the file over to the real folder behind it, so the disk judged is the one
			// that folder lies in and not the one the link lies in - as the write node judges it.
			if($this->isCloudUploadWholeInTheBucket($tmpFile))
			{
				$realFolder = $folder->getRealObject() ?? $folder;
				$personalQuotaError = File::findPersonalQuotaErrorForUpload($uploadedFile, $realFolder->getStorage(), $writeOptions);
				if($personalQuotaError)
				{
					$this->errorCollection->add(array($personalQuotaError));
					DiskAnalytics::sendBlockedUploadEvent((string)$personalQuotaError->getCode(), (int)$this->userId);

					return array();
				}
			}

			$fileId = \CFile::saveFile($uploadedFile, Driver::INTERNAL_MODULE_ID, true, true);
			if(!$fileId)
			{
				$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", save cloud file", 111588)));

				return array();
			}

			$fileArray = \CFile::getFileArray($fileId);
			if(!$fileArray)
			{
				$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", getFileArray", 191588)));

				return array();
			}

			$fileData = array(
				'NAME' => $name,
				'FILE_ID' => $fileId,
				'SIZE' => !isset($data['SIZE'])? $fileArray['FILE_SIZE'] : $data['SIZE'],
				'CREATED_BY' => $this->getUser()->getId(),
			);
			if(!empty($data['originalTimestamp']))
			{
				$fileData['UPDATE_TIME'] = DateTime::createFromTimestamp($this->convertFromExternalVersion($data['originalTimestamp']));
			}
			$fileModel = $folder->addFile($fileData, array(), false, $writeOptions);
			if(!$fileModel)
			{
				\CFile::delete($fileId);
			}
		}
		else
		{
			$fileArray = \CFile::makeFileArray($tmpFile->getAbsolutePath());
			if(!$fileArray)
			{
				$this->errorCollection->addOne(new Error("Could not " . __METHOD__ . " MakeFileArray", 110155));

				return array();
			}

			$fileArray['name'] = $name;
			$fileData = array('NAME' => $name, 'CREATED_BY' => $this->getUser()->getId());
			if(!empty($data['originalTimestamp']))
			{
				$fileData['UPDATE_TIME'] = DateTime::createFromTimestamp($this->convertFromExternalVersion($data['originalTimestamp']));
			}

			$fileArray['no_rotate'] = true;
			$fileModel = $folder->uploadFile($fileArray, $fileData);
			//it's crutch. There is process of name correction in uploadFile but we don't want to do it.
			//And we don't want to add new parameters to manage it. In this case we restore name by renaming.
			if ($fileModel && $fileModel->getName() != $name)
			{
				$fileModel->rename($name);
			}
		}

		if($fileModel)
		{
			if (TypeFile::isImage($fileModel))
			{
				$this->processImageRotate($tmpFile, $fileModel);
			}

			$fileModel->changeEtag($tmpFile->getToken());
			$this->loadTree();

			$response = $this->formatFileToResponse($fileModel);
			Driver::getInstance()->sendEvent($this->userId, 'fileUploaded', $response);

			return $response;
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", uploadFile to {$targetDirectoryId}", 11153)));
		$this->errorCollection->add($folder->getErrors());

		return array();
	}

	/**
	 * The size of a cloud upload is declared by the client with its first part, and so is, in effect,
	 * the count of bytes received: a part sent again adds to it, and a last part of one byte closes
	 * the multipart upload early. Only the object in the bucket tells what the write would take, so
	 * the quota is judged early only when that object is there and of the size declared - otherwise
	 * the answer would tell whether any size fits the disk. Such an upload is left to the copy of
	 * the content and to the write node. The count spares the request to the bucket for an upload
	 * plainly unfinished.
	 */
	private function isCloudUploadWholeInTheBucket(TmpFile $tmpFile): bool
	{
		$declaredSize = (int)$tmpFile->getSize();
		if ((int)$tmpFile->getReceivedSize() < $declaredSize)
		{
			return false;
		}

		return $this->findCloudObjectSize($tmpFile) === $declaredSize;
	}

	/**
	 * Returns the size of the object of the cloud upload in its bucket, or null if there is no such
	 * object (the multipart upload is not closed) or it cannot be looked up.
	 */
	protected function findCloudObjectSize(TmpFile $tmpFile): ?int
	{
		if (!$tmpFile->getBucketId() || !$tmpFile->getPath() || !Loader::includeModule('clouds'))
		{
			return null;
		}

		try
		{
			$bucket = new \CCloudStorageBucket($tmpFile->getBucketId());
			if (!$bucket->init())
			{
				return null;
			}

			// The path is the one the multipart upload was started with; the service adds the
			// prefix of the bucket itself, as it does when the temporary object is deleted.
			$fileInfo = $bucket->getFileInfo('/' . ltrim($tmpFile->getPath(), '/'));
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!is_array($fileInfo) || !isset($fileInfo['size']) || !is_numeric($fileInfo['size']))
		{
			return null;
		}

		return (int)$fileInfo['size'];
	}

	protected function processImageRotate(TmpFile $tmpFile, File $fileModel)
	{
		if (!$this->hasImageOrientation($tmpFile, $fileModel))
		{
			return;
		}

		$ds = DIRECTORY_SEPARATOR;
		$targetDir = \CTempFile::getDirectoryName(2, 'disk_rotation' . $ds . md5(uniqid('dr', true)));
		checkDirPath($targetDir);
		$tmpFilePath = IO\Path::normalize($targetDir) . $ds . uniqid('rotation', true);

		checkDirPath($tmpFilePath);
		if (copy($tmpFile->getAbsolutePath(), $tmpFilePath))
		{
			$this->addShutdownTask(function() use($fileModel, $tmpFilePath) {
				$fileData = \CFile::makeFileArray($tmpFilePath);
				if ($fileData)
				{
					// The copy is named by uniqid(); the version must keep the name of the file on the disk.
					$fileData['name'] = $fileModel->getName();
				}
				if ($fileData && $fileModel->uploadVersion($fileData, $fileModel->getCreatedBy()))
				{
					$result = Internals\FileTable::changeSyncDateTime($fileModel->getId(), (new DateTime())->add('1 seconds'));
					if ($result->isSuccess() && Loader::includeModule('pull'))
					{
						Event::send();
					}
				}

			});
		}
	}

	protected function hasImageOrientation(TmpFile $tmpFile, File $fileModel): bool
	{
		if (!TypeFile::isImage($fileModel))
		{
			return false;
		}

		if (!$tmpFile->isCloud())
		{
			$imgSize = \CFile::GetImageSize($tmpFile->getAbsolutePath(), false, false);
			if (!$imgSize)
			{
				return false;
			}

			if ($imgSize[2] !== \IMAGETYPE_JPEG)
			{
				return false;
			}

			$exifData = \CFile::ExtractImageExif($tmpFile->getAbsolutePath());

			return isset($exifData['Orientation']);
		}

		return false;
	}

	/**
	 * @param         $name
	 * @param         $targetElementId
	 * @param TmpFile $tmpFile
	 * @param array   $data
	 * @return array|bool
	 * @throws AccessDeniedException
	 */
	/**
	 * The temporary file of a cloud upload is named by the request, the version takes the name of the file on the disk.
	 */
	private function buildCloudVersionUpload(File $file, TmpFile $tmpFile): array
	{
		return array(
			'name' => $file->getName(),
			'tmp_name' => $tmpFile->getAbsolutePath(),
			'type' => $tmpFile->getContentType(),
			'width' => $tmpFile->getWidth(),
			'height' => $tmpFile->getHeight(),
			'size' => $tmpFile->getSize(),
			'MODULE_ID' => Driver::INTERNAL_MODULE_ID,
		);
	}

	public function updateFile($name, $targetElementId, TmpFile $tmpFile, array $data = array())
	{
		$this->addShutdownTask(function() use($tmpFile){
			$tmpFile->delete();
		});

		$file = $this->loadFileToUpdate($targetElementId);
		if(!$file)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$targetElementId}", 11154)));
			return false;
		}

		if(!$file->canUpdate($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		/** @var array $fileArray */
		if($tmpFile->isCloud() && $tmpFile->getContentType())
		{

			$uploadedFile = $this->buildCloudVersionUpload($file, $tmpFile);

			// The bytes are still in the temporary file of the upload, so the format is judged here
			// and the mark left in $options keeps the write node away from the stored content.
			$writeOptions = $this->buildContentWriteOptions($data, $file);
			$formatPolicyError = File::findFormatPolicyErrorForUpload(
				$uploadedFile,
				$file->getName(),
				(int)$this->getUser()->getId(),
				$writeOptions,
			);
			if($formatPolicyError)
			{
				$this->errorCollection->add(array($formatPolicyError));
				DiskAnalytics::sendBlockedUploadEvent((string)$formatPolicyError->getCode(), (int)$this->userId);

				return false;
			}

			// The version is judged by what it adds to the disk before it is copied inside the bucket:
			// the model tells whether it joins the last one, the write node would only refuse it later.
			if($this->isCloudUploadWholeInTheBucket($tmpFile))
			{
				$personalQuotaError = $file->findPersonalQuotaErrorForVersionUpload($uploadedFile, $this->getUser()->getId(), $writeOptions);
				if($personalQuotaError)
				{
					$this->errorCollection->add(array($personalQuotaError));
					DiskAnalytics::sendBlockedUploadEvent((string)$personalQuotaError->getCode(), (int)$this->userId);

					return false;
				}
			}

			$fileId = \CFile::saveFile($uploadedFile, Driver::INTERNAL_MODULE_ID, true, true);

			$fileArray = \CFile::getFileArray($fileId);
			if(!$fileArray)
			{
				$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " getFileArray", 1115541)));
				return false;
			}
			$updateTime = $this->resolveUpdateTime($file, $data['originalTimestamp'] ?? null);
			if($updateTime)
			{
				$fileArray['UPDATE_TIME'] = $updateTime;
			}
			if($file->addVersion(
				$fileArray,
				$this->getUser()->getId(),
				!empty($writeOptions[File::DISABLE_VERSION_JOIN_OPTION]),
				$writeOptions,
			))
			{
				$file->changeEtag($tmpFile->getToken());
				$this->loadTree();

				$response = $this->formatFileToResponse($file);
				Driver::getInstance()->sendEvent($this->userId, 'fileUploaded', $response);

				return $response;
			}
			elseif($file->getErrorByCode($file::ERROR_EXCLUSIVE_LOCK) && !($data['forkOnLock'] ?? true))
			{
				\CFile::delete($fileId);
			}
			elseif($file->getErrorByCode($file::ERROR_EXCLUSIVE_LOCK))
			{
				// The fork is a new file: the base of the save does not apply to it.
				unset($writeOptions[File::EXPECTED_BASE_FILE_ID_OPTION]);
				$forkedFile = $this->processWithLockedFile($file, $fileArray, $fileId, $writeOptions);
				if($forkedFile)
				{
					$this->errorCollection->clear();
					$this->errorCollection[] = new Error(
						'Created a new file.',
						self::ERROR_CREATE_FORK_FILE,
						$forkedFile
					);
				}
			}
			else
			{
				\CFile::delete($fileId);
			}
		}
		else
		{
			$fileArray = \CFile::makeFileArray($tmpFile->getAbsolutePath());
			if(!$fileArray)
			{
				$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " MakeFileArray", 11155)));
				return false;
			}
			$fileArray['name'] = $file->getName();
			$updateTime = $this->resolveUpdateTime($file, $data['originalTimestamp'] ?? null);
			if($updateTime)
			{
				$fileArray['UPDATE_TIME'] = $updateTime;
			}
			$writeOptions = $this->buildContentWriteOptions($data, $file);
			if($file->uploadVersion($fileArray, $this->getUser()->getId(), $writeOptions))
			{
				$file->changeEtag($tmpFile->getToken());
				$this->loadTree();

				$response = $this->formatFileToResponse($file);
				Driver::getInstance()->sendEvent($this->userId, 'fileUploaded', $response);

				return $response;

			}
			elseif($file->getErrorByCode($file::ERROR_EXCLUSIVE_LOCK) && ($data['forkOnLock'] ?? true))
			{
				$forkedFile = $this->processWithLockedFile($file, $fileArray);
				if($forkedFile)
				{
					$this->errorCollection->clear();
					$this->errorCollection[] = new Error(
						'Created a new file.',
						self::ERROR_CREATE_FORK_FILE,
						$forkedFile
					);
				}
			}
		}

		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", uploadVersion", 11156)));
		$this->errorCollection->add($file->getErrors());

		return false;
	}

	/**
	 * Tells whether the content of the file was changed after the given version of the client. The head
	 * version is created by the server when the content is written, while the version of the client is
	 * the time of synchronization it got: lock, unlock, rename and move move the latter on, not the head.
	 * A file whose head version is unknown or does not hold its current content is taken as changed.
	 *
	 * @param array $file The file as the backend formats it.
	 * @param string $version The version the client sent.
	 * @return bool
	 */
	public function isContentChangedAfter(array $file, $version)
	{
		$model = empty($file['extra']['id']) ? null : $this->loadFileToUpdate((int)$file['extra']['id']);
		// The time of the content is told only to who may read it: to another the version alone decides.
		if(!$model || !$model->canRead($this->storage->getSecurityContext($this->userId)))
		{
			return true;
		}

		$headVersion = $model->getLastVersion();
		if(!$headVersion || (int)$headVersion->getFileId() !== (int)$model->getFileId())
		{
			return true;
		}

		$clientTime = $this->convertFromExternalVersion((string)$version);
		if(!is_numeric($clientTime))
		{
			return true;
		}

		$headTime = $headVersion->getCreateTime()->getTimestamp();
		if($headTime === (int)$clientTime)
		{
			// The head version is stamped right after the time of synchronization and may fall into the
			// second of the version the client got: only a write of the client itself is taken as seen.
			// A joined version keeps its first author; the last write in it is of who updated the file.
			$writerId = (int)$headVersion->getObjectUpdatedBy() ?: (int)$headVersion->getCreatedBy();

			return $writerId !== (int)$this->getUser()->getId();
		}

		return $headTime > (int)$clientTime;
	}

	/**
	 * Tells whether the upload carries the very content the file already holds.
	 *
	 * @param array $file The file as the backend formats it.
	 * @param TmpFile $tmpFile The upload.
	 * @return bool
	 */
	public function isUploadSameAsContent(array $file, TmpFile $tmpFile)
	{
		$model = empty($file['extra']['id']) ? null : $this->loadFileToUpdate((int)$file['extra']['id']);
		if(!$model || !$model->canUpdate($this->storage->getSecurityContext($this->userId)))
		{
			return false;
		}
		// The upload is compared with the content of the card the save was judged by, not with a later one.
		if((int)$model->getFileId() !== (int)($file['revision'] ?? 0))
		{
			return false;
		}

		return $this->makeUploadContentComparator()->isSame($model, $tmpFile);
	}

	/**
	 * Finishes a save of the content the file already holds: no version is written, but the lock of the
	 * user is released as a save releases it. Returns the card of the file.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return array
	 */
	public function completeSameContentSave(array $file)
	{
		$model = empty($file['extra']['id']) ? null : $this->loadFileToUpdate((int)$file['extra']['id']);
		if(!$model || !Configuration::isEnabledObjectLock() || !Configuration::shouldAutoUnlockObjectOnSave())
		{
			return $file;
		}

		$userId = (int)$this->getUser()->getId();
		$lock = $model->getLock();
		if(!$lock || !$lock->canUnlock($userId) || !$model->unlock($userId))
		{
			return $file;
		}

		$card = $this->getFile(null, array('id' => $model->getId()), true);

		// A content written in between is not the one the client holds: the client keeps its own card.
		return $card && (int)$card['revision'] === (int)$file['revision'] ? $card : $file;
	}

	/**
	 * Tells whether another user holds an exclusive lock of the file, so a write of the user does not land.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return bool
	 */
	public function isLockedByAnother(array $file)
	{
		if(!Configuration::isEnabledObjectLock() || empty($file['extra']['id']))
		{
			return false;
		}

		$model = $this->loadFileToUpdate((int)$file['extra']['id']);
		$lock = $model ? $model->getLock() : null;

		return $lock && $lock->isExclusive() && !$lock->canUnlock((int)$this->getUser()->getId());
	}

	protected function makeUploadContentComparator(): UploadContentComparator
	{
		return new UploadContentComparator();
	}

	/**
	 * Tells whether a real conflict of a save may be settled by a new version of the file instead of a copy:
	 * the head version holds the content of the card and survives the write in the history.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return bool
	 */
	public function canWriteConflictVersion(array $file): bool
	{
		return $this->findHeadToOverwrite($file) !== null;
	}

	/**
	 * The mark of the version a real conflict is settled by: it overwrites the head version of the card.
	 * Null if the conflict may not be settled so.
	 *
	 * @param array $file The file as the backend formats it.
	 * @param string $clientVersion The version the client based its save on.
	 * @param string|null $deviceName The device the client runs on, if it tells it.
	 * @return SyncConflictMark|null
	 */
	public function buildSyncConflictMark(array $file, string $clientVersion, ?string $deviceName): ?SyncConflictMark
	{
		$head = $this->findHeadToOverwrite($file);
		if(!$head)
		{
			return null;
		}

		return new SyncConflictMark(
			(int)$head->getId(),
			(int)($head->getObjectUpdatedBy() ?: $head->getCreatedBy()),
			$clientVersion,
			$deviceName,
		);
	}

	/**
	 * Finishes a save written as a conflict version: tells the author of the overwritten version of it and
	 * returns the conflict as the answer tells it to the client, or an empty array if the head is not that write.
	 *
	 * @param array $file The file as the backend formats it after the write.
	 * @return array
	 */
	public function completeConflictVersionSave(array $file): array
	{
		$model = empty($file['extra']['id']) ? null : $this->loadFileToUpdate((int)$file['extra']['id']);
		$head = $model?->getLastVersion();
		$mark = $head?->getSyncConflictMark();
		if(!$mark || (int)$head->getFileId() !== (int)($file['revision'] ?? 0))
		{
			return array();
		}

		try
		{
			(new OverwrittenVersionNotifier())->notify($model, $head, (int)$this->getUser()->getId());
		}
		catch(\Throwable $exception)
		{
			try
			{
				LoggerFactory::create('sync_conflict')->error(
					'Sync conflict notification failed: {message}',
					['message' => $exception->getMessage()],
				);
			}
			catch(\Throwable)
			{
				// Logging must not change the answer of the save.
			}
		}

		$overwritten = Version::loadById($mark->overwrittenVersionId);
		$overwrittenAt = $overwritten?->getCreateTime();

		return array(
			'overwrittenVersionId' => (string)$mark->overwrittenVersionId,
			'overwrittenBy' => (string)$mark->overwrittenById,
			'overwrittenAt' => $overwrittenAt ? (string)$this->generateTimestamp($overwrittenAt->getTimestamp()) : '',
		);
	}

	/**
	 * Remembers that the client is about to upload its change of a real conflict as a copy of the file.
	 * Nothing is remembered while conflict versions are off: the copy is then the usual outcome.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return void
	 */
	public function expectConflictCopy(array $file): void
	{
		if(empty($file['extra']['id']) || !$this->makeSyncConflictVersionPolicy()->isEnabled())
		{
			return;
		}

		$model = $this->loadFileToUpdate((int)$file['extra']['id']);
		if($model)
		{
			(new ConflictCopyLinker())->expect($model, (int)$this->getUser()->getId());
		}
	}

	/**
	 * Links a new file to the original it is the expected conflict copy of and tells the authors of the original.
	 *
	 * @param array $file The new file as the backend formats it.
	 * @return void
	 */
	public function linkConflictCopy(array $file): void
	{
		if(empty($file['extra']['id']) || !$this->makeSyncConflictVersionPolicy()->isEnabled())
		{
			return;
		}

		$copy = $this->loadFileToUpdate((int)$file['extra']['id']);
		if(!$copy)
		{
			return;
		}

		$userId = (int)$this->getUser()->getId();
		$original = (new ConflictCopyLinker())->linkIfExpected($copy, $userId);
		if($original)
		{
			(new ConflictCopyNotifier())->notify($original, $copy, $userId);
		}
	}

	protected function makeSyncConflictVersionPolicy(): SyncConflictVersionPolicy
	{
		return new SyncConflictVersionPolicy();
	}

	/**
	 * The head version a conflict version would overwrite: it must hold the content of the card, or that content
	 * would not stay in the history, and the policy must keep it there long enough.
	 */
	private function findHeadToOverwrite(array $file): ?Version
	{
		$model = empty($file['extra']['id']) ? null : $this->loadFileToUpdate((int)$file['extra']['id']);
		if(!$model || !$model->canUpdate($this->storage->getSecurityContext($this->userId)))
		{
			return null;
		}

		$head = $model->getLastVersion();
		if(
			!$head
			|| (int)$head->getFileId() !== (int)$model->getFileId()
			|| (int)$model->getFileId() !== (int)($file['revision'] ?? 0)
		)
		{
			return null;
		}

		return $this->makeSyncConflictVersionPolicy()->canKeepOverwrittenVersion($head) ? $head : null;
	}

	/**
	 * The options of the write of a new version: the content the client based its save on, if given.
	 * A version is of who uploaded it: the write does not join a head version of another author, which would
	 * keep that author (a file without history joins any write, and the window of joining looks only at who
	 * updated the file last, a rename or a lock included).
	 */
	private function buildContentWriteOptions(array $data, File $file): array
	{
		$options = array();
		if(!empty($data['expectedBaseFileId']))
		{
			$options[File::EXPECTED_BASE_FILE_ID_OPTION] = (int)$data['expectedBaseFileId'];
		}
		if(!empty($data['disableVersionJoin']) || $this->isHeadVersionOfAnotherAuthor($file))
		{
			$options[File::DISABLE_VERSION_JOIN_OPTION] = true;
		}
		if(($data['syncConflictMark'] ?? null) instanceof SyncConflictMark)
		{
			$options[File::SYNC_CONFLICT_MARK_OPTION] = $data['syncConflictMark'];
			$options[File::DISABLE_VERSION_JOIN_OPTION] = true;
		}

		return $options;
	}

	private function isHeadVersionOfAnotherAuthor(File $file): bool
	{
		$headVersion = $file->getLastVersion();

		return $headVersion && (int)$headVersion->getCreatedBy() !== (int)$this->getUser()->getId();
	}

	/**
	 * The time of the change the client tells (the time of its local file) as the time of the update of the
	 * file: not older than the time the file has, so a new version does not look older, and not later than now,
	 * so a clock of the client in the future is not kept.
	 *
	 * @param File $file The file the version is written to.
	 * @param mixed $originalTimestamp The time the client sent, in the external format.
	 * @return DateTime|null Null if the client sent none: the time of the write is taken.
	 */
	private function resolveUpdateTime(File $file, $originalTimestamp): ?DateTime
	{
		if(empty($originalTimestamp))
		{
			return null;
		}

		$clientTime = (int)$this->convertFromExternalVersion($originalTimestamp);
		$currentTime = $file->getUpdateTime() ? $file->getUpdateTime()->getTimestamp() : 0;

		// A time of the file already in the future (kept before) is not moved back either.
		return DateTime::createFromTimestamp(min(max($clientTime, $currentTime), max(time(), $currentTime)));
	}

	/**
	 * Loads the folder a new file is written to. It may be a link: the root of a shared folder or of
	 * a connected group disk.
	 *
	 * @param int $folderId Id of the folder.
	 * @return Folder|null
	 */
	protected function loadTargetFolder($folderId)
	{
		return Folder::loadById($folderId);
	}

	/**
	 * Loads the file a new version is written to.
	 *
	 * @param int $fileId Id of the file.
	 * @return File|null
	 */
	protected function loadFileToUpdate($fileId)
	{
		return File::loadById($fileId);
	}

	private function processWithLockedFile(File $file, $fileArray, $fileId = null, array $options = array())
	{
		$folderForSavedFiles = $this->storage->getFolderForSavedFiles();
		if(!$folderForSavedFiles)
		{
			$fileId && \CFile::delete($fileId);
			$this->errorCollection[] = new Error("Could not " . __METHOD__, 686111);
			$this->errorCollection->add($this->storage->getErrors());

			return null;
		}

		if($fileId)
		{
			$forkedFile = $folderForSavedFiles->addFile(array(
				'NAME' => $file->getName(),
				'FILE_ID' => $fileId,
				'SIZE' => $fileArray['size'],
				'CREATED_BY' => $this->getUser()->getId(),
			), array(), true, $options);
		}
		else
		{
			$forkedFile = $folderForSavedFiles->uploadFile($fileArray, array(
				'NAME' => $file->getName(),
				'CREATED_BY' => $this->getUser()->getId(),
			), array(), true, $options);
		}

		if(!$forkedFile)
		{
			$fileId && \CFile::delete($fileId);
			$this->errorCollection[] = new Error("Could not " . __METHOD__, 686112);
			$this->errorCollection->add($folderForSavedFiles->getErrors());

			return null;
		}

		return $forkedFile;
	}

	public function deleteFile($fileArray)
	{
		/** @var File $file */
		$file = File::loadById($fileArray['extra']['id']);

		if(!$file)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$fileArray['extra']['id']}", 11157)));
			return false;
		}

		if(!$file->canMarkDeleted($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		if ($this->belongsToUploaded($file))
		{
			//attempt to delete file, which was uploaded into special folder.
			//BDisk doesn't synchronize it and doesn't have to delete it.
			return false;
		}

		if($file->markDeleted($this->getUser()->getId()))
		{
			return $this->getVersionDelete($fileArray);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", markDeleted", 11158)));
		$this->errorCollection->add($file->getErrors());

		return false;
	}

	protected function belongsToUploaded(File $file)
	{
		$securityContext = Driver::getInstance()->getFakeSecurityContext();
		foreach ($file->getParents($securityContext) as $parent)
		{
			if(!$parent instanceof Folder)
			{
				continue;
			}

			if ($parent->getCode() === SpecificFolder::CODE_FOR_UPLOADED_FILES)
			{
				return true;
			}
		}

		return false;
	}

	public function deleteDirectory($directory)
	{
		/** @var Folder $folder */
		$folder = Folder::loadById($directory['extra']['id']);

		if(!$folder)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$directory['extra']['id']}", 1115800)));
			return false;
		}

		if(!$folder->canMarkDeleted($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		if($folder->markDeleted($this->getUser()->getId()))
		{
			return $this->getVersionDelete($directory);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", markDeleted", 11159)));
		$this->errorCollection->add($folder->getErrors());

		return false;
	}

	public function getVersionDelete($element)
	{
		if(empty($element) || !is_array($element))
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", empty element", 11160)));
			return false;
		}
		//we have to flush to DB deleted log entries, which can be added on the hit.
		$deletedLogManager = Driver::getInstance()->getDeletedLogManager();
		$deletedLogManager->finalize();

		$v = $deletedLogManager->getEntries(array(
				'filter' => array(
						'STORAGE_ID' => $this->storage->getId(),
						'OBJECT_ID' => $element['extra']['id'],
				),
				'limit' => 1,
				'order' => array('CREATE_TIME' => 'DESC')
		))->fetch();

		if($v)
		{
			return $v['CREATE_TIME']->getTimestamp();
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", find deletedLog", 111601)));
		return false;
	}

	public function renameDirectory($name, $targetDirectoryId, $parentDirectoryId)
	{
		/** @var Folder $sourceFolder */
		$sourceFolder = Folder::loadById($targetDirectoryId);
		if(!$sourceFolder)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$targetDirectoryId}", 111602)));
			return false;
		}
		if(!$sourceFolder->canRename($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		if($sourceFolder->rename($name))
		{
			$this->flushTreeCache();
			$this->loadTree();
			return $this->getDirectory(null, array('id' => $sourceFolder->getId()), true);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", rename", 111603)));
		$this->errorCollection->add($sourceFolder->getErrors());

		return array();
	}

	public function renameFile($name, $targetElementId, $parentDirectoryId)
	{
		/** @var File $sourceFile */
		$sourceFile = File::loadById($targetElementId);
		if(!$sourceFile)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$targetElementId}", 111604)));
			return false;
		}
		if(!$sourceFile->canRename($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		if($sourceFile->rename($name))
		{
			$this->loadTree();
			return $this->getFile(null, array('id' => $sourceFile->getId()), true);
		}
		$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", rename", 111605)));
		$this->errorCollection->add($sourceFile->getErrors());

		return array();
	}

	public function isUnique($name, $targetDirectoryId, &$opponentId = null, ?int $excludeId = null)
	{
		return BaseObject::isUniqueName($name, $targetDirectoryId, $excludeId, $opponentId);
	}

	/**
	 * Finds a live object of the folder whose name differs from the given one only by trailing dots and spaces
	 * (and by what the key of a name ignores: case, Unicode form). Windows drops them, so the two names are one
	 * path there and removing one of them on a Windows computer removes the other.
	 *
	 * @param string $name The name to be taken.
	 * @param int $folderId The folder (a link is taken for its real folder).
	 * @param int|null $excludeId The object being renamed or moved.
	 * @return int|null Id of the rival.
	 */
	public function findWindowsNameTwinId(string $name, int $folderId, ?int $excludeId = null): ?int
	{
		$windowsName = rtrim($name, '. ');
		if($windowsName === '' || $folderId <= 0)
		{
			return null;
		}

		$folder = Folder::loadById($folderId);
		if($folder && $folder->isLink())
		{
			$folderId = (int)$folder->getRealObjectId();
		}

		$windowsKey = ObjectNameKey::of($windowsName);
		$ownKey = ObjectNameKey::of($name);
		// Candidates by the indexed key of a name: the name itself and its Windows form with a short tail of
		// dots and spaces. Rows stored before the key appeared are taken by the prefix of the name.
		$keys = array($ownKey => true);
		foreach($this->buildTrailingTails(self::WINDOWS_TWIN_TAIL_LENGTH) as $tail)
		{
			$keys[ObjectNameKey::of($windowsName . $tail)] = true;
		}
		$query = ObjectTable::query()
			->setSelect(array('ID', 'NAME'))
			->where('PARENT_ID', $folderId)
			->where('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->where(
				Query::filter()
					->logic('or')
					->whereIn('NAME_KEY', array_keys($keys))
					->where(
						Query::filter()
							->whereNull('NAME_KEY')
							->whereLike('NAME', addcslashes($windowsName, '\\%_') . '%')
					)
			)
		;
		$twinId = null;
		foreach($query->exec() as $row)
		{
			if($excludeId && (int)$row['ID'] === $excludeId)
			{
				continue;
			}
			$rivalName = (string)$row['NAME'];
			if(ObjectNameKey::of($rivalName) === $ownKey)
			{
				// The name itself is taken (a pair made elsewhere): the ordinary check of a busy name answers.
				return null;
			}
			if($twinId === null && ObjectNameKey::of(rtrim($rivalName, '. ')) === $windowsKey)
			{
				$twinId = (int)$row['ID'];
			}
		}

		return $twinId;
	}

	public function canReadObject(int $objectId): bool
	{
		$object = BaseObject::loadById($objectId);

		return $object !== null && $object->canRead($this->storage->getSecurityContext($this->userId));
	}

	public function canAddToFolder(int $folderId): bool
	{
		$folder = Folder::loadById($folderId);

		return $folder !== null && $folder->canAdd($this->storage->getSecurityContext($this->userId));
	}

	/**
	 * The tails of dots and spaces no longer than the given length, the empty one included.
	 *
	 * @return string[]
	 */
	private function buildTrailingTails(int $maxLength): array
	{
		$tails = array('');
		$level = array('');
		for($length = 1; $length <= $maxLength; $length++)
		{
			$next = array();
			foreach($level as $tail)
			{
				$next[] = $tail . '.';
				$next[] = $tail . ' ';
			}
			array_push($tails, ...$next);
			$level = $next;
		}

		return $tails;
	}

	public function isCorrectName($name, &$msg)
	{
		if(BaseObject::isValidValueForField('NAME', $name))
		{
			return true;
		}
		$msg = 'File/Directory name should not have ' . Path::INVALID_FILENAME_CHARS;

		return false;
	}

	public function getPublicLink(array $objectData)
	{
		if(!Configuration::isEnabledExternalLink())
		{
			$this->errorCollection[] = new Error(
				'External link is disabled',
				181556
			);

			return false;
		}

		/** @var File|Folder $object */
		$object = BaseObject::loadById($objectData['extra']['id']);
		if(!$object)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$objectData['extra']['id']}", 111606)));
			return '';
		}
		$securityContext = $this->storage->getSecurityContext($this->userId);
		$realObject = $object->getRealObject();
		if(!$realObject || !$object->canRead($securityContext) || !$realObject->canManageExternalLink($securityContext))
		{
			throw new AccessDeniedException;
		}

		$extModel = $this->externalLinkProvider->getForUse($object->getRealObjectId());

		if(!$extModel && !$this->externalLinkTariffProvider->isManualLinkCreationAllowed($object))
		{
			$this->errorCollection[] = new Error(
				'External link is disabled by tariff',
				181557
			);

			return false;
		}

		if(!$extModel)
		{
			$extModel = $object->getRealObject()->addExternalLink(array(
				'CREATED_BY' => $this->getUser()->getId(),
				'TYPE' => ExternalLinkTable::TYPE_MANUAL,
			));
		}
		if(!$extModel)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . ", addExternalLink", 121606)));
			$this->errorCollection->add($object->getErrors());

			return '';
		}

		return Driver::getInstance()->getUrlManager()->getCopyablePublicExternalLinkForConsumer(
			$extModel,
			UrlManager::PUBLIC_LINK_CONSUMER_UNMARKED_COPY,
			$object,
		);
	}

	public function lockFile(array $file)
	{
		if(!Configuration::isEnabledObjectLock())
		{
			$this->errorCollection[] = new Error(
				'Lock is disabled',
				181551
			);

			return false;
		}

		$fileId = $file['extra']['id'];
		/** @var File $file */
		$file = File::loadById($fileId);
		if(!$file)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$fileId}", 181606)));
			return false;
		}

		if(!$file->canLock($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		if(!$file->lock($this->getUser()->getId()))
		{
			$this->errorCollection[] = new Error(
				"Could not " . __METHOD__ . " by id {$fileId}",
				181552
			);
			$this->errorCollection->add($file->getErrors());

			return false;
		}

		return true;
	}

	public function unlockFile(array $file)
	{
		if(!Configuration::isEnabledObjectLock())
		{
			$this->errorCollection[] = new Error(
				'Lock is disabled',
				181551
			);

			return false;
		}

		$fileId = $file['extra']['id'];
		/** @var File $file */
		$file = File::loadById($fileId);
		if(!$file)
		{
			$this->errorCollection->add(array(new Error("Could not " . __METHOD__ . " by id {$fileId}", 181696)));
			return false;
		}

		if(!$file->canUnlock($this->storage->getSecurityContext($this->userId)))
		{
			throw new AccessDeniedException;
		}

		if(!$file->unlock($this->getUser()->getId()))
		{
			$this->errorCollection[] = new Error(
				"Could not " . __METHOD__ . " by id {$fileId}",
				181558
			);
			$this->errorCollection->add($file->getErrors());

			return false;
		}

		return true;
	}

	/**
	 * @return array|bool|\CUser
	 */
	protected function getUser()
	{
		global $USER;
		return $USER;
	}

	protected function getPathByObject(BaseObject $object)
	{
		return $this->getBreadcrumbs($object);
	}

	private function getBreadcrumbs(BaseObject $object)
	{
		$parentId = $object->isLink()? $object->getParentId() : $object->getRealObject()->getParentId();
		$realId = $object->isLink()? $object->getId() : $object->getRealObject()->getId();
		$isFile = $object instanceof File;
		if(isset($this->cacheBreadcrumbs[$parentId]))
		{
			if($isFile)
			{
				return $this->cacheBreadcrumbs[$parentId] . '/' . $object->getName();
			}
			$this->cacheBreadcrumbs[$realId] = $this->cacheBreadcrumbs[$parentId] . '/' . $object->getName();
			if($object->isLink())
			{
				$this->cacheBreadcrumbs[$object->getRealObject()->getId()] = $this->cacheBreadcrumbs[$realId];
			}
		}
		else
		{
			if($parentId == $this->storage->getRootObjectId())
			{
				$this->cacheBreadcrumbs[$realId] = '/' . $object->getName();
				if($object->isLink() && $object->getRealObject())
				{
					$this->cacheBreadcrumbs[$object->getRealObject()->getId()] = $this->cacheBreadcrumbs[$realId];
				}
				return $this->cacheBreadcrumbs[$realId];
			}

			$path = '';
			$parents = ObjectTable::getAncestors($realId, array('select' => array('ID', 'NAME', 'TYPE', 'CODE')));
			while($parent = $parents->fetch())
			{
				if($parent['CODE'] == Folder::CODE_FOR_UPLOADED_FILES)
				{
					//todo hack. CODE_FOR_UPLOADED_FILES
					return null;
				}
				if($this->storage->getRootObjectId() == $parent['ID'])
				{
					continue;
				}
				$path .= '/' . $parent['NAME'];
				if(!isset($this->cacheBreadcrumbs[$parent['ID']]))
				{
					$this->cacheBreadcrumbs[$parent['ID']] = $path;
				}
			}
			if(isset($this->cacheBreadcrumbs[$parentId]))
			{
				$this->cacheBreadcrumbs[$realId] = $this->cacheBreadcrumbs[$parentId];
				if($object->isLink())
				{
					$this->cacheBreadcrumbs[$object->getRealObject()->getId()] = $this->cacheBreadcrumbs[$realId];
				}
			}
			else
			{
				$this->cacheBreadcrumbs[$realId] = null;
			}
		}

		return $isFile? $this->cacheBreadcrumbs[$realId]  . '/' . $object->getName() : $this->cacheBreadcrumbs[$realId];
	}

	private function getUpdateDateTimeFromObject(BaseObject $object)
	{
		$dateTime = $object->getUpdateTime()?: $object->getCreateTime();
		if ($dateTime)
		{
			return $dateTime;
		}

		return $object->getSyncUpdateTime();
	}

	protected function formatFolderToResponse(Folder $folder)
	{
		if(empty($folder) || $folder->getName() == '')
		{
			return array();
		}

		$path = $this->getPathByObject($folder);
		if(!$path)
		{
			return array();
		}

		$this->loadSharedData();

		$dateTime = $this->getUpdateDateTimeFromObject($folder);
		$result = array(
			'id' => $this->generateId(array('FILE' => false, 'ID' => $folder->getId())),
			'isDirectory' => true,
			'isShared' => $this->isSharedObject($folder->getId()),
			'isSymlinkDirectory' => $folder instanceof FolderLink,
			'isDeleted' => $folder->isDeleted(),
			'storageId' => $this->getStringStorageId(),
			'path' => '/' . trim($path, '/'),
			'name' => (string)$folder->getName(),
			'version' => (string)$this->generateTimestamp($folder->getSyncUpdateTime()->getTimestamp()),
			'originalTimestamp' => (string)$this->generateTimestamp($dateTime->getTimestamp()),
			'extra' => array(
				'id' => (string)$folder->getId(),
				'iblockId' => (string)$folder->getStorageId(),
				'sectionId' => (string)$folder->getParentId(),
				'linkSectionId' => (string)($folder->isLink()? $folder->getRealObjectId() : ''),
				'rootSectionId' => (string)$this->storage->getRootObjectId(),
				'name' => (string)$folder->getName(),
			),
			'permission' => 'W',
			'createdBy' => (string)$folder->getCreatedBy(),
			'modifiedBy' => (string)$folder->getUpdatedBy(),
		);
		if($this->storage->getRootObjectId() != $folder->getParentId())
		{
			$result['parentId'] = $this->generateId(array('FILE' => false, 'ID' => $folder->getParentId()));
		}

		return $result;
	}

	protected function formatFileToResponse(File $file)
	{
		if(empty($file) || $file->getName() == '')
		{
			return array();
		}

		$path = $this->getPathByObject($file);
		if(!$path)
		{
			return array();
		}

		$this->loadSharedData();

		$dateTime = $this->getUpdateDateTimeFromObject($file);
		$result = array(
			'id' => $this->generateId(array('FILE' => true, 'ID' => $file->getId())),
			'isDirectory' => false,
			'isShared' => $this->isSharedObject($file->getId()),
			'isSymlinkFile' => $file->isLink(),
			'isDeleted' => $file->isDeleted(),
			'storageId' => $this->getStringStorageId(),
			'path' => '/' . trim($path, '/'),
			'name' => (string)$file->getName(),
			'revision' => $file->getFileId(),
			'etag' => $file->getEtag()?: null,
			'version' => (string)$this->generateTimestamp($file->getSyncUpdateTime()->getTimestamp()),
			'originalTimestamp' => (string)$this->generateTimestamp($dateTime->getTimestamp()),
			'extra' => array(
				'id' => (string)$file->getId(),
				'iblockId' => (string)$file->getStorageId(),
				'sectionId' => (string)$file->getParentId(),
				'rootSectionId' => (string)$this->storage->getRootObjectId(),
				'name' => (string)$file->getName(),
			),
			'size' => (string)$file->getSize(),
			'permission' => 'W',
			'createdBy' => (string)$file->getCreatedBy(),
			'modifiedBy' => (string)$file->getUpdatedBy(),
		);
		if($this->storage->getRootObjectId() != $file->getParentId())
		{
			$result['parentId'] = $this->generateId(array('FILE' => false, 'ID' => $file->getParentId()));
		}

		if($this->isEnabledObjectLock)
		{
			$lock = $file->getLock();
			if($lock)
			{
				$result['lock'] = array(
					'createdBy' => (string)$lock->getCreatedBy(),
					'createTimestamp' => (string)$this->generateTimestamp($lock->getCreateTime()->getTimestamp()),
					'canUnlock' => $lock->canUnlock($this->getUser()->getId()),
				);
			}
		}

		return $result;
	}

	protected function generateTimestamp($date)
	{
		return $this->convertToExternalVersion($date);
	}

	public function convertFromExternalVersion($version)
	{
		if(mb_substr($version, -3, 3) === '000')
		{
			return mb_substr($version, 0, -3);
		}
		return $version;
	}

	public function convertToExternalVersion($version)
	{
		return ((string)$version) . '000';
	}
}
