<?php

namespace Bitrix\Disk\Internal\Service\Archive;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\ZipNginx\Archive;

class ArchiveDownloadAccessChecker
{
	private const BATCH_SIZE = 500;

	/**
	 * @param array<int, BaseObject> $objects
	 * @param callable(BaseObject): ?SecurityContext $securityContextResolver
	 */
	public function canDownloadObjects(
		array $objects,
		callable $securityContextResolver,
		?int $fileLimit = null,
		bool $shouldCheckDescendants = true,
		bool $shouldUseRightsCheck = true,
		bool $shouldFollowFolderLinks = false,
		bool $shouldPreloadSelectedObjects = true,
	): bool
	{
		return $this->inspectObjects(
			objects: $objects,
			securityContextResolver: $securityContextResolver,
			fileLimit: $fileLimit,
			shouldCheckDescendants: $shouldCheckDescendants,
			shouldUseRightsCheck: $shouldUseRightsCheck,
			shouldFollowFolderLinks: $shouldFollowFolderLinks,
			shouldPreloadSelectedObjects: $shouldPreloadSelectedObjects,
		)->allowed;
	}

	/**
	 * An object closed for download is left out of the archive with all its files instead of refusing the archive;
	 * an unreadable descendant still refuses it.
	 *
	 * @param array<int, BaseObject> $objects
	 * @param callable(BaseObject): ?SecurityContext $securityContextResolver
	 */
	public function inspectObjects(
		array $objects,
		callable $securityContextResolver,
		?int $fileLimit = null,
		bool $shouldCheckDescendants = true,
		bool $shouldUseRightsCheck = true,
		bool $shouldFollowFolderLinks = false,
		bool $shouldPreloadSelectedObjects = true,
	): ArchiveDownloadVerdict
	{
		$objectGroups = $this->groupObjectsBySecurityContext($objects, $securityContextResolver);
		if ($objectGroups === null)
		{
			return new ArchiveDownloadVerdict(false);
		}

		$fileCount = 0;
		$fileLimit ??= Archive::getMaxFilesInArchive();
		$skippedFileCount = 0;
		$hasForbidden = false;

		foreach ($objectGroups as $objectGroup)
		{
			$securityContext = $objectGroup['securityContext'];
			$groupObjects = $objectGroup['objects'];

			if ($shouldPreloadSelectedObjects && $securityContext instanceof DiskSecurityContext)
			{
				$securityContext->preloadOperationsForObjects($groupObjects);
			}

			$folders = [];
			$forbiddenFolders = [];

			foreach ($groupObjects as $object)
			{
				$canDownload = $object->canDownload($securityContext);

				if ($object instanceof File)
				{
					if (!$canDownload)
					{
						$hasForbidden = true;
						$skippedFileCount++;

						continue;
					}

					$fileCount++;
					if ($fileCount > $fileLimit)
					{
						return new ArchiveDownloadVerdict(false, $skippedFileCount);
					}
				}

				if ($object instanceof Folder)
				{
					if ($canDownload)
					{
						$folders[] = $object;
					}
					else
					{
						$hasForbidden = true;
						$forbiddenFolders[] = $object;
					}
				}
			}

			if ($shouldCheckDescendants && !empty($forbiddenFolders))
			{
				$skippedFileCount += count($this->getDescendantFileIds(
					$this->getFolderIds($forbiddenFolders, $shouldFollowFolderLinks),
					$securityContext,
					$shouldUseRightsCheck,
				));
			}

			if ($shouldCheckDescendants)
			{
				$descendantsVerdict = $this->inspectFoldersDescendants(
					folders: $folders,
					securityContext: $securityContext,
					fileCount: $fileCount,
					fileLimit: $fileLimit,
					shouldUseRightsCheck: $shouldUseRightsCheck,
					shouldFollowFolderLinks: $shouldFollowFolderLinks,
				);
				$skippedFileCount += $descendantsVerdict->skippedFileCount;
				$hasForbidden = $hasForbidden || $descendantsVerdict->skippedFileCount > 0;

				// Nothing to download among these descendants is decided over the whole selection below.
				if (!$descendantsVerdict->allowed && !$descendantsVerdict->isEverythingForbidden)
				{
					return new ArchiveDownloadVerdict(false, $skippedFileCount);
				}
			}
		}

		return $this->createVerdict($fileCount, $skippedFileCount, $hasForbidden);
	}

