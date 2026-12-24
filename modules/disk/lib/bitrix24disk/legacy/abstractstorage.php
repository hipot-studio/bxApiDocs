<?php

namespace Bitrix\Disk\Bitrix24Disk\Legacy;

use Bitrix\Disk\Bitrix24Disk\PageState;
use Bitrix\Disk\Bitrix24Disk\TmpFile;
use Bitrix\Disk\Internal\Service\SyncConflict\SyncConflictMark;

abstract class AbstractStorage
{
	/** @var array|string|null */
	protected $storageId = null;
	/** @var array|null */
	protected $storageExtra = null;

	/**
	 * @return string
	 */
	abstract public function getStorageClassName();

	/**
	 * @return array|null|string
	 */
	public function getStorageId()
	{
		return $this->storageId;
	}

	/**
	 * @param $storageId
	 * @return $this
	 */
	public function setStorageId($storageId)
	{
		$this->storageId = $storageId;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getStringStorageId()
	{
		//todo may in $this->setStorageId() use array_filter...
		//remove null values from storageId
		return implode('|', array_filter($this->getStorageId()));
	}

	/**
	 * @param array|null $storageExtra
	 * @return $this
	 */
	public function setStorageExtra($storageExtra)
	{
		$this->storageExtra = $storageExtra;

		return $this;
	}

	/**
	 * @return array|null
	 */
	public function getStorageExtra()
	{
		return $this->storageExtra;
	}

	abstract public function parseStorageExtra(array $source);

	abstract public function parseElementExtra(array $source);

	/**
	 * @param array $element
	 * @return string
	 */
	abstract public function generateId(array $element);

	/**
	 * @param int            $version
	 * @param PageState|null $pageState
	 * @param PageState      $nextPageState
	 * @return array
	 */
	abstract public function getSnapshot($version = 0, PageState $pageState = null, PageState &$nextPageState = null);

	/**
	 * @param       $id
	 * @param array $extra
	 * @param bool  $skipCheckId
	 * @return array|boolean
	 */
	abstract public function getFile($id, array $extra, $skipCheckId = false);

	/**
	 * @param       $id
	 * @param array $extra
	 * @param bool  $skipCheckId
	 * @return array|boolean
	 */
	abstract public function getDirectory($id, array $extra, $skipCheckId = false);

	/**
	 * @param $file
	 * @return boolean
	 */
	abstract public function sendFile($file);

	/**
	 * @param       $name
	 * @param       $parentDirectoryId
	 * @param array $data
	 * @return array|bool
	 */
	abstract public function addDirectory($name, $parentDirectoryId, array $data = array());

	/**
	 * @param $name
	 * @param $targetDirectoryId
	 * @param $newParentDirectoryId
	 * @internal param $parentDirectoryId
	 * @return array|bool
	 */
	abstract public function moveDirectory($name, $targetDirectoryId, $newParentDirectoryId);
	abstract public function renameDirectory($name, $targetDirectoryId, $parentDirectoryId);

	/**
	 * @param $name
	 * @param $targetElementId
	 * @param $newParentDirectoryId
	 * @internal param $parentDirectoryId
	 * @return array|bool
	 */
	abstract public function moveFile($name, $targetElementId, $newParentDirectoryId);
	abstract public function renameFile($name, $targetElementId, $parentDirectoryId);

	/**
	 * @param                $name
	 * @param                $targetDirectoryId
	 * @param TmpFile        $tmpFile
	 * @param array          $data
	 * @return array|bool
	 */
	abstract public function addFile($name, $targetDirectoryId, TmpFile $tmpFile, array $data = array());

	/**
	 * @param                $name
	 * @param                $targetElementId
	 * @param TmpFile        $tmpFile
	 * @param array          $data
	 * @return array|bool
	 */
	abstract public function updateFile($name, $targetElementId, TmpFile $tmpFile, array $data = array());
	abstract public function deleteFile($file);
	abstract public function deleteDirectory($directory);
	abstract public function getVersionDelete($element);
	abstract public function isUnique($name, $targetDirectoryId, &$opponentId = null, ?int $excludeId = null);
	abstract public function isCorrectName($name, &$msg);

	abstract public function getPublicLink(array $objectData);

	/**
	 * Tells whether the id a client sent names the object of the extra it sent. Only the last part of the id
	 * is compared: the part of the storage is built from the extra of the storage a client keeps and may come
	 * from another root of it.
	 *
	 * @param mixed $id The id a client sent.
	 * @param array $extra The parsed extra of the element.
	 * @param bool $isDirectory Whether the element is a folder.
	 * @return bool
	 */
	public function isIdOfElement($id, array $extra, bool $isDirectory): bool
	{
		if(!is_string($id) || $id === '' || empty($extra['id']))
		{
			return false;
		}

		$position = strrpos($id, '|');
		$ownPart = $position === false ? $id : substr($id, $position + 1);

		return $ownPart === ($isDirectory ? 's' : 'f') . (int)$extra['id'];
	}

	/**
	 * @param $a
	 * @param $b
	 * @return int (1, -1, 0)
	 */
	public function compareVersion($a , $b)
	{
		$a = str_pad($a, mb_strlen($b), '0', STR_PAD_LEFT);
		$b = str_pad($b, mb_strlen($a), '0', STR_PAD_LEFT);

		return strcmp($a, $b);
	}

	/**
	 * Returns the id of the root folder of the storage, or null if the backend does not know it.
	 *
	 * @return int|null
	 */
	public function getRootFolderId()
	{
		return null;
	}

	/**
	 * Tells whether the content of the file was changed after the given version of the client.
	 * A backend that cannot tell answers that it was: the save is then judged by the version alone.
	 *
	 * @param array $file The file as the backend formats it.
	 * @param string $version The version the client sent.
	 * @return bool
	 */
	public function isContentChangedAfter(array $file, $version)
	{
		return true;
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
		return false;
	}

	/**
	 * Tells whether a real conflict of a save may be settled by a new version of the file instead of a copy.
	 * A backend that cannot tell answers that it may not: the client gets old_version.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return bool
	 */
	public function canWriteConflictVersion(array $file): bool
	{
		return false;
	}

	/**
	 * The mark of the version a real conflict is settled by, or null if it may not be settled so.
	 *
	 * @param array $file The file as the backend formats it.
	 * @param string $clientVersion The version the client based its save on.
	 * @param string|null $deviceName The device the client runs on, if it tells it.
	 * @return SyncConflictMark|null
	 */
	public function buildSyncConflictMark(array $file, string $clientVersion, ?string $deviceName): ?SyncConflictMark
	{
		return null;
	}

	/**
	 * Finishes a save written as a conflict version and returns the conflict for the answer to the client.
	 *
	 * @param array $file The file as the backend formats it after the write.
	 * @return array
	 */
	public function completeConflictVersionSave(array $file): array
	{
		return array();
	}

	/**
	 * Remembers that the client is about to upload its change of a real conflict as a copy of the file,
	 * since the conflict could not be settled by a version of it.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return void
	 */
	public function expectConflictCopy(array $file): void
	{
	}

	/**
	 * Links a new file to the original it is the expected conflict copy of and tells of it.
	 *
	 * @param array $file The new file as the backend formats it.
	 * @return void
	 */
	public function linkConflictCopy(array $file): void
	{
	}

	/**
	 * Tells whether another user holds an exclusive lock of the file.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return bool
	 */
	public function isLockedByAnother(array $file)
	{
		return false;
	}

	/**
	 * Tells whether the user may read the object.
	 */
	public function canReadObject(int $objectId): bool
	{
		return false;
	}

	/**
	 * Tells whether the user may add objects to the folder.
	 */
	public function canAddToFolder(int $folderId): bool
	{
		return false;
	}

	/**
	 * Finds an object of the folder whose name is the same as the given one on Windows only.
	 *
	 * @param string $name The name to be taken.
	 * @param int $folderId The folder.
	 * @param int|null $excludeId The object being renamed or moved.
	 * @return int|null
	 */
	public function findWindowsNameTwinId(string $name, int $folderId, ?int $excludeId = null): ?int
	{
		return null;
	}

	/**
	 * Finishes a save of the content the file already holds and returns the card of the file.
	 *
	 * @param array $file The file as the backend formats it.
	 * @return array
	 */
	public function completeSameContentSave(array $file)
	{
		return $file;
	}
}