<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Sharing;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\FolderLink;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\Storage;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

/**
 * A folder connected to a storage of a user covers the folders inside it: they are already seen there under it.
 * Connecting such a folder once more gives the same object a second path (task 795758), and the desktop client
 * syncing the storage takes the copy on the second path for another object.
 *
 * A link covers only what the user sees through it: the real folder of the link and every folder down to the one
 * covered must be readable, otherwise the second link is the only way to the folder and is kept.
 *
 * An instance keeps the paths it has read and the candidates preloaded for many users: one instance serves
 * the checks of one share.
 */
final class FolderLinkCoverage
{
	/** @var array<int, array<int, int>> objectId => depth => ancestorId */
	private array $ancestorCache = [];
	/** @var array<int, array<int, array<int, int>>> realFolderId => userId => [linkId => depth], by link id */
	private array $preloadedCandidates = [];
	/** @var array<int, array<int, string[]|null>> outer real folder id => folder id => names inside the link */
	private array $namesInsideCache = [];

	/**
	 * @return FolderLink|null The link of the storage with the earliest id whose real folder holds the folder.
	 */
	public function findCoveringLink(
		Storage $userStorage,
		int $realFolderId,
		SecurityContext $securityContext,
	): ?FolderLink
	{
		if ($realFolderId <= 0)
		{
			return null;
		}

		$depthByLinkId = $this->getPreloadedCandidates($userStorage, $realFolderId)
			?? $this->selectCandidates((int)$userStorage->getId(), $realFolderId)
		;
		if (!$depthByLinkId)
		{
			return null;
		}

		$ancestorIdByDepth = $this->getAncestorIdByDepth([$realFolderId])[$realFolderId] ?? [];
		$deepest = max($depthByLinkId);
		$this->preloadRead(
			array_filter($ancestorIdByDepth, static fn(int $depth) => $depth <= $deepest, ARRAY_FILTER_USE_KEY),
			$securityContext,
		);
		foreach ($depthByLinkId as $linkId => $depth)
		{
			if ($this->isSeenThrough($ancestorIdByDepth, $depth, $securityContext))
			{
				$link = FolderLink::loadById($linkId);
				if ($link instanceof FolderLink)
				{
					return $link;
				}
			}
		}

		return null;
	}