	/**
	 * @param array<int, Folder> $folders
	 */
	public function canDownloadFoldersDescendants(
		array $folders,
		SecurityContext $securityContext,
		int &$fileCount = 0,
		?int $fileLimit = null,
		bool $shouldUseRightsCheck = true,
		bool $shouldFollowFolderLinks = false,
	): bool
	{
		return $this->inspectFoldersDescendants(
			folders: $folders,
			securityContext: $securityContext,
			fileCount: $fileCount,
			fileLimit: $fileLimit,
			shouldUseRightsCheck: $shouldUseRightsCheck,
			shouldFollowFolderLinks: $shouldFollowFolderLinks,
		)->allowed;
	}

	/**
	 * @param array<int, Folder> $folders
	 */
	public function inspectFoldersDescendants(
		array $folders,
		SecurityContext $securityContext,
		int &$fileCount = 0,
		?int $fileLimit = null,
		bool $shouldUseRightsCheck = true,
		bool $shouldFollowFolderLinks = false,
	): ArchiveDownloadVerdict
	{
		$scan = $this->scanFoldersDescendants(
			folders: $folders,
			securityContext: $securityContext,
			fileCount: $fileCount,
			fileLimit: $fileLimit ?? Archive::getMaxFilesInArchive(),
			shouldUseRightsCheck: $shouldUseRightsCheck,
			shouldFollowFolderLinks: $shouldFollowFolderLinks,
		);

		if (!$scan['allowed'])
		{
			return new ArchiveDownloadVerdict(false, $scan['skipped']);
		}

		return $this->createVerdict($fileCount, $scan['skipped'], $scan['hasForbidden']);
	}

	private function createVerdict(int $fileCount, int $skippedFileCount, bool $hasForbidden): ArchiveDownloadVerdict
	{
		if ($hasForbidden && $fileCount === 0)
		{
			return new ArchiveDownloadVerdict(false, $skippedFileCount, true);
		}

		return new ArchiveDownloadVerdict(true, $skippedFileCount);
	}

