<?php
namespace Bitrix\Disk\Bitrix24Disk\Legacy;


use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Bitrix24Disk\Legacy\Exceptions\UnexpectedNextIdException;
use Bitrix\Disk\Bitrix24Disk\PageState;
use Bitrix\Disk\Bitrix24Disk\SubtreeStorageShare;
use Bitrix\Disk\Bitrix24Disk\TreePathResolver;
use Bitrix\Disk\Bitrix24Disk\TreeNode;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Service\Sharing\FolderLinkCoverage;
use Bitrix\Disk\Internals\Collection\CustomHeap;
use Bitrix\Disk\Internals\Collection\FixedArray;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\ObjectLock;
use Bitrix\Disk\Sharing;
use Bitrix\Disk\SpecificFolder;
use Bitrix\Disk\Ui;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Data;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
use \Bitrix\Disk\Internals;

class NewDiskStorage extends DiskStorage
{
	const MAX_COUNT_LINKS_FOR_CYCLE = 5;
	const SNAPSHOT_PAGE_SIZE        = 200;
	private const SNAPSHOT_CANDIDATES_BATCH_SIZE = 500;
	private const SNAPSHOT_STORAGE_CANDIDATE_BATCHES = 4;

	const LOCK_PREFIX_IN_SELECT = 'LOCK_';

	/** @var TreeNode[] */
	private $treeData = array();
	private int $treeVersion = 0;
	/** @var bool */
	private $isLoadedTree = false;
	private ?TreePathResolver $pathResolver = null;
	private ?SubtreeStorageShare $subtreeStorageShare = null;

	public function getSnapshot($version = 0, PageState $pageState = null, PageState &$nextPageState = null)
	{
		if($pageState === null)
		{
			$pageState = new PageState(PageState::STEP_PERSONAL);
		}
		$nextPageState = clone $pageState;

		$internalVersion = $this->convertFromExternalVersion($version);
		$items = new FixedArray(self::SNAPSHOT_PAGE_SIZE);

		$this->workFromState($pageState, $items, $nextPageState, $internalVersion);

		return $this->setEmptyArray($items)->getSplFixedArray();
	}

	/**
	 * Sets empty array in positions where is only field 'version'.
	 * It is necessary for right pagination.
	 *
	 * @param FixedArray $items
	 * @return FixedArray
	 */
	protected function setEmptyArray(FixedArray $items)
	{
		foreach ($items as $i => $item)
		{
			if ($item && empty($item['id']))
			{
				$items[$i] = array();
			}
		}

		return $items;
	}

	protected function workFromState(PageState $pageState, FixedArray $items, PageState &$newPageState, $internalVersion)
	{
		foreach($this->getStepSlice($pageState->getStep()) as $stepName => $stepData)
		{
			$this->runStep($stepName, array(
				$items, $newPageState, $internalVersion, $this::SNAPSHOT_PAGE_SIZE - $items->getCountOfPushedElements()
			));

			if($items->getCountOfPushedElements() === self::SNAPSHOT_PAGE_SIZE && ($newPageState->hasCursor() ||$newPageState->hasNextId()))
			{
				//same step, next page
				return;
			}

			$nextStep = $this->getNextStep($stepName);
			if($nextStep)
			{
				//next step, first page
				$newPageState->setStep(key($nextStep));
			}

			if($items->getCountOfPushedElements() === self::SNAPSHOT_PAGE_SIZE && $nextStep)
			{
				return;
			}
		}
		//last page
		$newPageState = null;

		return;
	}

	private function runStep($stepName, array $args)
	{
		$step = $this->getStep($stepName);
		if(!$step)
		{
			throw new ArgumentException("Invalid step name {$stepName}");
		}

		[$object, $method] = $step;
		$reflectionMethod = new \ReflectionMethod($object, $method);
		$reflectionMethod->setAccessible(true);

		return $reflectionMethod->invokeArgs($this, $args);
	}

	private function getSteps()
	{
		/** @see NewDiskStorage::snapshotFromPersonalStorage() */
		/** @see NewDiskStorage::snapshotFromLinks() */
		/** @see NewDiskStorage::snapshotDeletedElements() */
		return array(
			PageState::STEP_PERSONAL => array($this, 'snapshotFromPersonalStorage'),
			PageState::STEP_SYMLINKS => array($this, 'snapshotFromLinks'),
			PageState::STEP_DELETED_OBJECTS => array($this, 'snapshotDeletedElements'),
		);
	}

	private function getStep($stepName)
	{
		$steps = $this->getSteps();

		return isset($steps[$stepName])? $steps[$stepName] : null;
	}

	private function getNextStep($stepName)
	{
		return array_slice($this->getStepSlice($stepName), 1, 1);
	}

	private function getStepSlice($startStepName)
	{
		$startCollect = false;
		$slice = array();
		foreach($this->getSteps() as $name => $data)
		{
			if($name === $startStepName || $startCollect)
			{
				$startCollect = true;
			}
			if(!$startCollect)
			{
				continue;
			}
			$slice[$name] = $data;
		}

		return $slice;
	}

	private function getSelectableColumnsForObject()
	{
		$fields = [];
		$entity = ObjectTable::getEntity();
		foreach ($entity->getScalarFields() as $field)
		{
			if($field->getColumnName() !== 'SEARCH_INDEX')
			{
				$fields[] = $field->getColumnName();
			}
		}

		return $fields;
	}