	/**
	 * Reads at once the links of the users that may cover the folder, so the checks of a share given to many
	 * users (a department) cost no query each. A user without such links needs no check of rights at all.
	 *
	 * @param int[] $userIds
	 */
	public function preloadCoveringCandidatesForUsers(int $realFolderId, array $userIds): void
	{
		$userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn(int $id) => $id > 0)));
		if ($realFolderId <= 0 || !$userIds)
		{
			return;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$entityType = $helper->forSql(ProxyType\User::class);
		$moduleId = $helper->forSql(Driver::INTERNAL_MODULE_ID);
		// ENTITY_ID is a string column: the values are compared as strings on every database
		$entityIds = implode(',', array_map(static fn(int $id): string => "'{$id}'", $userIds));
		$typeFolder = ObjectTable::TYPE_FOLDER;
		$deletedTypeNone = ObjectTable::DELETED_TYPE_NONE;
		$rows = $connection->query("
			SELECT s.ENTITY_ID, link.ID, p.DEPTH_LEVEL
			FROM b_disk_object_path p
			INNER JOIN b_disk_object link ON link.REAL_OBJECT_ID = p.PARENT_ID
			INNER JOIN b_disk_storage s ON s.ID = link.STORAGE_ID
			WHERE p.OBJECT_ID = {$realFolderId}
				AND p.DEPTH_LEVEL > 0
				AND s.MODULE_ID = '{$moduleId}'
				AND s.ENTITY_TYPE = '{$entityType}'
				AND s.ENTITY_ID IN ({$entityIds})
				AND link.ID <> link.REAL_OBJECT_ID
				AND link.TYPE = {$typeFolder}
				AND link.DELETED_TYPE = {$deletedTypeNone}
			ORDER BY link.ID
		");

		$candidates = array_fill_keys($userIds, []);
		foreach ($rows as $row)
		{
			$candidates[(int)$row['ENTITY_ID']][(int)$row['ID']] = (int)$row['DEPTH_LEVEL'];
		}
		foreach ($candidates as $userId => $depthByLinkId)
		{
			$this->preloadedCandidates[$realFolderId][$userId] = $depthByLinkId;
		}
	}

	/**
	 * Links of a storage left out of the snapshot because of the link: called before the link and the rights its
	 * share gave are gone, the result goes to bringBackLinksCoveredBy() after the deletion.
	 *
	 * @param int $realFolderId The real folder of the link.
	 * @return int[] Ids of the other links of the storage covered while the link is there.
	 */
	public function findLinksCoveredWith(
		int $storageId,
		int $linkId,
		int $realFolderId,
		SecurityContext $securityContext,
	): array
	{
		if ($storageId <= 0 || $linkId <= 0 || $realFolderId <= 0)
		{
			return [];
		}

		$realObjectIdByLinkId = $this->selectForeignLinksOfStorage($storageId);
		unset($realObjectIdByLinkId[$linkId]);
		if (!$realObjectIdByLinkId)
		{
			return [];
		}

		$covered = $this->findCoveredLinkIds($realObjectIdByLinkId + [$linkId => $realFolderId], $securityContext);

		return array_values(array_filter($covered, static fn(int $id): bool => $id !== $linkId));
	}

	/**
	 * Links of a storage left out of the snapshot under the deleted link come back to the desktop client: those
	 * covered before the deletion and not covered now. The client keeps no copy of them, and their rows are
	 * older than the version of the client: the sync mark of such a link is moved to now, and the snapshots give
	 * the whole subtree of a link marked later than the version. Its date of creation stays.
	 *
	 * @param int[] $coveredBefore Result of findLinksCoveredWith() taken before the deletion.
	 * @param SecurityContext $securityContext Rights of the user after the deletion.
	 * @return int[] Ids of the links brought back.
	 */
	public function bringBackLinksCoveredBy(
		int $storageId,
		int $linkId,
		array $coveredBefore,
		SecurityContext $securityContext,
	): array
	{
		if ($storageId <= 0 || !$coveredBefore)
		{
			return [];
		}

		$realObjectIdByLinkId = $this->selectForeignLinksOfStorage($storageId);
		unset($realObjectIdByLinkId[$linkId]);
		$coveredNow = array_flip($this->findCoveredLinkIds($realObjectIdByLinkId, $securityContext));
		$ids = [];
		foreach ($coveredBefore as $coveredId)
		{
			$coveredId = (int)$coveredId;
			if ($coveredId !== $linkId && isset($realObjectIdByLinkId[$coveredId]) && !isset($coveredNow[$coveredId]))
			{
				$ids[] = $coveredId;
			}
		}

		$this->touchLinks($ids);

		return $ids;
	}

	/**
	 * A folder moved inside its storage may leave the folder of a link covering a link to it, and a link covered
	 * so far comes back to the desktop client. The links to the moved folder and to the folders inside it are
	 * marked as changed, their trees are built anew.
	 *
	 * @return int[] Ids of the storages holding such links.
	 */
	public function touchLinksToSubtreeOf(int $folderId): array
	{
		if ($folderId <= 0)
		{
			return [];
		}

		$typeFolder = ObjectTable::TYPE_FOLDER;
		$deletedTypeNone = ObjectTable::DELETED_TYPE_NONE;
		$rows = Application::getConnection()->query("
			SELECT lnk.ID, lnk.STORAGE_ID
			FROM b_disk_object_path p
			INNER JOIN b_disk_object lnk ON lnk.REAL_OBJECT_ID = p.OBJECT_ID
			WHERE p.PARENT_ID = {$folderId}
				AND lnk.ID <> lnk.REAL_OBJECT_ID
				AND lnk.TYPE = {$typeFolder}
				AND lnk.DELETED_TYPE = {$deletedTypeNone}
		");
		$ids = $storageIds = [];
		foreach ($rows as $row)
		{
			$ids[] = (int)$row['ID'];
			$storageIds[(int)$row['STORAGE_ID']] = (int)$row['STORAGE_ID'];
		}
		$this->touchLinks($ids);

		return array_values($storageIds);
	}

	/**
	 * @param array<int, int> $realObjectIdByLinkId Links of one storage.
	 * @return int[] Ids of the links covered by another link of the same set: their real folder lies inside the
	 *     real folder of the other one, or it is the real folder of a link with a lower id.
	 */
	public function findCoveredLinkIds(array $realObjectIdByLinkId, SecurityContext $securityContext): array
	{
		if (count($realObjectIdByLinkId) < 2)
		{
			return [];
		}

		$covered = [];
		$firstLinkIdByRealId = [];
		ksort($realObjectIdByLinkId);
		foreach ($realObjectIdByLinkId as $linkId => $realId)
		{
			if (isset($firstLinkIdByRealId[$realId]))
			{
				$covered[(int)$linkId] = true;

				continue;
			}
			$firstLinkIdByRealId[$realId] = (int)$linkId;
		}

		$realIds = array_map('intval', array_keys($firstLinkIdByRealId));
		$ancestorIdByDepthOfReal = $this->getAncestorIdByDepth($realIds);
		$realIdSet = array_flip($realIds);

		// the depth of the outermost link above each folder: the rights are read at once down to it
		$coveringDepthByRealId = [];
		$idsToRead = [];
		foreach ($ancestorIdByDepthOfReal as $realId => $ancestorIdByDepth)
		{
			foreach ($ancestorIdByDepth as $depth => $ancestorId)
			{
				if (isset($realIdSet[$ancestorId]))
				{
					$coveringDepthByRealId[$realId] = max($coveringDepthByRealId[$realId] ?? 0, $depth);
				}
			}
			if (isset($coveringDepthByRealId[$realId]))
			{
				$idsToRead[] = $realId;
				foreach ($ancestorIdByDepth as $depth => $ancestorId)
				{
					if ($depth <= $coveringDepthByRealId[$realId])
					{
						$idsToRead[] = $ancestorId;
					}
				}
			}
		}
		$this->preloadRead($idsToRead, $securityContext);

		foreach ($coveringDepthByRealId as $realId => $_)
		{
			// the folder of the link itself unread, its link is the only way to what the user reads inside it
			if (!$securityContext->canRead($realId))
			{
				continue;
			}
			$ancestorIdByDepth = $ancestorIdByDepthOfReal[$realId];
			ksort($ancestorIdByDepth);
			foreach ($ancestorIdByDepth as $depth => $ancestorId)
			{
				if (!isset($realIdSet[$ancestorId]))
				{
					continue;
				}
				if ($this->isSeenThrough($ancestorIdByDepth, $depth, $securityContext))
				{
					$covered[$firstLinkIdByRealId[$realId]] = true;

					break;
				}
			}
		}

		$coveredIds = array_keys($covered);
		sort($coveredIds);

		return $coveredIds;
	}

	/**
	 * Names of the folders from the one below the real folder of the covering link down to the folder itself:
	 * the path to the folder inside the covering link.
	 *
	 * @return string[]|null Null when the folder is not inside the real folder of the link.
	 */
	public function getNamesInsideLink(FolderLink $coveringLink, int $realFolderId): ?array
	{
		$outerId = (int)$coveringLink->getRealObjectId();
		// the links of the users to one outer folder give one path: it is read once for all of them
		if (!array_key_exists($realFolderId, $this->namesInsideCache[$outerId] ?? []))
		{
			$this->namesInsideCache[$outerId][$realFolderId] = $this->readNamesInside($outerId, $realFolderId);
		}

		return $this->namesInsideCache[$outerId][$realFolderId];
	}

	/**
	 * @return string[]|null
	 */
	private function readNamesInside(int $outerId, int $realFolderId): ?array
	{
		$ancestorIdByDepth = $this->getAncestorIdByDepth([$realFolderId])[$realFolderId] ?? [];
		$outerDepth = array_search($outerId, $ancestorIdByDepth, true);
		if ($outerDepth === false)
		{
			return null;
		}

		$ids = [$realFolderId];
		for ($depth = 1; $depth < $outerDepth; $depth++)
		{
			$ids[] = $ancestorIdByDepth[$depth];
		}
		$nameById = [];
		$inList = implode(',', $ids);
		foreach (Application::getConnection()->query("SELECT ID, NAME FROM b_disk_object WHERE ID IN ({$inList})") as $row)
		{
			$nameById[(int)$row['ID']] = (string)$row['NAME'];
		}

		$names = [];
		foreach (array_reverse($ids) as $id)
		{
			if (!isset($nameById[$id]))
			{
				return null;
			}
			$names[] = $nameById[$id];
		}

		return $names;
	}

	/**
	 * @return array<int, int>|null linkId => depth of its real folder above the folder, by link id; null when the
	 *     candidates of the user were not preloaded.
	 */
	private function getPreloadedCandidates(Storage $userStorage, int $realFolderId): ?array
	{
		if (!isset($this->preloadedCandidates[$realFolderId]) || !$userStorage->getProxyType() instanceof ProxyType\User)
		{
			return null;
		}

		return $this->preloadedCandidates[$realFolderId][(int)$userStorage->getEntityId()] ?? null;
	}

	/**
	 * @return array<int, int> linkId => depth of its real folder above the folder, by link id
	 */
	private function selectCandidates(int $storageId, int $realFolderId): array
	{
		$typeFolder = ObjectTable::TYPE_FOLDER;
		$deletedTypeNone = ObjectTable::DELETED_TYPE_NONE;
		$rows = Application::getConnection()->query("
			SELECT link.ID, p.DEPTH_LEVEL
			FROM b_disk_object_path p
			INNER JOIN b_disk_object link ON link.REAL_OBJECT_ID = p.PARENT_ID
			WHERE p.OBJECT_ID = {$realFolderId}
				AND p.DEPTH_LEVEL > 0
				AND link.STORAGE_ID = {$storageId}
				AND link.ID <> link.REAL_OBJECT_ID
				AND link.TYPE = {$typeFolder}
				AND link.DELETED_TYPE = {$deletedTypeNone}
			ORDER BY link.ID
		");
		$depthByLinkId = [];
		foreach ($rows as $row)
		{
			$depthByLinkId[(int)$row['ID']] = (int)$row['DEPTH_LEVEL'];
		}

		return $depthByLinkId;
	}

	/**
	 * Links of the storage to folders of other storages, as the snapshots of the desktop client take them.
	 *
	 * @return array<int, int> linkId => realObjectId
	 */
	private function selectForeignLinksOfStorage(int $storageId): array
	{
		$typeFolder = ObjectTable::TYPE_FOLDER;
		$deletedTypeNone = ObjectTable::DELETED_TYPE_NONE;
		$rows = Application::getConnection()->query("
			SELECT lnk.ID, lnk.REAL_OBJECT_ID
			FROM b_disk_object lnk
			INNER JOIN b_disk_object r ON r.ID = lnk.REAL_OBJECT_ID
			WHERE lnk.STORAGE_ID = {$storageId}
				AND lnk.DELETED_TYPE = {$deletedTypeNone}
				AND lnk.TYPE = {$typeFolder}
				AND lnk.ID <> lnk.REAL_OBJECT_ID
				AND r.STORAGE_ID <> {$storageId}
		");
		$realObjectIdByLinkId = [];
		foreach ($rows as $row)
		{
			$realObjectIdByLinkId[(int)$row['ID']] = (int)$row['REAL_OBJECT_ID'];
		}

		return $realObjectIdByLinkId;
	}

	/**
	 * @param int[] $linkIds
	 */
	private function touchLinks(array $linkIds): void
	{
		$linkIds = array_values(array_unique(array_filter(array_map('intval', $linkIds))));
		if (!$linkIds)
		{
			return;
		}

		$connection = Application::getConnection();
		$table = ObjectTable::getTableName();
		[$set, $binds] = $connection->getSqlHelper()->prepareUpdate($table, [
			'SYNC_UPDATE_TIME' => new DateTime(),
		]);
		$connection->queryExecute(
			"UPDATE {$table} SET {$set} WHERE ID IN (" . implode(',', $linkIds) . ')',
			$binds,
		);
	}

	/**
	 * The folder at the depth and the folders below it down to the parent of the object must be readable.
	 *
	 * @param array<int, int> $ancestorIdByDepth
	 */
	private function isSeenThrough(array $ancestorIdByDepth, int $coveringDepth, SecurityContext $securityContext): bool
	{
		for ($depth = 1; $depth <= $coveringDepth; $depth++)
		{
			$ancestorId = $ancestorIdByDepth[$depth] ?? null;
			if ($ancestorId === null || !$securityContext->canRead($ancestorId))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Reads at once the rights canRead() asks of the folders, resolved as for a single folder; the context leaves
	 * them one by one when the installed handlers of the rights events would see the batch differently.
	 *
	 * @param int[] $folderIds
	 */
	private function preloadRead(array $folderIds, SecurityContext $securityContext): void
	{
		if (!$securityContext instanceof DiskSecurityContext)
		{
			return;
		}

		$folders = [];
		foreach ($folderIds as $folderId)
		{
			$folderId = (int)$folderId;
			if ($folderId > 0)
			{
				$folders[$folderId] = Folder::buildFromArray([
					'ID' => $folderId,
					'REAL_OBJECT_ID' => $folderId,
					'TYPE' => ObjectTable::TYPE_FOLDER,
				]);
			}
		}
		if ($folders)
		{
			$securityContext->preloadOperationsForObjectsToCheck($folders);
		}
	}

	/**
	 * @param int[] $objectIds
	 * @return array<int, array<int, int>> objectId => depth => ancestorId
	 */
	private function getAncestorIdByDepth(array $objectIds): array
	{
		$objectIds = array_filter(array_map('intval', $objectIds));
		$missing = array_values(array_diff($objectIds, array_keys($this->ancestorCache)));
		if ($missing)
		{
			foreach ($missing as $objectId)
			{
				$this->ancestorCache[$objectId] = [];
			}
			$inList = implode(',', $missing);
			$rows = Application::getConnection()->query("
				SELECT OBJECT_ID, PARENT_ID, DEPTH_LEVEL
				FROM b_disk_object_path
				WHERE OBJECT_ID IN ({$inList}) AND DEPTH_LEVEL > 0
			");
			foreach ($rows as $row)
			{
				$this->ancestorCache[(int)$row['OBJECT_ID']][(int)$row['DEPTH_LEVEL']] = (int)$row['PARENT_ID'];
			}
		}

		$result = [];
		foreach ($objectIds as $objectId)
		{
			$result[$objectId] = $this->ancestorCache[$objectId];
		}

		return $result;
	}
}