	/**
	 * @param array<int, Folder> $folders
	 * @return array{allowed: bool, skipped: int, hasForbidden: bool}
	 */
	private function scanFoldersDescendants(
		array $folders,
		SecurityContext $securityContext,
		int &$fileCount,
		int $fileLimit,
		bool $shouldUseRightsCheck,
		bool $shouldFollowFolderLinks,
	): array
	{
		$state = [
			'downloadableFileIds' => [],
			'skippedFileIds' => [],
			'forbiddenFolderIds' => [],
		];

		$folderIds = $this->getFolderIds($folders, $shouldFollowFolderLinks);
		if (empty($folderIds))
		{
			return ['allowed' => true, 'skipped' => 0, 'hasForbidden' => false];
		}

		$folderIdMap = array_fill_keys($folderIds, true);
		$pendingFolderIds = $folderIds;
		$pendingFolderIdOffset = 0;
		$processedObjectIds = [];
		$batch = [];
		$isAllowed = true;

		while ($isAllowed && $pendingFolderIdOffset < count($pendingFolderIds))
		{
			$currentFolderIds = array_slice($pendingFolderIds, $pendingFolderIdOffset, self::BATCH_SIZE);
			$pendingFolderIdOffset += count($currentFolderIds);

			foreach ($this->getDescendantRows($currentFolderIds, $securityContext, $shouldUseRightsCheck) as $row)
			{
				$objectId = (int)($row['ID'] ?? 0);
				if ($objectId <= 0 || isset($folderIdMap[$objectId]) || isset($processedObjectIds[$objectId]))
				{
					continue;
				}

				$processedObjectIds[$objectId] = true;
				$objectType = (int)($row['TYPE'] ?? 0);

				if ($shouldFollowFolderLinks && $objectType === ObjectTable::TYPE_FOLDER)
				{
					$realObjectId = (int)($row['REAL_OBJECT_ID'] ?? 0);

					if ($realObjectId > 0 && $realObjectId !== $objectId && !isset($folderIdMap[$realObjectId]))
					{
						$folderIdMap[$realObjectId] = true;
						$pendingFolderIds[] = $realObjectId;
					}
				}

				$batch[] = $row;
				if (count($batch) >= $this->getBatchSize())
				{
					$isAllowed = $this->scanRows(
						rows: $batch,
						securityContext: $securityContext,
						shouldFollowFolderLinks: $shouldFollowFolderLinks,
						state: $state,
						fileCount: $fileCount,
						fileLimit: $fileLimit,
					);
					$batch = [];

					if (!$isAllowed)
					{
						break;
					}
				}
			}
		}

		if ($isAllowed && !empty($batch))
		{
			$isAllowed = $this->scanRows(
				rows: $batch,
				securityContext: $securityContext,
				shouldFollowFolderLinks: $shouldFollowFolderLinks,
				state: $state,
				fileCount: $fileCount,
				fileLimit: $fileLimit,
			);
		}

		if ($isAllowed && !empty($state['forbiddenFolderIds']))
		{
			// A file inside a folder closed for download stays out of the archive whatever its own rights say.
			$subtreeFileIds = $this->getDescendantFileIds(
				array_keys($state['forbiddenFolderIds']),
				$securityContext,
				$shouldUseRightsCheck,
			);
			foreach ($subtreeFileIds as $fileId)
			{
				if (isset($state['downloadableFileIds'][$fileId]))
				{
					unset($state['downloadableFileIds'][$fileId]);
					$fileCount--;
				}
				$state['skippedFileIds'][$fileId] = true;
			}
		}

		return [
			'allowed' => $isAllowed,
			'skipped' => count($state['skippedFileIds']),
			'hasForbidden' => !empty($state['skippedFileIds']),
		];
	}

	/**
	 * @param array<int, int> $folderIds
	 * @return array<int, int>
	 */
	private function getDescendantFileIds(
		array $folderIds,
		SecurityContext $securityContext,
		bool $shouldUseRightsCheck,
	): array
	{
		if (empty($folderIds))
		{
			return [];
		}

		$fileIds = [];
		foreach ($this->getDescendantRows($folderIds, $securityContext, $shouldUseRightsCheck) as $row)
		{
			$objectId = (int)($row['ID'] ?? 0);
			if ($objectId > 0 && (int)($row['TYPE'] ?? 0) === ObjectTable::TYPE_FILE)
			{
				$fileIds[$objectId] = $objectId;
			}
		}

		return array_values($fileIds);
	}

	/**
	 * @param array<int, BaseObject> $objects
	 * @param callable(BaseObject): ?SecurityContext $securityContextResolver
	 * @return array<int, array{securityContext: SecurityContext, objects: array<int, BaseObject>}>|null
	 */
	private function groupObjectsBySecurityContext(array $objects, callable $securityContextResolver): ?array
	{
		$objectGroups = [];

		foreach ($objects as $object)
		{
			if (!$object instanceof BaseObject)
			{
				return null;
			}

			$securityContext = $securityContextResolver($object);
			if (!$securityContext instanceof SecurityContext)
			{
				return null;
			}

			$securityContextKey = DownloadAccess::getSecurityContextGroupKey($object, $securityContext);
			$objectGroups[$securityContextKey]['securityContext'] ??= $securityContext;
			$objectGroups[$securityContextKey]['objects'][] = $object;
		}

		return $objectGroups;
	}