	private function snapshotFromPersonalStorage(FixedArray $items, PageState $pageState, $internalVersion, $pageSize = self::SNAPSHOT_PAGE_SIZE)
	{
		if($pageState->getStep() !== $pageState::STEP_PERSONAL)
		{
			return;
		}

		$hasNextPage = false;
		$nextCursor = $nextId = null;
		$expectedFirstId = $pageState->getNextId();
		$cursor = $pageState->getCursor()?: $internalVersion;

		$query = new Internals\Entity\Query(ObjectTable::getEntity());
		$query->setSelect(['ID']);

		if(!$this->checkOpportunityToSkipRights())
		{
			$securityContext = $this->storage->getSecurityContext($this->userId);
			// Parenthesised on the spot: whereExpr() drops the string into the boolean tree of the query as
			// is, and an OR inside an unwrapped expression would make the rights check optional.
			$query->whereExpr(
				'(' . $securityContext->getSqlExpressionForList('%1$s', '%2$s') . ')',
				['ID', 'CREATED_BY']
			);
		}

		if($cursor > 0)
		{
			$query->addFilter('>=SYNC_UPDATE_TIME', DateTime::createFromTimestamp($cursor));
		}

		$query
			->addFilter('STORAGE_ID', $this->storage->getId())
			->addFilter('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->addOrder('SYNC_UPDATE_TIME')
			->addOrder('ID')
			->setLimit($pageSize + 1)
		;

		$offset = $pageState->getOffset();
		if ($cursor && $offset)
		{
			//we want to skip values which were on previous page.
			$query->setOffset($offset);
		}

		$objectIds = [];
		foreach ($query->exec() as $item)
		{
			$objectIds[] = $item['ID'];
		}

		$fetchedItems = [];
		if ($objectIds)
		{
			$query = new Internals\Entity\Query(ObjectTable::getEntity());
			$query
				->setSelect($this->getSelectableColumnsForObject())
				->addFilter('@ID', $objectIds)
				->addOrder('SYNC_UPDATE_TIME')
				->addOrder('ID')
			;
			if ($this->isEnabledObjectLock)
			{
				$query->addSelect('LOCK.*', self::LOCK_PREFIX_IN_SELECT);
			}

			$fetchedItems = $query->exec()->fetchAll();
		}

		if ($this->isPathResolverEnabled() && $fetchedItems)
		{
			$this->preloadPathsForRows($fetchedItems);
			$this->loadSharedData();
		}

		$count = 0;
		$lastGivenItem = null;
		foreach($fetchedItems as $item)
		{
			if($count === 0)
			{
				if($expectedFirstId !== null && $item['ID'] != $expectedFirstId)
				{
					throw new UnexpectedNextIdException("{$expectedFirstId} vs {$item['ID']}");
				}

				if (!$this->isPathResolverEnabled())
				{
					$this->loadTree();
					$this->loadSharedData();
				}
			}

			$count++;
			if($count > $pageSize)
			{
				$nextCursor = $item['SYNC_UPDATE_TIME']->getTimestamp();
				$nextId = $item['ID'];
				$hasNextPage = true;

				break;
			}

			$lastGivenItem = $item;
			$formattedItem = $this->formatObjectRowToResponse($item);
			if(!$formattedItem || $formattedItem['path'] === '/')
			{
				$items->push(array(
					'version' => (string)$this->generateTimestamp($item['SYNC_UPDATE_TIME']->getTimestamp()),
				));
				//but we can have null on the page in snapshots. It's necessary for correct page navigation.
				continue;
			}

			$items->push($formattedItem);
		}

		$pageState->reset();
		if($hasNextPage)
		{
			$toSkipOnNextStep = 0;
			if($cursor == $nextCursor)
			{
				$toSkipOnNextStep += $offset;
			}

			$toSkipOnNextStep += $this->countIdsWithSameSyncDate($items, $this->convertToExternalVersion($nextCursor));
			if($toSkipOnNextStep)
			{
				$pageState->setOffset($toSkipOnNextStep);
			}

			$pageState
				->setStep($pageState::STEP_PERSONAL)
				->setCursor($nextCursor)
				->setNextId($nextId)
			;
		}
	}

	private function countIdsWithSameSyncDate(FixedArray $items, $syncDateVersion)
	{
		$count = 0;
		foreach ($items->reverse() as $item)
		{
			if (
				!empty($item['version']) &&
				$item['version'] == $syncDateVersion
			)
			{
				$count++;
			}
		}

		return $count;
	}

	private function formatObjectRowToResponse(array $row)
	{
		if(empty($row['TYPE']) || empty($row['ID']) || $row['NAME'] == '')
		{
			return array();
		}

		if (empty($row['UPDATE_TIME']))
		{
			$row['UPDATE_TIME'] = $row['CREATE_TIME'];
		}

		if($row['TYPE'] == ObjectTable::TYPE_FILE)
		{
			return $this->formatFileRowToResponse($row);
		}

		return $this->formatFolderRowToResponse($row);
	}

	private function formatFolderRowToResponse(array $row)
	{
		$objectSyncVersion = $row['SYNC_UPDATE_TIME']->getTimestamp();
		if ($this->isPathResolverEnabled())
		{
			$path = $this->getPathResolver()->resolve((int)$row['ID'], true);
		}
		else
		{
			$path = $this->requireActualPathByObjectId($row['ID'], $objectSyncVersion, true);
		}
		if (!$path)
		{
			return [];
		}

		$isLink = !empty($row['REAL_OBJECT_ID']) && $row['REAL_OBJECT_ID'] != $row['ID'];
		$name = Ui\Text::cleanTrashCanSuffix($row['NAME']);
		$result = [
			'id' => $this->generateId(['FILE' => false, 'ID' => $row['ID']]),
			'isDirectory' => true,
			'isShared' => (bool)$this->isSharedObject($row['ID']),
			'isSymlinkDirectory' => $isLink,
			'isDeleted' => !empty($row['DELETED_TYPE']),
			'storageId' => $this->getStringStorageId(),
			'path' => '/' . trim($path, '/'),
			'name' => (string)$name,
			'version' => (string)$this->generateTimestamp($objectSyncVersion),
			'originalTimestamp' => (string)$this->generateTimestamp($row['UPDATE_TIME']->getTimestamp()),
			'extra' => [
				'id' => (string)$row['ID'],
				'iblockId' => (string)$row['STORAGE_ID'],
				'sectionId' => (string)$row['PARENT_ID'],
				'linkSectionId' => (string)($isLink ? $row['REAL_OBJECT_ID'] : ''),
				'rootSectionId' => (string)$this->storage->getRootObjectId(),
				'name' => (string)$name,
			],
			'permission' => 'W',
			'createdBy' => (string)$row['CREATED_BY'],
			'modifiedBy' => (string)$row['UPDATED_BY'],
		];

		if ($this->storage->getRootObjectId() != $row['PARENT_ID'])
		{
			$result['parentId'] = $this->generateId(['FILE' => false, 'ID' => $row['PARENT_ID']]);
		}

		return $result;
	}

	private function formatFileRowToResponse(array $row)
	{
		if (empty($row['PARENT_ID']))
		{
			return [];
		}

		$syncUpdateTime = $row['SYNC_UPDATE_TIME']->getTimestamp();
		if ($this->isPathResolverEnabled())
		{
			$path = $this->getPathResolver()->resolve((int)$row['PARENT_ID']);
		}
		else
		{
			$path = $this->getPath($row['PARENT_ID']);
		}
		if (!$path)
		{
			return [];
		}

		$isLink = !empty($row['REAL_OBJECT_ID']) && $row['REAL_OBJECT_ID'] != $row['ID'];
		$name = Ui\Text::cleanTrashCanSuffix($row['NAME']);
		$result = [
			'id' => $this->generateId(['FILE' => true, 'ID' => $row['ID']]),
			'isDirectory' => false,
			'isShared' => (bool)$this->isSharedObject($row['ID']),
			'isSymlinkFile' => $isLink,
			'isDeleted' => !empty($row['DELETED_TYPE']),
			'storageId' => $this->getStringStorageId(),
			'path' => $path === '/' ? '/' . $name : '/' . trim($path, '/') . '/' . $name,
			'name' => (string)$name,
			'revision' => $row['FILE_ID'],
			'etag' => $row['ETAG'],
			'version' => (string)$this->generateTimestamp($syncUpdateTime),
			'originalTimestamp' => (string)$this->generateTimestamp($row['UPDATE_TIME']->getTimestamp()),
			'extra' => [
				'id' => (string)$row['ID'],
				'iblockId' => (string)$row['STORAGE_ID'],
				'sectionId' => (string)$row['PARENT_ID'],
				'rootSectionId' => (string)$this->storage->getRootObjectId(),
				'name' => (string)$name,
			],
			'size' => (string)$row['SIZE'],
			'permission' => 'W',
			'createdBy' => (string)$row['CREATED_BY'],
			'modifiedBy' => (string)$row['UPDATED_BY'],
		];
		if ($this->storage->getRootObjectId() != $row['PARENT_ID'])
		{
			$result['parentId'] = $this->generateId(['FILE' => false, 'ID' => $row['PARENT_ID']]);
		}

		if ($this->isEnabledObjectLock)
		{
			$lock = $this->getLockFromRow($row);
			if ($lock)
			{
				$result['lock'] = [
					'createdBy' => (string)$lock->getCreatedBy(),
					'createTimestamp' => (string)$this->generateTimestamp($lock->getCreateTime()->getTimestamp()),
					'canUnlock' => $lock->canUnlock($this->getUser()->getId()),
				];
			}
		}

		return $result;
	}

	private function getLockFromRow(array $row, $prefix = self::LOCK_PREFIX_IN_SELECT)
	{
		$lockData = array();
		$length = mb_strlen(self::LOCK_PREFIX_IN_SELECT);
		foreach ($row as $key => $value)
		{
			if (mb_strpos($key, $prefix) === 0)
			{
				$lockData[mb_substr($key, $length)] = $value;
			}
		}

		if (!array_filter($lockData))
		{
			return null;
		}

		return ObjectLock::buildFromArray($lockData);
	}

	private function snapshotFromLinks(FixedArray $items, PageState $pageState, $internalVersion, $pageSize = self::SNAPSHOT_PAGE_SIZE)
	{
		if($pageState->getStep() !== $pageState::STEP_SYMLINKS)
		{
			return;
		}

		$expectedFirstId = $pageState->getNextId();
		$countElementPushedFromLinks = 0;
		$countBeforeStart = $items->getCountOfPushedElements();

		$symlinks = $this->isPathResolverEnabled()
			? $this->getPathResolver()->getSymlinkNodesSortedById()
			: $this->getSymlinkFoldersSortedById();

		foreach ($symlinks as $link)
		{
			if(empty($expectedFirstId) || $link->id >= $expectedFirstId)
			{
				if($items->getCountOfPushedElements() === self::SNAPSHOT_PAGE_SIZE)
				{
					$pageState->setStep($pageState::STEP_SYMLINKS);
					if(!$pageState->hasNextId())
					{
						//if the page state does not have next id, that means we have to work with next link.
						//if the page state has next id, that means we have to continue process to get snapshot (next page).
						$pageState->setNextId($link->id);
					}
					return;
				}

				if(!$link->isReplica())
				{
					$this->snapshotFromLink($link, $items, $pageState, $internalVersion, $pageSize - $countElementPushedFromLinks);
				}

				$countElementPushedFromLinks = $items->getCountOfPushedElements() - $countBeforeStart;
			}
			elseif($link->id < $expectedFirstId)
			{
				continue;
			}
		}
		unset($link);

		if(!$pageState->hasNextId())
		{
			$pageState->reset();
		}
	}

	private function snapshotFromLink(TreeNode $link, FixedArray $items, PageState $pageState, $internalVersion, $pageSize = self::SNAPSHOT_PAGE_SIZE)
	{
		$hasNextPage = false;
		$nextCursor = $nextId = null;
		// The first id of the page has never been checked on this step: a failed check throws
		// UnexpectedNextIdException and restarts the walk of the client, so it stays off.
		$expectedFirstId = null;
		$securityContext = $this->storage->getSecurityContext($this->userId);

		// One and the same value stands in the closure filter and in the rights expression: the candidates
		// of the query lie inside this subtree, and a divergence of the two is the breach of that boundary.
		$rootObjectId = (int)$link->realObjectId;

		// Resolved before the query is built: the rights expression is given the same cut.
		// A state given by another link (gone or turned into a replica since) holds a position of that link:
		// this one has never been given, so it starts from scratch.
		$isOwnState = (int)$pageState->getNextId() === (int)$link->id;
		$cursor = $isOwnState ? $pageState->getCursor() : null;
		$startFrom = $isOwnState ? $this->getLinkPageStartFrom($pageState) : null;
		if (
			!$cursor &&
			$internalVersion > 0 &&
			$this->compareVersion(
				$this->convertToExternalVersion($link->createDate->getTimestamp()),
				$this->convertToExternalVersion($internalVersion)
			) < 0
		)
		{
			$cursor = $internalVersion;
		}
		$changedSince = $cursor > 0 ? DateTime::createFromTimestamp($cursor) : null;
		// Without a cursor every row of the subtree is a candidate, and the epoch says exactly that.
		$candidatesChangedSince = $changedSince ?? DateTime::createFromTimestamp(0);

		$offset = $isOwnState && $cursor ? (int)$pageState->getOffset() : 0;
		$rightsExpression = $securityContext->getSqlExpressionForSubtreeList(
			'%1$s',
			'%2$s',
			$rootObjectId,
			$candidatesChangedSince
		);
		$storageIdOfRoot = $this->getSubtreeStorageShare()->getStorageIdForSubtree($rootObjectId);

		if ($startFrom !== null)
		{
			// The page goes on from the position of its first item: its cost does not grow with the position
			// inside one second of sync, and an object changed between the pages does not shift the neighbours.
			$objectIds = $this->selectVisibleIdsFromLink(
				$rootObjectId,
				$rightsExpression,
				$changedSince,
				$pageSize + 1,
				$storageIdOfRoot,
				$startFrom,
			);
		}
		else
		{
			$visibleIds = $this->selectVisibleIdsFromLink(
				$rootObjectId,
				$rightsExpression,
				$changedSince,
				$offset + $pageSize + 1,
				$storageIdOfRoot,
			);
			//we want to skip values which were on previous page.
			$objectIds = array_slice($visibleIds, $offset, $pageSize + 1);
		}
		if ($objectIds && $expectedFirstId !== null && $objectIds[0] != $expectedFirstId)
		{
			throw new UnexpectedNextIdException("{$expectedFirstId} vs {$objectIds[0]}");
		}

		$fetchedItems = [];
		if ($objectIds)
		{
			$query = new Internals\Entity\Query(ObjectTable::getEntity());
			$query
				->setSelect($this->getSelectableColumnsForObject())
				->addFilter('@ID', $objectIds)
				->addOrder('SYNC_UPDATE_TIME')
				->addOrder('ID')
				->setLimit($pageSize + 1)
			;
			if ($this->isEnabledObjectLock)
			{
				$query->addSelect('LOCK.*', self::LOCK_PREFIX_IN_SELECT);
			}

			$fetchedItems = $query->exec()->fetchAll();
		}

		if ($this->isPathResolverEnabled() && $fetchedItems)
		{
			$this->preloadPathsForRows($fetchedItems);
			$this->loadSharedData();
		}

		$count = 0;
		$lastGivenItem = null;
		foreach($fetchedItems as $item)
		{
			if($count === 0)
			{
				if($expectedFirstId !== null && $item['ID'] != $expectedFirstId)
				{
					throw new UnexpectedNextIdException("{$expectedFirstId} vs {$item['ID']}");
				}

				if (!$this->isPathResolverEnabled())
				{
					$this->loadTree();
					$this->loadSharedData();
				}
			}

			$count++;
			if($count > $pageSize)
			{
				$nextCursor = $item['SYNC_UPDATE_TIME']->getTimestamp();
				$nextId = $item['ID'];
				$hasNextPage = true;

				break;
			}

			$lastGivenItem = $item;
			$formattedItem = $this->formatObjectRowToResponse($item);
			if(
				!$formattedItem ||
				$formattedItem['path'] === '/' ||
				//this is root of symlink. We don't have to show it. We show only symlink.
				($link->realObjectId == $item['ID'] && $link->realObjectId == $item['REAL_OBJECT_ID'])
			)
			{
				$items->push(array(
					'version' => (string)$this->generateTimestamp($item['SYNC_UPDATE_TIME']->getTimestamp()),
				));
				//but we can have null on the page in snapshots. It's necessary for correct page navigation.
				continue;
			}

			$items->push($formattedItem);
		}

		$pageState->reset();
		if($hasNextPage)
		{
			$toSkipOnNextStep = 0;
			if($cursor == $nextCursor)
			{
				$toSkipOnNextStep += $offset;
			}

			$toSkipOnNextStep += $this->countIdsWithSameSyncDate($items, $this->convertToExternalVersion($nextCursor));
			if($toSkipOnNextStep)
			{
				$pageState->setOffset($toSkipOnNextStep);
			}

			$pageState
				->setStep($pageState::STEP_SYMLINKS)
				->setNextId($link->id)
				->setCursor($nextCursor)
				->setDataByStep([
					'lid' => $nextId,
					'pid' => $this->getLastGivenIdInSecond($lastGivenItem, (int)$nextCursor),
				])
			;
		}
	}

	/**
	 * Selects ids of the subtree the user can see, in the order of the snapshot.
	 * The rights are checked only for a batch of candidates selected by the subtree and the time of sync:
	 * after a long pause most of the changed objects may be foreign to the user, and checking the rights
	 * for every one of them made the query very slow.
	 *
	 * When the subtree may be replaced by its storage (the root of a storage, or a folder holding most of it,
	 * see SubtreeStorageShare), the candidates are taken by the storage and the time of sync: the index gives
	 * the order and the walk stops on the limit, instead of reading the whole subtree through the closure.
	 * Only a few batches are taken so, the rest of the walk goes through the closure. The rights query keeps
	 * the closure filter, so the result does not depend on that.
	 *
	 * @param int $rootObjectId
	 * @param string $rightsExpression
	 * @param DateTime|null $changedSince
	 * @param int $limit
	 * @param int|null $storageIdOfRoot storage the subtree of $rootObjectId may be replaced by, if any.
	 * @param array|null $startFrom position ['SYNC_UPDATE_TIME' => DateTime, 'ID' => int] the walk starts from,
	 * inclusive; the object at the position itself may be gone.
	 * @return int[]
	 */
	private function selectVisibleIdsFromLink(
		int $rootObjectId,
		string $rightsExpression,
		?DateTime $changedSince,
		int $limit,
		?int $storageIdOfRoot = null,
		?array $startFrom = null,
	): array
	{
		$visibleIds = [];
		$lastCandidate = null;
		if ($startFrom !== null)
		{
			$lastCandidate = [
				'SYNC_UPDATE_TIME' => $startFrom['SYNC_UPDATE_TIME'],
				'ID' => (int)$startFrom['ID'] - 1,
			];
		}
		$storageBatches = 0;
		do
		{
			$candidateQuery = new Internals\Entity\Query(ObjectTable::getEntity());
			if ($storageIdOfRoot !== null && $storageBatches < self::SNAPSHOT_STORAGE_CANDIDATE_BATCHES)
			{
				// No DELETED_TYPE here: with it MySQL leaves IX_DISK_O_13 for a scan by the time of sync over
				// the whole table. The deleted ones are dropped by the rights query. After a mass deletion they
				// would fill batch after batch, so the walk goes on through the closure from the same candidate:
				// both forms give the same order, and the cost is bounded by the closure form.
				$candidateQuery->addFilter('STORAGE_ID', $storageIdOfRoot);
				$storageBatches++;
			}
			else
			{
				$candidateQuery
					->addFilter('PATH_CHILD.PARENT_ID', $rootObjectId)
					->addFilter('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
				;
			}
			$candidateQuery
				->setSelect(['ID', 'SYNC_UPDATE_TIME'])
				->addOrder('SYNC_UPDATE_TIME')
				->addOrder('ID')
				->setLimit(self::SNAPSHOT_CANDIDATES_BATCH_SIZE)
			;
			if ($changedSince !== null)
			{
				$candidateQuery->addFilter('>=SYNC_UPDATE_TIME', $changedSince);
			}
			if ($lastCandidate !== null)
			{
				$candidateQuery->addFilter(null, $this->buildFilterAfterCandidate($lastCandidate));
			}

			$candidates = $candidateQuery->exec()->fetchAll();
			if (!$candidates)
			{
				break;
			}
			$lastCandidate = end($candidates);

			$query = new Internals\Entity\Query(ObjectTable::getEntity());
			$query
				->setSelect(['ID'])
				// Required even when the candidates are taken by the storage: it is the boundary of the subtree,
				// and the rights expression may be 1 = 1.
				->addFilter('PATH_CHILD.PARENT_ID', $rootObjectId)
				->addFilter('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
				->addFilter('@ID', array_column($candidates, 'ID'))
				// Parenthesised on the spot: whereExpr() drops the string into the boolean tree of the query as
				// is, and an OR inside an unwrapped expression would make the rights check optional.
				->whereExpr('(' . $rightsExpression . ')', ['ID', 'CREATED_BY'])
				->addOrder('SYNC_UPDATE_TIME')
				->addOrder('ID')
			;
			foreach ($query->exec() as $item)
			{
				$visibleIds[] = (int)$item['ID'];
			}
		}
		while (count($candidates) === self::SNAPSHOT_CANDIDATES_BATCH_SIZE && count($visibleIds) < $limit);

		return array_slice($visibleIds, 0, $limit);
	}

	/**
	 * Position of the first item of the page, inclusive, kept by the previous page of the link: the time of sync
	 * and the id. The page goes on strictly after the last item given in that second (pid, 0 when none was),
	 * so an object getting the second after the page is not skipped. A state given before the pid was written
	 * goes on from the first item of the next page (lid); a state with a cursor but with neither goes on by
	 * the offset.
	 */
	private function getLinkPageStartFrom(PageState $pageState): ?array
	{
		$cursor = (int)$pageState->getCursor();
		$data = $pageState->getDataByStep();
		if ($cursor <= 0 || !is_array($data))
		{
			return null;
		}

		if (array_key_exists('pid', $data))
		{
			$startId = max(0, (int)$data['pid']) + 1;
		}
		else
		{
			$startId = isset($data['lid']) ? (int)$data['lid'] : 0;
		}
		if ($startId <= 0)
		{
			return null;
		}

		return [
			'SYNC_UPDATE_TIME' => DateTime::createFromTimestamp($cursor),
			'ID' => $startId,
		];
	}

	/**
	 * Id of the last item of the link given on the page, when it lies in the second the next page starts in;
	 * 0 otherwise: nothing of that second has been given.
	 */
	private function getLastGivenIdInSecond(?array $lastGivenItem, int $second): int
	{
		$syncTime = $lastGivenItem['SYNC_UPDATE_TIME'] ?? null;
		if (!$syncTime instanceof DateTime || $syncTime->getTimestamp() !== $second)
		{
			return 0;
		}

		return (int)$lastGivenItem['ID'];
	}

	private function getSubtreeStorageShare(): SubtreeStorageShare
	{
		$this->subtreeStorageShare ??= new SubtreeStorageShare();

		return $this->subtreeStorageShare;
	}

	/**
	 * Filter of the rows standing after the candidate in the order by SYNC_UPDATE_TIME, ID.
	 */
	private function buildFilterAfterCandidate(array $candidate): array
	{
		if ($candidate['SYNC_UPDATE_TIME'] === null)
		{
			//null goes first in the ascending order.
			return [
				'LOGIC' => 'OR',
				'!=SYNC_UPDATE_TIME' => null,
				['=SYNC_UPDATE_TIME' => null, '>ID' => $candidate['ID']],
			];
		}

		return [
			'LOGIC' => 'OR',
			'>SYNC_UPDATE_TIME' => $candidate['SYNC_UPDATE_TIME'],
			['=SYNC_UPDATE_TIME' => $candidate['SYNC_UPDATE_TIME'], '>ID' => $candidate['ID']],
		];
	}

	/**
	 * @return TreeNode[]
	 */
	private function getSymlinkFoldersSortedById()
	{
		$links = new CustomHeap(function(TreeNode $treeNode1, TreeNode $treeNode2){
			if($treeNode1->id == $treeNode2->id)
			{
				return 0;
			}

			return $treeNode1->id < $treeNode2->id? 1 : -1;
		});

		$this->loadTree();
		foreach($this->treeData as $id => $treeNode)
		{
			if (!($treeNode instanceof TreeNode))
			{
				continue;
			}

			if(!$treeNode->isLink() || is_string($id) && mb_substr($id, 0, 1) === TreeNode::TREE_SYMLINK_PREFIX)
			{
				continue;
			}

			$links->insert($treeNode);
		}

		return $links;
	}

	private function snapshotDeletedElements(FixedArray $items, PageState $pageState, $internalVersion, $pageSize = self::SNAPSHOT_PAGE_SIZE)
	{
		if($pageState->getStep() !== $pageState::STEP_DELETED_OBJECTS)
		{
			return;
		}

		if ($internalVersion == 0)
		{
			//we don't show deleted files when we send starter snapshot.
			return;
		}

		$hasNextPage = false;
		$nextCursor = $nextId = null;
		$cursor = $pageState->getCursor()?: $internalVersion;
		$expectedFirstId = $pageState->getNextId();

		$deletedLogManager = Driver::getInstance()->getDeletedLogManager();
		$deletedLogTable = $deletedLogManager->getLogTable();

		$query = new Internals\Entity\Query($deletedLogTable::getEntity());
		$query
			->addSelect('*')
			->registerRuntimeField($this->makeLiveObjectReference())
			->addFilter('STORAGE_ID', $this->storage->getId())
			->addFilter('=' . self::LIVE_OBJECT_REFERENCE . '.ID', null)
			->addOrder('CREATE_TIME')
			->addOrder('ID')
			->setLimit($pageSize + 1)
		;

		if($cursor > 0)
		{
			$query->addFilter('>=CREATE_TIME', DateTime::createFromTimestamp($cursor));
		}

		$offset = $pageState->getOffset();
		if ($cursor && $offset)
		{
			//we want to skip values which were on previous page.
			$query->setOffset($offset);
		}

		$count = 0;
		foreach($query->exec() as $item)
		{
			if($count === 0)
			{
				if($expectedFirstId !== null && $item['ID'] != $expectedFirstId)
				{
					throw new UnexpectedNextIdException("{$expectedFirstId} vs {$item['ID']}");
				}
			}

			$count++;
			if($count > $pageSize)
			{
				$nextCursor = $item['CREATE_TIME']->getTimestamp();
				$nextId = $item['ID'];
				$hasNextPage = true;

				break;
			}

			$items->push(
				$this->formatDeletedObjectRowToResponse($item)
			);
		}

		$pageState->reset();
		if($hasNextPage)
		{
			$toSkipOnNextStep = 0;
			if($cursor == $nextCursor)
			{
				$toSkipOnNextStep += $offset;
			}

			$toSkipOnNextStep += $this->countIdsWithSameSyncDate($items, $this->convertToExternalVersion($nextCursor));
			if($toSkipOnNextStep)
			{
				$pageState->setOffset($toSkipOnNextStep);
			}

			$pageState
				->setStep($pageState::STEP_DELETED_OBJECTS)
				->setCursor($nextCursor)
				->setNextId($nextId)
			;
		}
	}

	private function formatDeletedObjectRowToResponse(array $row)
	{
		return array(
			'id' => $this->generateId(array('FILE' => $row['TYPE'] == ObjectTable::TYPE_FILE, 'ID' => $row['OBJECT_ID'])),
			'isDirectory' => $row['TYPE'] == ObjectTable::TYPE_FOLDER,
			'deletedBy' => (string) (isset($row['USER_ID'])? $row['USER_ID'] : 0),
			'isDeleted' => true,
			'storageId' => $this->getStringStorageId(),
			'version' => $this->convertToExternalVersion($row['CREATE_TIME']->getTimestamp()),
		);
	}

	private function buildSelfTree(): array
	{
		$deletedTypeNone = ObjectTable::DELETED_TYPE_NONE;
		$typeFolder = ObjectTable::TYPE_FOLDER;
		$storageId = $this->storage->getId();

		/** @var TreeNode[] $firstLevelLinks */
		$firstLevelLinks = array();
		$this->treeData = array();

		$maxVersion = -1;

		$query = new Internals\Entity\Query(ObjectTable::getEntity());
		$query
			->setSelect(array(
				'ID',
				'NAME',
				'REAL_OBJECT_ID',
				'PARENT_ID',
				'CODE',
				'CREATE_TIME',
				'SYNC_UPDATE_TIME',
			))
			->addFilter('STORAGE_ID', $storageId)
			->addFilter('DELETED_TYPE', $deletedTypeNone)
			->addFilter('TYPE', $typeFolder)
		;

		foreach ($query->exec() as $folderRow)
		{
			if($folderRow['CODE'] === SpecificFolder::CODE_FOR_UPLOADED_FILES)
			{
				continue;
			}

			$node = $this->fillTreeData($folderRow);
			if ($node->isLink() && !$this->isRealObjectExists($node))
			{
				$this->takeLaterSyncMarkOfLink($node, $folderRow['SYNC_UPDATE_TIME']);
				$firstLevelLinks[] = $node;
			}

			$maxVersion = max($maxVersion, $folderRow['SYNC_UPDATE_TIME']->getTimestamp());
		}

		if (isset($this->treeData[$this->storage->getRootObjectId()]))
		{
			$this->treeData[$this->storage->getRootObjectId()]->setAsRoot();
		}

		return [$this->dropCoveredLinks($firstLevelLinks), $maxVersion];
	}

	/**
	 * A link of the storage marked as changed after its creation is given with its whole subtree, as the old API
	 * gives it: a link covered by another one comes back to the client so (FolderLinkCoverage), its date of
	 * creation kept.
	 */
	private function takeLaterSyncMarkOfLink(TreeNode $link, $syncUpdateTime): void
	{
		if (
			$syncUpdateTime instanceof DateTime
			&& (!$link->createDate instanceof DateTime || $syncUpdateTime->getTimestamp() > $link->createDate->getTimestamp())
		)
		{
			$link->setCreateDate($syncUpdateTime);
		}
	}

	/**
	 * A link whose folder is already seen under another link gives the same objects a second path: the client takes
	 * them for other objects. Such a link is left out of the tree, so its folder keeps the path under the outer one.
	 *
	 * @param TreeNode[] $firstLevelLinks
	 * @return TreeNode[]
	 */
	private function dropCoveredLinks(array $firstLevelLinks): array
	{
		$realObjectIdByLinkId = [];
		foreach ($firstLevelLinks as $link)
		{
			$realObjectIdByLinkId[(int)$link->id] = (int)$link->realObjectId;
		}

		$coveredIds = (new FolderLinkCoverage())->findCoveredLinkIds(
			$realObjectIdByLinkId,
			$this->storage->getSecurityContext($this->userId),
		);
		if (!$coveredIds)
		{
			return $firstLevelLinks;
		}

		$coveredIds = array_flip($coveredIds);
		$keptLinks = [];
		foreach ($firstLevelLinks as $link)
		{
			if (isset($coveredIds[(int)$link->id]))
			{
				unset($this->treeData[$link->id], $this->treeData[TreeNode::TREE_SYMLINK_PREFIX . $link->realObjectId]);

				continue;
			}
			$keptLinks[] = $link;
		}
		// A dropped duplicate may have taken the alias of the real folder from the kept link.
		foreach ($keptLinks as $link)
		{
			$this->treeData[TreeNode::TREE_SYMLINK_PREFIX . $link->realObjectId] = $link;
		}

		return $keptLinks;
	}

	/**
	 * @param TreeNode[] $firstLevelLinks
	 * @return array
	 */
	private function buildTreeFromFirstLevelLinks(array $firstLevelLinks): array
	{
		$maxVersion = -1;
		$deepLinks = [];
		if (!$firstLevelLinks)
		{
			return [[], $maxVersion];
		}
		if (count($firstLevelLinks) < self::MAX_COUNT_LINKS_FOR_CYCLE)
		{
			/** @var TreeNode[] $firstLevelLinks */
			foreach($firstLevelLinks as $link)
			{
				[$tree, $version] = $this->buildTreeFromLink($link);
				$deepLinks = array_merge($deepLinks, $tree);
				$maxVersion = max($maxVersion, $version);
			}
		}
		else
		{
			$deletedTypeNone = ObjectTable::DELETED_TYPE_NONE;
			$typeFolder = ObjectTable::TYPE_FOLDER;
			$storageId = $this->storage->getId();
			$securityContext = $this->storage->getSecurityContext($this->userId);
			$rightExists = $securityContext->getSqlExpressionForList('object.ID', 'object.CREATED_BY');

			$sqlQuery = "
				SELECT object_pl1.ID, object_pl1.NAME, object_pl1.REAL_OBJECT_ID, object_pl1.PARENT_ID, object_pl1.CREATE_TIME, object_pl1.SYNC_UPDATE_TIME
				FROM b_disk_object object
				INNER JOIN b_disk_object_path p ON p.PARENT_ID = object.REAL_OBJECT_ID
				INNER JOIN b_disk_object object_pl1 ON object_pl1.ID = p.OBJECT_ID
				WHERE
					object.STORAGE_ID = {$storageId} AND object.DELETED_TYPE = {$deletedTypeNone} AND object.TYPE = {$typeFolder} AND
					object.REAL_OBJECT_ID <> object.ID AND
					object_pl1.DELETED_TYPE = {$deletedTypeNone} AND object_pl1.TYPE = {$typeFolder} AND
					({$rightExists})
			";

			$iterator = $this->connection->query($sqlQuery);
			foreach($iterator as $folderRow)
			{
				$node = $this->fillTreeData($folderRow);
				$maxVersion = max($maxVersion, $folderRow['SYNC_UPDATE_TIME']->getTimestamp());
				if ($node->isLink() && !$this->isRealObjectExists($node))
				{
					$deepLinks[] = $node;
				}
			}
		}

		return [$deepLinks, $maxVersion];
	}

	protected function flushTreeCache()
	{
		$this->isLoadedTree = false;
		TreeNode::$__pathNodes = [];

		Driver::getInstance()->cleanCacheTreeBitrixDisk([$this->storage->getId()]);

		if ($this->pathResolver !== null)
		{
			$this->pathResolver->reset();
		}
	}

	private function isPathResolverEnabled(): bool
	{
		// Option::get already caches per (module, name) for the request lifetime, so no local
		// cache field is needed. Reading it fresh also keeps the flag consistent across a
		// flushTreeCache()/reset() cycle without a dedicated invalidation step.
		return Option::get('disk', 'snapshot_path_resolver_enabled', 'N') === 'Y';
	}

	private function getPathResolver(): TreePathResolver
	{
		if ($this->pathResolver === null)
		{
			$this->pathResolver = new TreePathResolver(
				(int)$this->storage->getId(),
				(int)$this->storage->getRootObjectId(),
				$this->storage->getSecurityContext($this->userId),
				$this->getSubtreeStorageShare(),
			);
		}
		return $this->pathResolver;
	}

	private function preloadPathsForRows(array $rows): void
	{
		$ids = [];
		foreach ($rows as $row)
		{
			$ids[] = (int)$row['ID'];
			if (!empty($row['PARENT_ID']))
			{
				$ids[] = (int)$row['PARENT_ID'];
			}
		}
		$this->getPathResolver()->preload($ids);
	}

	public function loadTree(): void
	{
		if ($this->isLoadedTree)
		{
			return;
		}

		$cache = Data\Cache::createInstance();
		// the key has the version of the tree: a tree cached before the covered links were left out is not read
		if ($cache->initCache(15768000, 'new_storage_tr2_' . $this->storage->getId(), 'disk'))
		{
			$cachedVars = $cache->getVars();
			$this->treeData = $cachedVars[0];
			if (isset($cachedVars[1]))
			{
				$this->treeVersion = $cachedVars[1];
			}
		}
		else
		{
			$this->buildTree();

			$cache->startDataCache();
			$cache->endDataCache([$this->treeData, $this->treeVersion]);
		}

		$this->isLoadedTree = true;
	}

	private function buildTree(): void
	{
		TreeNode::$__pathNodes = [];
		$this->treeData = [];

		[$firstLevelLinks, $firstLevelLinksVersion] = $this->buildSelfTree();
		[$deepLinks, $deepLinksVersion] = $this->buildTreeFromFirstLevelLinks($firstLevelLinks);
		[$theDeepestLinks, $theDeepestLinksVersion] = $this->buildTreeRecursiveFromLinks($deepLinks);

		$this->treeVersion = max($firstLevelLinksVersion, $deepLinksVersion, $theDeepestLinksVersion);

		foreach ($firstLevelLinks as $node)
		{
			if (isset($this->treeData[$node->realObjectId]))
			{
				$this->treeData[$node->realObjectId]->setLink($node);
			}
		}
		foreach ($deepLinks as $node)
		{
			if (isset($this->treeData[$node->realObjectId]))
			{
				$this->treeData[$node->realObjectId]->setLink($node);
			}
		}
		foreach ($theDeepestLinks as $node)
		{
			if (isset($this->treeData[$node->realObjectId]))
			{
				$this->treeData[$node->realObjectId]->setLink($node);
			}
		}
	}

	private function buildTreeRecursiveFromLinks(array $links): array
	{
		$maxVersion = -1;
		if (!$links)
		{
			return [[], $maxVersion];
		}

		$subLinks = [];
		/** @var TreeNode[] $links */
		foreach ($links as $link)
		{
			[$tree, $version] = $this->buildTreeFromLink($link);
			$subLinks = array_merge($subLinks, $tree);
			$maxVersion = max($maxVersion, $version);
		}

		[$tree, $version] = $this->buildTreeRecursiveFromLinks($subLinks);
		$tree = array_merge($subLinks, $tree);
		$maxVersion = max($maxVersion, $version);

		return [$tree, $maxVersion];
	}

	private function getStorageIdByRealObjectId(int $realObjectId): int
	{
		$storageId = $this->connection->queryScalar("
			SELECT STORAGE_ID FROM b_disk_object WHERE ID = {$realObjectId}
		");

		return (int)$storageId;
	}

	private function buildTreeFromLink(TreeNode $link): array
	{
		$maxVersion = -1;
		if ($this->isRealObjectExists($link))
		{
			$link->markAsReplica();

			return [[], $maxVersion];
		}

		$deletedTypeNone = ObjectTable::DELETED_TYPE_NONE;
		$typeFolder = ObjectTable::TYPE_FOLDER;
		$securityContext = $this->storage->getSecurityContext($this->userId);
		// The candidates are bounded by the closure subtree of the link, and the conditions on the storage,
		// the deletion mark and the type only narrow them down - the subtree form is allowed here.
		$rootObjectId = (int)$link->realObjectId;
		// The tree is built with no cursor at all, so the bound declared to the cutoff is the epoch: every
		// row of the subtree is a candidate here, and that is exactly what the cutoff has to weigh.
		$rightExists = $securityContext->getSqlExpressionForSubtreeList(
			'object.ID',
			'object.CREATED_BY',
			$rootObjectId,
			DateTime::createFromTimestamp(0),
		);
		$storageId = $this->getStorageIdByRealObjectId($rootObjectId);

		$sqlQuery = "
			SELECT object.ID, object.NAME, object.REAL_OBJECT_ID, object.PARENT_ID, object.CREATE_TIME, object.SYNC_UPDATE_TIME
			FROM b_disk_object object
			INNER JOIN b_disk_object_path path ON path.OBJECT_ID = object.ID
			WHERE
				path.PARENT_ID = {$rootObjectId} AND
				object.STORAGE_ID = {$storageId} AND 
				object.DELETED_TYPE = {$deletedTypeNone} AND 
				object.TYPE = {$typeFolder} AND ({$rightExists})
		";
		$iterator = $this->connection->query($sqlQuery);
		$subLinks = array();
		foreach ($iterator as $folderRow)
		{
			//prevent possible cycle
			if ($this->isTreeNodeExists($folderRow))
			{
				continue;
			}

			$node = $this->fillTreeData($folderRow);
			$maxVersion = max($maxVersion, $folderRow['SYNC_UPDATE_TIME']->getTimestamp());
			if ($node->isLink() && !$this->isRealObjectExists($node))
			{
				$subLinks[] = $node;
			}
		}

		return [$subLinks, $maxVersion];
	}

	/**
	 * Checks if real node is already in tree. It means that we have source and link in the storage.
	 * So, now we build data only under source.
	 * @param TreeNode $node
	 *
	 * @return bool
	 */
	private function isRealObjectExists(TreeNode $node)
	{
		return isset($this->treeData[$node->realObjectId]);
	}

	private function isTreeNodeExists(array $folderRow)
	{
		if (!isset($this->treeData[$folderRow['ID']]))
		{
			return false;
		}

		$treeNode = $this->treeData[$folderRow['ID']];
		if(
			$treeNode->id == $folderRow['ID'] &&
			$treeNode->name == $folderRow['NAME'] &&
			$treeNode->parentId == $folderRow['PARENT_ID'] &&
			$treeNode->realObjectId == $folderRow['REAL_OBJECT_ID']
		)
		{
			return true;
		}

		return false;
	}

	private function fillTreeData(array $folderRow)
	{
		$isReplica = false;
		if (isset($this->treeData[$folderRow['REAL_OBJECT_ID']]))
		{
			$isReplica = true;
		}

		$this->treeData[$folderRow['ID']] = new TreeNode(
			$folderRow['ID'],
			$folderRow['NAME'],
			$folderRow['PARENT_ID'],
			$folderRow['REAL_OBJECT_ID']
		);

		$this->treeData[$folderRow['ID']]->setTree($this->treeData);

		if ($isReplica)
		{
			$this->treeData[$folderRow['ID']]->markAsReplica();
		}

		if($this->treeData[$folderRow['ID']]->isLink())
		{
			$this->treeData[$folderRow['ID']]->setCreateDate($folderRow['CREATE_TIME']);
			$this->treeData[TreeNode::TREE_SYMLINK_PREFIX . $folderRow['REAL_OBJECT_ID']] = $this->treeData[$folderRow['ID']];
		}

		return $this->treeData[$folderRow['ID']];
	}

	public function getPath($id, $getDirectPathIfPossible = false)
	{
		if(!isset($this->treeData[$id]))
		{
			return null;
		}

		$path = null;
		if ($getDirectPathIfPossible)
		{
			$path = $this->treeData[$id]->getPathWithoutFirstLink();
		}

		return $path?: $this->treeData[$id]->getPath();
	}

	protected function requireActualPathByObjectId(int $objectId, int $objectSyncVersion, bool $getDirectPathIfPossible = false): ?string
	{
		if ($objectSyncVersion > $this->treeVersion)
		{
			$this->flushTreeCache();
			$this->loadTree();
		}

		return $this->getPath($objectId, $getDirectPathIfPossible);
	}

	protected function getPathByObject(BaseObject $object)
	{
		if ($object instanceof Folder)
		{
			return $this->requireActualPathByObjectId(
				$object->getId(), $object->getSyncUpdateTime()->getTimestamp()
			);
		}

		//we don't use requireActualPathByObjectId for parent because it'll add additional query for every file.
		//above we cover just one case when we have folder with new version. http://jabber.bx/view.php?id=94730
		$parentPath = $this->getPath($object->getParentId());
		if(!$parentPath)
		{
			return null;
		}

		return $parentPath . $object->getName();
	}

	public function checkOpportunityToSkipRights()
	{
		return $this->checkRootNodeReadRights() && !$this->checkNegativeRightsInSubTree();
	}

	private function checkRootNodeReadRights()
	{
		$rootObjectId = $this->storage->getRootObjectId();

		return Driver::getInstance()->getRightsManager()->hasSimpleRight($this->userId, $rootObjectId);
	}

	private function checkNegativeRightsInSubTree()
	{
		$rootObjectId = $this->storage->getRootObjectId();
		$userId = $this->userId;
		$intranetUserCode = $this->connection->getSqlHelper()->forSql('IU' . $userId);
		$simpleUserCode = $this->connection->getSqlHelper()->forSql('U' . $userId);

		$hasNegativeRights = $this->connection->queryScalar("
			SELECT 'x'
			FROM b_disk_right r
			INNER JOIN b_disk_object_path path ON path.OBJECT_ID = r.OBJECT_ID
			INNER JOIN b_user_access uaccess ON uaccess.ACCESS_CODE = r.ACCESS_CODE
			WHERE path.PARENT_ID = {$rootObjectId} AND uaccess.USER_ID = {$userId} AND r.NEGATIVE = 1 AND
			(uaccess.ACCESS_CODE = '{$intranetUserCode}' OR uaccess.ACCESS_CODE = '{$simpleUserCode}')
		");

		return (bool)$hasNegativeRights;
	}
}