	/**
	 * @param array<int, Folder> $folders
	 * @return array<int, int>
	 */
	private function getFolderIds(array $folders, bool $shouldFollowFolderLinks): array
	{
		$folderIds = [];

		foreach ($folders as $folder)
		{
			if (!$folder instanceof Folder)
			{
				continue;
			}

			$folderId = (int)(
				$shouldFollowFolderLinks
					? $folder->getRealObjectId()
					: $folder->getId()
			);
			if ($folderId > 0)
			{
				$folderIds[] = $folderId;
			}
		}

		return array_values(array_unique($folderIds));
	}

	/**
	 * @param array<int, int> $folderIds
	 * @return iterable<int, array<string, mixed>>
	 */
	protected function getDescendantRows(
		array $folderIds,
		SecurityContext $securityContext,
		bool $shouldUseRightsCheck,
	): iterable
	{
		foreach (array_chunk($folderIds, self::BATCH_SIZE) as $folderIdBatch)
		{
			$parameters = [
				'select' => ['ID', 'REAL_OBJECT_ID', 'TYPE', 'CREATED_BY'],
				'filter' => [
					'@PATH_CHILD.PARENT_ID' => $folderIdBatch,
					'DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
				],
			];

			if ($shouldUseRightsCheck)
			{
				$parameters
					= Driver::getInstance()
						->getRightsManager()
						->addRightsCheck(
							securityContext: $securityContext,
							parameters: $parameters,
							specificColumns: ['ID', 'CREATED_BY'],
						)
				;
			}

			$query = ObjectTable::getList($parameters);
			while ($row = $query->fetch())
			{
				yield $row;
			}
		}
	}

	/**
	 * Keeps the read check: a guest may pass canDownload() by an external link yet never reads a descendant.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @param array<string, array<int, true>> $state downloadableFileIds, skippedFileIds, forbiddenFolderIds
	 */
	private function scanRows(
		array $rows,
		SecurityContext $securityContext,
		bool $shouldFollowFolderLinks,
		array &$state,
		int &$fileCount,
		int $fileLimit,
	): bool
	{
		$realObjectIds = [];
		$objectTypes = [];

		foreach ($rows as $row)
		{
			$objectId = (int)($row['ID'] ?? 0);
			if ($objectId > 0)
			{
				$realObjectIds[$objectId] = $shouldFollowFolderLinks ? (int)($row['REAL_OBJECT_ID'] ?? 0) : $objectId;
				$objectTypes[$objectId] = (int)($row['TYPE'] ?? 0);
			}
		}

		if ($securityContext instanceof DiskSecurityContext)
		{
			$securityContext->preloadOperationsForObjectIds(
				array_values(array_unique([...array_keys($realObjectIds), ...array_filter($realObjectIds)])),
			);
		}

		foreach ($realObjectIds as $objectId => $realObjectId)
		{
			if (!$securityContext->canRead($objectId))
			{
				return false;
			}

			// The rights on a link say nothing of its target, as long as the target itself is readable.
			$isLinkTargetReadable
				= $realObjectId > 0
				&& $realObjectId !== $objectId
				&& $securityContext->canRead($realObjectId)
			;
			$canDownload = $securityContext->canDownload($isLinkTargetReadable ? $realObjectId : $objectId);
			$isFile = $objectTypes[$objectId] === ObjectTable::TYPE_FILE;

			if (!$canDownload)
			{
				if ($isFile)
				{
					$state['skippedFileIds'][$objectId] = true;
				}
				else
				{
					$state['forbiddenFolderIds'][$realObjectId > 0 ? $realObjectId : $objectId] = true;
				}

				continue;
			}

			if ($isFile)
			{
				$state['downloadableFileIds'][$objectId] = true;
				$fileCount++;
				if ($fileCount > $fileLimit)
				{
					return false;
				}
			}
		}

		return true;
	}

	protected function getBatchSize(): int
	{
		return self::BATCH_SIZE;
	}
}
