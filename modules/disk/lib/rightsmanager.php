<?php

namespace Bitrix\Disk;

use Bitrix\Disk\Access\AccessCodeEnum;
use Bitrix\Disk\Document\TrackedObject;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\Favorite\FavoriteReconcileScheduler;
use Bitrix\Disk\Internal\Service\HtmlEditor\AccessChangeNotifier;
use Bitrix\Disk\Internal\Service\Rights\BatchRightsEventPolicy;
use Bitrix\Disk\Internal\Service\Sync\Access\RightsAccessPublisher;
use Bitrix\Disk\Internal\Service\Sync\Access\SharingAccessPublisher;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UploadCleanup\MarkerService;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Disk\Internals\Error\IErrorable;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\Rights\SetupSession;
use Bitrix\Disk\Internals\Rights\Table\TmpSimpleRight;
use Bitrix\Disk\Internals\RightTable;
use Bitrix\Disk\Internals\SimpleRightTable;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\MysqlCommonConnection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\Event;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Collection;
use WeakMap;

class RightsManager implements IErrorable
{
	public const ERROR_COULD_NOT_SET_NEGATIVE_RIGHT = 'DISK_RIGHTS_22002';

	public const OP_READ      = 'disk_read';
	public const OP_ADD       = 'disk_add';
	public const OP_EDIT      = 'disk_edit';
	public const OP_SHARING   = 'disk_sharing';
	public const OP_DELETE    = 'disk_delete';
	public const OP_DESTROY   = 'disk_destroy';
	public const OP_RESTORE   = 'disk_restore';
	public const OP_SETTINGS  = 'disk_settings';
	public const OP_RIGHTS    = 'disk_rights';
	public const OP_START_BP  = 'disk_start_bp';
	public const OP_CREATE_WF = 'disk_create_wf';

	public const TASK_READ    = 'disk_access_read';
	public const TASK_EDIT    = 'disk_access_edit';
	public const TASK_ADD     = 'disk_access_add';
	public const TASK_SHARING = 'disk_access_sharing';
	public const TASK_READ_SHARING = 'disk_access_read_sharing';
	public const TASK_FULL    = 'disk_access_full';

	public const DOMAIN_SHARING = 'share';
	public const DOMAIN_BIZPROC = 'bp';
	public const DOMAIN_BASE    = null;
	private const OBJECT_IDS_CHUNK_SIZE = 500;

	private int $backgroundJobPriority = 10_000;

	/** @var  ErrorCollection */
	protected $errorCollection;
	protected UnifiedLinkAccessService $unifiedLinkAccessService;
	/** @var  array */
	protected $accessTasks;
	/** @var array  */
	private $operationsByTask = [];
	/** @var array<int, bool> */
	private array $readableTaskIdMap = [];
	private ?RightsAccessPublisher $accessPublisher = null;
	private ?SharingAccessPublisher $sharingPublisher = null;
	/** @var WeakMap<AuditTransaction, array<int, true>>|null objects whose sharing is published on commit */
	private ?WeakMap $sharingPendingOnCommit = null;
	/**
	 * @var WeakMap<AuditTransaction, array<int, array{BaseObject, array, int}>>|null the last edit of rights of every
	 *      object, recalculated once on commit
	 */
	private ?WeakMap $recalculationsPendingOnCommit = null;
	/** @var array<int, int> recalculations of rights scheduled in this process and not run yet, by object */
	private array $pendingRecalculations = [];
	/** @var array<int, string[]> codes a recalculation left the object with, for the next one of it */
	private array $codesLeftByRecalculation = [];

	private array $unifiedLinkAccessLevelToOperationsMap = [
		UnifiedLinkAccessLevel::Read->value => [
			self::OP_READ,
		],
		UnifiedLinkAccessLevel::Edit->value => [
			self::OP_READ,
			self::OP_ADD,
			self::OP_EDIT,
			self::OP_DELETE,
			self::OP_START_BP,
		],
	];

	/** @var array<string, array<int, UnifiedLinkAccessLevel>> */
	private ?array $opToUnifiedLinkAccessLevelsMap = null;

	public function __construct()
	{
		$this->errorCollection = new ErrorCollection();
		$this->unifiedLinkAccessService = ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);
	}

	/**
	 * Rewrite if exists.
	 * @param BaseObject|BaseObject $object
	 * @param array $rights
	 * @param bool $isServiceEdit The rights are carried over to an object the same operation has just
	 *        created (a move into another storage, a copy of a group). Such an edit publishes no change
	 *        of sharing: the client learns of the object from the record of its creation.
	 * @return bool
	 * @throws SystemException
	 * @throws LoaderException
	 */
	public function set(
		BaseObject $object,
		array $rights,
		?AuditTransaction $auditTransaction = null,
		bool $isServiceEdit = false,
	)
	{
		if (!$this->revokeCleanupBeforeRightsMutation($object))
		{
			return false;
		}

		$isSet = $this->setInternal(
			$object,
			$rights,
			$this->getAccessPublisher()->captureCodes($object->getId()),
			$auditTransaction,
			$isServiceEdit ? null : $this->getSharingPublisher()->captureTargets($object),
		);
		$this->scheduleFavoriteReconcile($object, $auditTransaction);

		return $isSet;
	}

	/**
	 * @param array $rights
	 * @param string[] $codesBeforeEdit Codes of the object as they stood before the edit began. They are
	 *        a parameter and not read here, because a caller that tears the rows of the object down
	 *        itself begins the edit earlier than this method: the codes of an object are those of the
	 *        nearest ancestor carrying a readable right, and deleting its rows moves that ancestor.
	 * @param array|null $targetsBeforeEdit Targets of sharing of the object before the edit, read by
	 *        {@see SharingAccessPublisher::captureTargets()} for the same reason. Null publishes no
	 *        change of sharing.
	 * @throws SystemException
	 * @throws LoaderException
	 */
	private function setInternal(
		BaseObject $object,
		array $rights,
		array $codesBeforeEdit,
		?AuditTransaction $auditTransaction = null,
		?array $targetsBeforeEdit = null,
	): bool
	{
		$this->checkUseInternalsRightsOnStorage($object, $rights);
		$this->errorCollection->clear();

		foreach($rights as &$right)
		{
			if (empty($right['OBJECT_ID']))
			{
				$right['OBJECT_ID'] = $object->getId();
			}
			if (!isset($right['NEGATIVE']))
			{
				$right['NEGATIVE'] = 0;
			}
		}
		unset($right);

		$rights = $this->uniqualizeRightsOnObject($rights);
		$rights = $this->cleanWrongNegativeRights($object, $rights);

		$this->deleteInternal($object);
		if(!$this->insertRightsInternal($object, $rights))
		{
			return false;
		}

		$this->publishSharing($object, $targetsBeforeEdit, $codesBeforeEdit, $auditTransaction);

		$this->scheduleRecalculation($object, $rights, $codesBeforeEdit, $auditTransaction);

		return true;
	}

	/**
	 * BaseObject is leaf (does not have children)
	 * @param \Bitrix\Disk\BaseObject|BaseObject $object
	 * @param array                      $rights
	 * @throws \Bitrix\Main\SystemException
	 * @return bool
	 */
	public function setAsNewLeaf(
		BaseObject $object,
		array $rights,
		?AuditTransaction $auditTransaction = null,
	)
	{
		$this->checkUseInternalsRightsOnStorage($object, $rights);
		$this->errorCollection->clear();

		foreach($rights as &$right)
		{
			if (empty($right['OBJECT_ID']))
			{
				$right['OBJECT_ID'] = $object->getId();
			}
			if (!isset($right['NEGATIVE']))
			{
				$right['NEGATIVE'] = 0;
			}
		}
		unset($right);

		$rights = $this->uniqualizeRightsOnObject($rights);
		$rights = $this->cleanWrongNegativeRights($object, $rights);

		if(!$this->insertRightsInternal($object, $rights))
		{
			return false;
		}

		// Nothing is published to the journal of changes here. A new leaf has no audience of its own to
		// lose: the object is being created, so the only codes such a record could carry are the ones it
		// carries now, and those are exactly the readers the record of its creation already reaches.
		$simpleBuilder = new SimpleReBuilder($object, $rights);
		// Under the root transaction a savepoint of finish() buys nothing: its failure always rolls the root back,
		// and a server-side rollback (deadlock) would have destroyed the savepoint anyway.
		$finishRightsInCallerTransaction = $auditTransaction?->ownsRootTransaction() === true;
		$simpleBuilder->runAsNewLeaf($finishRightsInCallerTransaction);

		$recalculateRights = function () use ($object): void {
			Driver::getInstance()->getIndexManager()->recalculateRights($object);
			$this->clearStorageListCachesForRootObject($object);
		};
		if ($auditTransaction !== null)
		{
			$auditTransaction->addAfterCommit($recalculateRights);
		}
		else
		{
			$recalculateRights();
		}

		return true;
	}

	/**
	 * The codes of the object as the rights hold them now, to be handed to {@see setAfterMove()} once
	 * the object has been moved.
	 *
	 * Called by the caller of the move and before the move: this is the last moment the audience of the
	 * old place can be read at all. The move rewrites the tree of paths, and the codes of an object are
	 * those of the nearest ancestor in it carrying a readable right of its own.
	 *
	 * @return string[]
	 */
	public function captureCodesBeforeMove(BaseObject $object): array
	{
		return $this->getAccessPublisher()->captureCodes($object->getId());
	}

	/**
	 * Recalculate rights after move
	 * @param \Bitrix\Disk\BaseObject|BaseObject $object
	 * @param string[] $codesBeforeMove Codes of the object as {@see captureCodesBeforeMove()} read them
	 *        while it still lay in its old place. Required rather than read here, and required rather
	 *        than defaulted: read here they would already be the codes of the new place, and a reader
	 *        who lost the object together with the move would be addressed by nothing at all - a caller
	 *        that forgets them is better off failing than publishing to the wrong audience in silence.
	 * @return bool
	 */
	public function setAfterMove(
		BaseObject $object,
		array $codesBeforeMove,
		?AuditTransaction $auditTransaction = null,
	)
	{
		$this->errorCollection->clear();

		$existsRights = $this->getSpecificRights($object);
		$rights = $this->cleanWrongNegativeRights($object, $this->uniqualizeRightsOnObject($existsRights));

		$this->deleteInternal($object);
		if(!$this->insertRightsInternal($object, $rights))
		{
			return false;
		}

		$this->scheduleRecalculation($object, $rights, $codesBeforeMove, $auditTransaction);

		return true;
	}

	/**
	 * Recalculates the simple rights of the subtree in the background and publishes the boundary of access
	 * the recalculation moved.
	 *
	 * Several edits of the rights of one object may be made in one hit before any of their recalculations
	 * runs. Every edit rewrites b_disk_right at once, so the recalculations run when the rights already
	 * describe the last edit, while the simple rights still stand before the first one. Neither the codes
	 * captured in the hit nor those read through the rights tell the states in between: a revocation that
	 * follows a grant would be compared with the state before the grant and kept silent towards the very
	 * reader it took the object from. So a recalculation followed by another one of the same object hands
	 * the codes it computed to that one, as the codes before its edit.
	 *
	 * Inside a transaction the edits of one object are one save: nobody sees the states between them, since
	 * none of them is committed. A change of role tears the rights of a sharing down and appends them again,
	 * and a recalculation of each step would publish a boundary that only the intermediate state moved. So
	 * the object is recalculated once after the commit, with the rights of its last edit, and compared with
	 * the codes its first edit captured.
	 *
	 * @param string[] $codesBeforeEdit Codes of the object captured before the edit began.
	 */
	private function scheduleRecalculation(
		BaseObject $object,
		array $rights,
		array $codesBeforeEdit,
		?AuditTransaction $auditTransaction,
	): void
	{
		if ($auditTransaction === null)
		{
			$this->addRecalculationJob($object, $rights, $codesBeforeEdit, --$this->backgroundJobPriority);

			return;
		}

		$objectId = (int)$object->getId();
		$this->recalculationsPendingOnCommit ??= new WeakMap();
		$pendingEdits = $this->recalculationsPendingOnCommit[$auditTransaction] ?? [];
		$isFirstEditOfTheSave = !isset($pendingEdits[$objectId]);
		// the place of the last edit in the queue: the recalculation of a child edited after its parent must
		// still run after that of the parent, which rewrites the index of the children of a folder
		$pendingEdits[$objectId] = [$object, $rights, --$this->backgroundJobPriority];
		$this->recalculationsPendingOnCommit[$auditTransaction] = $pendingEdits;
		if (!$isFirstEditOfTheSave)
		{
			return;
		}

		$takeLastEdit = function () use ($auditTransaction, $objectId): ?array {
			$pendingEdits = $this->recalculationsPendingOnCommit[$auditTransaction] ?? [];
			$lastEdit = $pendingEdits[$objectId] ?? null;
			unset($pendingEdits[$objectId]);
			$this->recalculationsPendingOnCommit[$auditTransaction] = $pendingEdits;

			return $lastEdit;
		};
		$auditTransaction->addAfterCommit(function () use ($takeLastEdit, $codesBeforeEdit): void {
			$lastEdit = $takeLastEdit();
			if ($lastEdit === null)
			{
				return;
			}

			[$lastObject, $lastRights, $priority] = $lastEdit;
			$this->addRecalculationJob($lastObject, $lastRights, $codesBeforeEdit, $priority);
		});
		$auditTransaction->addCompensation(static function () use ($takeLastEdit): void {
			$takeLastEdit();
		});
	}

	/**
	 * @param string[] $codesBeforeEdit
	 */
	private function addRecalculationJob(
		BaseObject $object,
		array $rights,
		array $codesBeforeEdit,
		int $priority,
	): void
	{
		$objectId = (int)$object->getId();
		$accessPublisher = $this->getAccessPublisher();

		$backgroundJob = function () use ($object, $objectId, $rights, $accessPublisher, $codesBeforeEdit): void {
			$codesLeftByPrecedingEdit = $this->codesLeftByRecalculation[$objectId] ?? null;
			unset($this->codesLeftByRecalculation[$objectId]);
			$this->forgetPendingRecalculation($objectId);
			$isFollowedByAnotherEdit = isset($this->pendingRecalculations[$objectId]);

			$simpleBuilder = new SimpleReBuilder($object, $rights);
			$setupSessionId = $simpleBuilder->getSetupSessionId();
			$accessPublisher->rememberCapture(
				$setupSessionId,
				$objectId,
				$codesLeftByPrecedingEdit ?? $codesBeforeEdit,
			);

			$simpleBuilder->run();
			if ($object instanceof File)
			{
				AccessChangeNotifier::schedule((int)$object->getRealObjectId());
			}

			$codesAfter = null;
			if ($isFollowedByAnotherEdit)
			{
				$codesAfter = $accessPublisher->codesOfRecalculated($objectId, $simpleBuilder->getAccessCodes());
				if ($codesAfter !== null)
				{
					$this->codesLeftByRecalculation[$objectId] = $codesAfter;
				}
			}

			$accessPublisher->publishRecalculated($setupSessionId, $objectId, $codesAfter);

			Driver::getInstance()->getIndexManager()->recalculateRights($object);
			$this->clearStorageListCachesForRootObject($object);
		};
		$this->pendingRecalculations[$objectId] = ($this->pendingRecalculations[$objectId] ?? 0) + 1;
		Application::getInstance()->addBackgroundJob($backgroundJob, [], $priority);
	}

	private function forgetPendingRecalculation(int $objectId): void
	{
		$pending = ($this->pendingRecalculations[$objectId] ?? 0) - 1;
		if ($pending > 0)
		{
			$this->pendingRecalculations[$objectId] = $pending;
		}
		else
		{
			unset($this->pendingRecalculations[$objectId]);
		}
	}

	/**
	 * One save may edit the rights of an object several times: a change of role tears the rights of a
	 * sharing down and appends them again. Inside a transaction the targets are compared once, after the
	 * commit, against those the first edit found, and the record goes to the readers before that edit.
	 */
	private function publishSharing(
		BaseObject $object,
		?array $targetsBeforeEdit,
		array $codesBeforeEdit,
		?AuditTransaction $auditTransaction,
	): void
	{
		if ($targetsBeforeEdit === null)
		{
			return;
		}

		$sharingPublisher = $this->getSharingPublisher();
		if ($auditTransaction === null)
		{
			$sharingPublisher->publishIfChanged($object, $targetsBeforeEdit, $codesBeforeEdit);

			return;
		}

		$objectId = (int)$object->getId();
		$this->sharingPendingOnCommit ??= new WeakMap();
		$pendingObjectIds = $this->sharingPendingOnCommit[$auditTransaction] ?? [];
		if (isset($pendingObjectIds[$objectId]))
		{
			return;
		}
		$pendingObjectIds[$objectId] = true;
		$this->sharingPendingOnCommit[$auditTransaction] = $pendingObjectIds;

		$forget = function () use ($auditTransaction, $objectId): void {
			$pendingObjectIds = $this->sharingPendingOnCommit[$auditTransaction] ?? [];
			unset($pendingObjectIds[$objectId]);
			$this->sharingPendingOnCommit[$auditTransaction] = $pendingObjectIds;
		};
		$auditTransaction->addAfterCommit(static function () use (
			$forget,
			$sharingPublisher,
			$object,
			$targetsBeforeEdit,
			$codesBeforeEdit,
		): void {
			$forget();
			$sharingPublisher->publishIfChanged($object, $targetsBeforeEdit, $codesBeforeEdit);
		});
		$auditTransaction->addCompensation($forget);
	}

	private function getAccessPublisher(): RightsAccessPublisher
	{
		return $this->accessPublisher ??= new RightsAccessPublisher();
	}

	protected function getSharingPublisher(): SharingAccessPublisher
	{
		return $this->sharingPublisher ??= new SharingAccessPublisher();
	}

	private function clearStorageListCachesForRootObject(BaseObject $object): void
	{
		if (!$object->isRoot())
		{
			return;
		}

		$object->getStorage()?->clearStorageListCaches();
	}

	/**
	 * Use only after move object.
	 * @param \Bitrix\Disk\BaseObject|BaseObject $object
	 * @param array                      $rights
	 * @return array
	 */
	private function cleanWrongNegativeRights(BaseObject $object, array $rights)
	{
		$dataSetOfRights = new DataSetOfRights($rights);
		$negativeRights = $dataSetOfRights->filterNegative();

		if ($negativeRights->isEmpty())
		{
			//there is only positive rights
			return $rights;
		}

		$validNegativeRights = [];
		$dataSetOfParentRights = new DataSetOfRights($this->getParentsRights($object->getId()));
		$positiveParentRights = $dataSetOfParentRights->filterPositive();

		foreach ($negativeRights as $negativeRight)
		{
			if ($positiveParentRights->isExists([
				'ACCESS_CODE' => $negativeRight['ACCESS_CODE'],
				'TASK_ID' => $negativeRight['TASK_ID'],
			]))
			{
				$validNegativeRights[] = $negativeRight;
			}
		}

		return array_merge($dataSetOfRights->filterPositive()->toArray(), $validNegativeRights);
	}

	public function getSpecificRights(BaseObject $object)
	{
		return RightTable::getList([
			'filter' => [
				'OBJECT_ID' => $object->getId(),
			],
		])->fetchAll();
	}

	public function getAllListNormalizeRights(BaseObject $object)
	{
		$query = new Query(RightTable::getEntity());
		$rights = $query
			->setSelect(['*', 'DEPTH_LEVEL' => 'PATH_PARENT.DEPTH_LEVEL'])
			->setFilter([
				'PATH_PARENT.OBJECT_ID' => $object->getId(),
			])
			->exec()
			->fetchAll()
		;
		Collection::sortByColumn($rights, ['DEPTH_LEVEL' => SORT_DESC]);

		return $this->uniqualizeRightsOnChain($rights);
	}

	public function getAllListNormalizeRightsForUserId(BaseObject $object, $userId)
	{
		$query = new Query(RightTable::getEntity());
		$rights = $query
			->setSelect(['*', 'DEPTH_LEVEL' => 'PATH_PARENT.DEPTH_LEVEL'])
			->setFilter([
				'PATH_PARENT.OBJECT_ID' => $object->getId(),
				'USER_ACCESS.USER_ID' => $userId,
			])
			->exec()
			->fetchAll()
		;
		Collection::sortByColumn($rights, ['DEPTH_LEVEL' => SORT_DESC]);

		return $this->uniqualizeRightsOnChain($rights);
	}

	public function delete(BaseObject $object)
	{
		if (!$this->revokeCleanupBeforeRightsMutation($object))
		{
			return false;
		}

		$codesBeforeEdit = $this->getAccessPublisher()->captureCodes($object->getId());
		$targetsBeforeEdit = $this->getSharingPublisher()->captureTargets($object);

		if(!$this->deleteInternal($object))
		{
			return false;
		}

		$isSet = $this->setInternal($object, [], $codesBeforeEdit, targetsBeforeEdit: $targetsBeforeEdit);
		$this->scheduleFavoriteReconcile($object);

		return $isSet;
	}

	public function deleteByDomain(
		BaseObject $object,
		$domain,
		?AuditTransaction $auditTransaction = null,
	)
	{
		if(empty($domain))
		{
			return false;
		}
		if (!$this->revokeCleanupBeforeRightsMutation($object))
		{
			return false;
		}

		$codesBeforeEdit = $this->getAccessPublisher()->captureCodes($object->getId());
		$targetsBeforeEdit = $this->getSharingPublisher()->captureTargets($object);

		if(!$this->deleteInternal($object, $domain))
		{
			return false;
		}
		if(Application::getConnection()->getAffectedRowsCount() <= 0)
		{
			//todo we don't need to recalc rights
			return true;
		}

		$isSet = $this->setInternal(
			$object,
			$this->getSpecificRights($object),
			$codesBeforeEdit,
			$auditTransaction,
			$targetsBeforeEdit,
		);
		$this->scheduleFavoriteReconcile($object);

		return $isSet;
	}

	public function append(
		BaseObject $object,
		array $rights,
		?AuditTransaction $auditTransaction = null,
	)
	{
		$rights = array_merge($this->getSpecificRights($object), $rights);
		if ($auditTransaction === null && AuditTransaction::isActive())
		{
			return AuditTransaction::run(fn(AuditTransaction $owner) => $this->set($object, $rights, $owner));
		}

		return $this->set($object, $rights, $auditTransaction);
	}

	/**
	 * Favorite marks of the subtree are reconciled with the access after the answer; the edit is not held up.
	 * The append edits through {@see set()}, so it is scheduled there.
	 */
	private function scheduleFavoriteReconcile(BaseObject $object, ?AuditTransaction $auditTransaction = null): void
	{
		$objectId = (int)$object->getId();
		if ($auditTransaction?->ownsRootTransaction() === true)
		{
			$auditTransaction->addAfterConfirmedCommit(
				static fn() => FavoriteReconcileScheduler::getInstance()->scheduleSubtree($objectId),
			);

			return;
		}

		FavoriteReconcileScheduler::getInstance()->scheduleSubtree($objectId);
	}

	private function revokeCleanupBeforeRightsMutation(BaseObject $object): bool
	{
		$cleanupObject = $object->getRealObject();
		$cleanupObjectId = (int)($cleanupObject?->getId() ?: $object->getId());
		if ((new MarkerService())->revokeBeforeUse(
			$cleanupObjectId,
			$cleanupObject?->getUploadCleanupMarkerPresenceHint(),
		))
		{
			return true;
		}

		$this->errorCollection->clear();
		$this->errorCollection->addOne(new Error(MarkerService::ERROR_FILE_IS_BEING_REMOVED));

		return false;
	}

	public function hasSimpleRight(int $userId, int $objectId): bool
	{
		$userId = (int)$userId;
		$objectId = (int)$objectId;

		if ($userId <= 0 || $objectId <= 0)
		{
			return false;
		}

		$checkpointObjectId = $this->findNearestCheckpointObjectId($objectId);
		if ($checkpointObjectId === null)
		{
			return false;
		}

		$tableObject = ObjectTable::getTableName();
		$tableSimpleRight = SimpleRightTable::getTableName();
		$accessCodeCreator = AccessCodeEnum::CREATOR->value;
		$accessCodeAuthorizedUser = AccessCodeEnum::AUTHORIZED_USER->value;

		$connection = Application::getConnection();
		$sql = <<<SQL
			SELECT 'x'
			FROM {$tableObject} object_table
			WHERE object_table.ID = {$objectId}
				AND EXISTS (
					SELECT 1
					FROM {$tableSimpleRight} simple_right
					WHERE simple_right.OBJECT_ID = {$checkpointObjectId}
						AND (
							(simple_right.ACCESS_CODE = '{$accessCodeCreator}' AND object_table.CREATED_BY = {$userId})
							OR simple_right.ACCESS_CODE = '{$accessCodeAuthorizedUser}'
							OR simple_right.ACCESS_CODE IN (
								SELECT ACCESS_CODE
								FROM b_user_access
								WHERE USER_ID = {$userId}
							)
						)
				)
			SQL;

		return (bool)$connection->queryScalar($sql);
	}

	/**
	 * Returns task identifiers that contain the read operation.
	 *
	 * @return int[]
	 */
	public function getReadableTaskIds(): array
	{
		if (!$this->readableTaskIdMap)
		{
			foreach ($this->getTasks() as $task)
			{
				$taskId = (int)$task['ID'];
				if ($this->containsOperationInTask(self::OP_READ, $taskId))
				{
					$this->readableTaskIdMap[$taskId] = true;
				}
			}
			unset($task);
		}

		return array_keys($this->readableTaskIdMap);
	}

	/**
	 * Returns effective simple-right access codes for the object via the nearest checkpoint snapshot.
	 *
	 * @param int $objectId
	 * @return string[]
	 */
	public function getSimpleRightAccessCodesForObject(int $objectId): array
	{
		$checkpointObjectId = $this->findNearestCheckpointObjectId($objectId);
		if ($checkpointObjectId === null)
		{
			return [];
		}

		return $this->getSimpleRightAccessCodesOfCheckpoint($checkpointObjectId);
	}

	/**
	 * Returns simple-right access codes of the checkpoint snapshot {@see findNearestCheckpointObjectId()}.
	 *
	 * @param int $checkpointObjectId
	 * @return string[]
	 */
	public function getSimpleRightAccessCodesOfCheckpoint(int $checkpointObjectId): array
	{
		$permissions = [];
		$query = SimpleRightTable::getList([
			'select' => ['ACCESS_CODE'],
			'filter' => ['OBJECT_ID' => $checkpointObjectId],
		]);
		while ($row = $query->fetch())
		{
			$permissions[] = (string)$row['ACCESS_CODE'];
		}

		return array_values(array_unique($permissions));
	}

	public function findNearestCheckpointObjectId(int $objectId): ?int
	{
		$objectId = (int)$objectId;
		$readableTaskIds = $this->getReadableTaskIds();
		if ($objectId <= 0 || empty($readableTaskIds))
		{
			return null;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableObjectPath = $sqlHelper->quote(ObjectPathTable::getTableName());
		$tableRight = $sqlHelper->quote(RightTable::getTableName());
		$readableTaskIdsSql = implode(', ', array_map('intval', $readableTaskIds));

		$sql = <<<SQL
			SELECT path.PARENT_ID
			FROM {$tableObjectPath} path
			WHERE path.OBJECT_ID = {$objectId}
				AND EXISTS (
					SELECT 1
					FROM {$tableRight} readable_right
					WHERE readable_right.OBJECT_ID = path.PARENT_ID
						AND readable_right.TASK_ID IN ({$readableTaskIdsSql})
				)
			ORDER BY path.DEPTH_LEVEL ASC
			SQL;

		$row = $connection->query($sqlHelper->getTopSql($sql, 1))->fetch();

		return $row ? (int)$row['PARENT_ID'] : null;
	}

	/**
	 * Is there a checkpoint standing strictly inside the subtree, and nothing else about it.
	 *
	 * A query of its own and not the batch above with a limit of one: the batch joins b_disk_object for the
	 * columns of a listing, which costs a primary key lookup on every closure row and is thrown away whole
	 * by a caller that only asks whether such a row exists.
	 */
	public function hasCheckpointDescendant(int $rootObjectId): bool
	{
		$rootObjectId = (int)$rootObjectId;
		$readableTaskIds = $this->getReadableTaskIds();
		if ($rootObjectId <= 0 || empty($readableTaskIds))
		{
			return false;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableObjectPath = $sqlHelper->quote(ObjectPathTable::getTableName());
		$tableRight = $sqlHelper->quote(RightTable::getTableName());
		$readableTaskIdsSql = implode(', ', array_map('intval', $readableTaskIds));

		$sql = <<<SQL
			SELECT 1
			FROM {$tableObjectPath} path
			WHERE
				path.PARENT_ID = {$rootObjectId}
				AND path.OBJECT_ID <> {$rootObjectId}
				AND EXISTS (
					SELECT 1
					FROM {$tableRight} readable_right
					WHERE readable_right.OBJECT_ID = path.OBJECT_ID
						AND readable_right.TASK_ID IN ({$readableTaskIdsSql})
				)
			SQL;

		return $connection->query($sqlHelper->getTopSql($sql, 1))->fetch() !== false;
	}

	public function getCheckpointDescendantsBatch(
		int $rootObjectId,
		int $lastDepthLevel = 0,
		int $lastObjectId = 0,
		int $limit = 1000,
	): array {
		$rootObjectId = (int)$rootObjectId;
		$lastDepthLevel = (int)$lastDepthLevel;
		$lastObjectId = (int)$lastObjectId;
		$limit = max(1, (int)$limit);
		$readableTaskIds = $this->getReadableTaskIds();
		if ($rootObjectId <= 0 || empty($readableTaskIds))
		{
			return [];
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableObjectPath = $sqlHelper->quote(ObjectPathTable::getTableName());
		$tableObject = $sqlHelper->quote(ObjectTable::getTableName());
		$tableRight = $sqlHelper->quote(RightTable::getTableName());
		$readableTaskIdsSql = implode(', ', array_map('intval', $readableTaskIds));
		$seekCondition = '';
		if ($lastDepthLevel > 0 || $lastObjectId > 0)
		{
			$seekCondition = "
				AND (
					path.DEPTH_LEVEL > {$lastDepthLevel}
					OR (path.DEPTH_LEVEL = {$lastDepthLevel} AND path.OBJECT_ID > {$lastObjectId})
				)
			";
		}

		$sql = <<<SQL
			SELECT
				path.OBJECT_ID AS ID,
				object_table.PARENT_ID,
				object_table.TYPE,
				path.DEPTH_LEVEL
			FROM {$tableObjectPath} path
				INNER JOIN {$tableObject} object_table ON object_table.ID = path.OBJECT_ID
			WHERE
				path.PARENT_ID = {$rootObjectId}
				AND path.OBJECT_ID <> {$rootObjectId}
				{$seekCondition}
				AND EXISTS (
					SELECT 1
					FROM {$tableRight} readable_right
					WHERE readable_right.OBJECT_ID = path.OBJECT_ID
						AND readable_right.TASK_ID IN ({$readableTaskIdsSql})
				)
			ORDER BY path.DEPTH_LEVEL ASC, path.OBJECT_ID ASC
			SQL;

		return $connection->query($sqlHelper->getTopSql($sql, $limit))->fetchAll();
	}

	public function revokeByAccessCodes(BaseObject $object, array $accessCodes)
	{
		if (empty($accessCodes))
		{
			return true;
		}

		$rights = $this->getSpecificRights($object);
		$isUnset = false;

		foreach ($rights as $id => $right)
		{
			if (in_array($right['ACCESS_CODE'], $accessCodes))
			{
				unset($rights[$id]);
				$isUnset = true;
			}
		}

		if (!$isUnset)
		{
			return true;
		}

		return $this->set($object, $rights);
	}

	/**
	 * Takes the granting rows of the base domain on the given codes and task away and leaves every other
	 * row of the object where it is.
	 *
	 * A caller that instead reads the whole set, drops what it wants gone and writes the remainder back
	 * with {@see self::set()} loses every row written in between - a row of a sharing, for one - because
	 * the snapshot it filters was read before that row existed. Rows are named by what they hold and not
	 * by their identifiers: every write on an object rewrites its rows, so an identifier read a moment
	 * earlier points at nothing.
	 *
	 * @param string[] $accessCodes
	 * @return bool
	 */
	public function deleteBaseDomainRights(
		BaseObject $object,
		array $accessCodes,
		$taskId,
		?AuditTransaction $auditTransaction = null,
	)
	{
		$accessCodes = array_values(array_unique(array_filter(
			array_map(static fn($accessCode): string => trim((string)$accessCode), $accessCodes),
			static fn(string $accessCode): bool => $accessCode !== '',
		)));
		$taskId = (int)$taskId;
		if (!$accessCodes || $taskId <= 0)
		{
			return true;
		}

		if (!$this->revokeCleanupBeforeRightsMutation($object))
		{
			return false;
		}

		$codesBeforeEdit = $this->getAccessPublisher()->captureCodes($object->getId());
		$targetsBeforeEdit = $this->getSharingPublisher()->captureTargets($object);

		// one statement: deleting row by row, a failure midway would leave a part of the rows deleted with
		// neither the recalculation nor the record of the journal the rewrite below makes
		RightTable::deleteByConditions([
			'=OBJECT_ID' => $object->getId(),
			'@ACCESS_CODE' => $accessCodes,
			'=TASK_ID' => $taskId,
			'=NEGATIVE' => 0,
			['LOGIC' => 'OR', ['=DOMAIN' => null], ['=DOMAIN' => '']],
		]);
		// The rows the folded subtree verdicts were read off are gone.
		DiskSecurityContext::invalidateSubtreeVerdicts();

		return $this->setInternal(
			$object,
			$this->getSpecificRights($object),
			$codesBeforeEdit,
			$auditTransaction,
			$targetsBeforeEdit,
		);
	}

	/**
	 * Resets simple rights on the object.
	 * Notice: it will be process for long time.
	 * @param BaseObject $object File or Folder.
	 * @return void
	 */
	public function resetSimpleRights(BaseObject $object)
	{
		$rights = $this->getSpecificRights($object);

		$simpleBuilder = new SimpleReBuilder($object, $rights);
		$simpleBuilder->run();
	}

	private function isEqual(array $right1, array $right2)
	{
		return 	$right1['TASK_ID'] == $right2['TASK_ID']
				&& $right1['NEGATIVE'] == $right2['NEGATIVE']
				&& $right1['ACCESS_CODE'] === $right2['ACCESS_CODE'];
	}

	private function isOpposite(array $right1, array $right2)
	{
		return 	$right1['TASK_ID'] == $right2['TASK_ID']
				&& $right1['NEGATIVE'] != $right2['NEGATIVE']
				&& $right1['ACCESS_CODE'] === $right2['ACCESS_CODE'];
	}

	/**
	 * Remove non-unique rights.
	 * And drop pair negative + positive on same task_id + access_code
	 * @param array $rights
	 * @return array
	 */
	private function uniqualizeRightsOnObject(array $rights)
	{
		$idToDelete = [];
		$rights = array_values($rights);
		foreach ($rights as $i => $right)
		{
			foreach(array_slice($rights, $i+1, null, true) as $j => $upRight)
			{
				if($this->isOpposite($right, $upRight))
				{
					$idToDelete[$j] = $j;
					$idToDelete[$i] = $i;
				}
			}
			unset($upRight);
		}
		unset($right);

		foreach($idToDelete as $id)
		{
			unset($rights[$id]);
		}
		unset($id);

		return $this->pickUniqueRights($rights);
	}

	/**
	 * Like uniqualizeRightsOnObject(), but for the chain of an object and its parents, read the way
	 * reformatRightsToOperations() reads it: a negative right revokes the same access code and task granted
	 * on its own level or farther from the object, while the one granted closer to the object outlives it.
	 * @param array $rights Rights with DEPTH_LEVEL, sorted from the farthest parent to the object.
	 * @return array
	 */
	private function uniqualizeRightsOnChain(array $rights): array
	{
		$idToDelete = [];
		$rights = array_values($rights);
		foreach ($rights as $i => $right)
		{
			foreach (array_slice($rights, $i + 1, null, true) as $j => $upRight)
			{
				if (!$this->isOpposite($right, $upRight))
				{
					continue;
				}

				[$negativeId, $positiveId] = empty($right['NEGATIVE']) ? [$j, $i] : [$i, $j];
				$idToDelete[$negativeId] = $negativeId;
				if ((int)$rights[$positiveId]['DEPTH_LEVEL'] >= (int)$rights[$negativeId]['DEPTH_LEVEL'])
				{
					$idToDelete[$positiveId] = $positiveId;
				}
			}
		}

		foreach ($idToDelete as $id)
		{
			unset($rights[$id]);
		}

		return $this->pickUniqueRights($rights);
	}

	private function pickUniqueRights(array $rights): array
	{
		$byKey = [];
		foreach ($rights as $right)
		{
			$uniqueKey = $right['ACCESS_CODE'] . '-' . $right['TASK_ID'] . '-' . $right['NEGATIVE'];
			if (!isset($byKey[$uniqueKey]))
			{
				$byKey[$uniqueKey] = $right;
			}
		}

		return array_values($byKey);
	}

	private function deleteInternal(BaseObject $object, $domain = null)
	{
		$filter = ['OBJECT_ID' => $object->getId()];
		if($domain !== null)
		{
			$filter['DOMAIN'] = $domain;
		}

		RightTable::deleteBatch($filter);
		// The rows the folded subtree verdicts were read off are gone.
		DiskSecurityContext::invalidateSubtreeVerdicts();

		return true;
	}

	public function generateDomain($domain, $id)
	{
		return $domain . '-' . $id;
	}

	public function getSharingDomain($id)
	{
		return $this->generateDomain(self::DOMAIN_SHARING, $id);
	}

	public function getIdBySharingDomain($domain)
	{
		return mb_substr($domain, mb_strlen(self::DOMAIN_SHARING . '-'));
	}

	public function getBizProcDomain($id)
	{
		return $this->generateDomain(self::DOMAIN_BIZPROC, $id);
	}

	/**
	 * Getting array of errors.
	 * @return Error[]
	 */
	public function getErrors()
	{
		return $this->errorCollection->toArray();
	}

	/**
	 * Getting array of errors with the necessary code.
	 * @param string $code Code of error.
	 * @return Error[]
	 */
	public function getErrorsByCode($code)
	{
		return $this->errorCollection->getErrorsByCode($code);
	}

	/**
	 * Getting once error with the necessary code.
	 * @param string $code Code of error.
	 * @return Error
	 */
	public function getErrorByCode($code)
	{
		return $this->errorCollection->getErrorByCode($code);
	}

	public function getOperationsByTask($taskId)
	{
		if(!isset($this->operationsByTask[$taskId]))
		{

			$this->operationsByTask[$taskId] = \CTask::getOperations($taskId, true);
		}

		return $this->operationsByTask[$taskId];
	}

	public function containsOperationInTask($operationName, $taskId)
	{
		return in_array($operationName, $this->getOperationsByTask($taskId));
	}

	public function listOperations()
	{
		static $operations = null;
		if($operations !== null)
		{
			return $operations;
		}

		$refClass = new \ReflectionClass($this);
		foreach($refClass->getConstants() as $name => $value)
		{
			if(mb_substr($name, 0, 3) === 'OP_')
			{
				$operations[$value] = $value;
			}
		}

        return $operations;
	}

	public function getParentsRights($objectId)
	{
		$query = new Query(RightTable::getEntity());
		$rights = $query
			->setSelect(['*', 'DEPTH_LEVEL' => 'PATH_PARENT.DEPTH_LEVEL'])
			->setFilter([
				'PATH_PARENT.OBJECT_ID' => $objectId,
				'!PATH_PARENT.PARENT_ID' => $objectId,
			])
			->exec()
			->fetchAll()
		;
		Collection::sortByColumn($rights, ['DEPTH_LEVEL' => SORT_DESC]);

		return $rights;
	}

	/**
	 * Get available actions for tracked object.
	 * @param TrackedObject $trackedObject Tracked object.
	 * @param int $userId User id.
	 * @return array
	 */
	public function getAvailableActionsByTrackedObject(TrackedObject $trackedObject, int $userId): array
	{
		return [
			'canChangeRights' => $trackedObject->canChangeRights($userId),
			'canRead' => $trackedObject->canRead($userId),
			'canRename' => $trackedObject->canRename($userId),
			'canShare' => $trackedObject->canShare($userId),
			'canUpdate' => $trackedObject->canUpdate($userId),
			'canMarkDeleted' => $trackedObject->canMarkDeleted($userId),
		];
	}

	/**
	 * Get available actions for object.
	 * Remember to use \Bitrix\Disk\Folder::preloadOperationsForSpecifiedObjects for preload operations
	 * if you want to get available actions for many objects under folder.
	 * @param BaseObject $object File or Folder.
	 * @param SecurityContext $securityContext Security context.
	 * @return array
	 */
	public function getAvailableActions(BaseObject $object, SecurityContext $securityContext): array
	{
		$rights = [
			'canChangeRights' => $object->canChangeRights($securityContext),
			'canRead' => $object->canRead($securityContext),
			'canRename' => $object->canRename($securityContext),
			'canShare' => $object->canShare($securityContext),
		];
		if ($object->isDeleted())
		{
			$rights['canDelete'] = $object->canDelete($securityContext);
			$rights['canRestore'] = $object->canRestore($securityContext);
		}
		else
		{
			$rights['canDelete'] = $object->canDelete($securityContext);
			$rights['canMarkDeleted'] = $object->canMarkDeleted($securityContext);
		}

		if ($object instanceof Folder)
		{
			$rights['canAdd'] = $object->canAdd($securityContext);
		}

		if ($object instanceof File)
		{
			$rights['canUpdate'] = $object->canUpdate($securityContext);
			$rights['canLock'] = false;
			$rights['canUnlock'] = false;

			if (Configuration::isEnabledObjectLock())
			{
				$rights['canLock'] = $object->canLock($securityContext);
				$rights['canUnlock'] = $object->canUnlock($securityContext);
			}
		}

		return $rights;
	}

	/**
	 * Get all operations by object (with specific and inherited)
	 * @param $objectId
	 * @param $userId
	 * @return array
	 */
	public function getUserOperationsByObject(
		$objectId,
		$userId,
		bool $shouldCheckUnifiedLink = false,
	)
	{
		$rights = $this->reformatRightsToOperations(
			$this->getUserRightsByObject($objectId, $userId),
		);

		if ($shouldCheckUnifiedLink)
		{
			$baseObject = BaseObject::loadById($objectId);

			if ($baseObject instanceof BaseObject)
			{
				$accessLevel = $this->unifiedLinkAccessService->check(
					baseObject: $baseObject,
					userId: $userId,
				);

				$unifiedLinkOperations = array_reduce(
					array: $this->getOperationsByUnifiedLinkAccessLevel($accessLevel),
					callback: function (array $res, string $operation) {
						$res[$operation] = $operation;

						return $res;
					},
					initial: [],
				);

				$rights = array_merge($rights, $unifiedLinkOperations);
			}
		}

		return $rights;
	}

	public function getUserOperationsForChildren($parentId, $userId, array $restrictIds = [])
	{
		$parentId = (int)$parentId;
		$userId = (int)$userId;

		if ($restrictIds)
		{
			$restrictIds[] = $parentId;
		}

		$objectCondition = "o.PARENT_ID = {$parentId}";
		$restrictIds = array_filter(array_map('intval', $restrictIds));

		if ($restrictIds)
		{
			$objectCondition .= ' AND o.ID IN (' . implode(',', $restrictIds) . ')';
		}

		$selectedObjects = "
			SELECT o.ID FROM b_disk_object o WHERE {$objectCondition}
			UNION
			SELECT o.REAL_OBJECT_ID FROM b_disk_object o WHERE {$objectCondition}
		";

		return $this->getUserOperationsByObjectConditions(
			[$objectCondition],
			$userId,
			"INNER JOIN ({$selectedObjects}) selected_objects ON selected_objects.ID = o.ID",
		);
	}

	public function getUserOperationsForObjects(array $objectIds, $userId): array
	{
		$userId = (int)$userId;
		$objectIds = array_values(array_unique(array_filter(array_map('intval', $objectIds))));

		if (empty($objectIds))
		{
			return [];
		}

		$objectConditions = [];

		foreach (array_chunk($objectIds, self::OBJECT_IDS_CHUNK_SIZE) as $chunk)
		{
			$objectConditions[] = 'o.ID IN (' . implode(',', $chunk) . ')';
		}

		return $this->getUserOperationsByObjectConditions($objectConditions, $userId);
	}

	/**
	 * Batch form of getUserOperationsByObject(): the rights of every object are read by the object itself, ordered
	 * by depth and folded the same way as for a single object, so a negative right cancels only the inherited
	 * right above it. getUserOperationsForObjects() does not order the rights.
	 *
	 * @param array<int, int> $objectIds
	 * @return array<int, array<string, string>> operations keyed by object ID, empty for an object without rights
	 */
	public function getUserOperationsForObjectsOrderedByDepth(array $objectIds, int $userId): array
	{
		$objectIds = array_values(array_unique(array_filter(array_map('intval', $objectIds))));
		if (empty($objectIds))
		{
			return [];
		}

		$rightsByObjectId = array_fill_keys($objectIds, []);
		$select = [
			'ACCESS_CODE',
			'TASK_ID',
			'NEGATIVE',
			'NAME' => 'TASK_OPERATION.OPERATION.NAME',
			'DEPTH_LEVEL' => 'PATH_PARENT.DEPTH_LEVEL',
			'RIGHTS_OBJECT_ID' => 'PATH_PARENT.OBJECT_ID',
		];

		$authorizedRightsByObjectId = [];
		$creatorRightsByObjectId = [];
		foreach (array_chunk($objectIds, self::OBJECT_IDS_CHUNK_SIZE) as $objectIdChunk)
		{
			$userRows = RightTable::query()
				->setSelect($select)
				->whereIn('PATH_PARENT.OBJECT_ID', $objectIdChunk)
				->where('USER_ACCESS.USER_ID', $userId)
				->exec()
			;
			while ($row = $userRows->fetch())
			{
				$objectId = (int)$row['RIGHTS_OBJECT_ID'];
				unset($row['RIGHTS_OBJECT_ID']);
				$rightsByObjectId[$objectId][] = $row;
			}

			$additionalRows = RightTable::query()
				->setSelect($select)
				->whereIn('PATH_PARENT.OBJECT_ID', $objectIdChunk)
				->whereIn('ACCESS_CODE', ['AU', 'CR'])
				->exec()
			;
			while ($row = $additionalRows->fetch())
			{
				$objectId = (int)$row['RIGHTS_OBJECT_ID'];
				unset($row['RIGHTS_OBJECT_ID']);
				if ($row['ACCESS_CODE'] === 'AU')
				{
					$authorizedRightsByObjectId[$objectId][] = $row;
				}
				elseif ($row['ACCESS_CODE'] === 'CR')
				{
					$creatorRightsByObjectId[$objectId][] = $row;
				}
			}
		}

		$createdByUserObjectIds = $this->getObjectIdsCreatedByUser(array_keys($creatorRightsByObjectId), $userId);

		// Same order of the rows as in getUserRightsByObject(): the sort below breaks ties by comparing whole rows.
		foreach ($rightsByObjectId as $objectId => $rights)
		{
			$rights = array_merge($rights, $authorizedRightsByObjectId[$objectId] ?? []);
			if (isset($createdByUserObjectIds[$objectId]))
			{
				$rights = array_merge($rights, $creatorRightsByObjectId[$objectId]);
			}

			Collection::sortByColumn($rights, ['DEPTH_LEVEL' => SORT_DESC]);
			$rightsByObjectId[$objectId] = $rights;
		}

		$rightsByObjectId = $this->dispatchPreloadUserRightsEvent($userId, $rightsByObjectId);

		$operations = [];
		foreach ($objectIds as $objectId)
		{
			$operations[$objectId] = $this->reformatRightsToOperations($rightsByObjectId[$objectId] ?? []);
		}

		return $operations;
	}

	/**
	 * @param array<int, int> $objectIds
	 * @return array<int, int> IDs of the objects created by the user, as keys and values
	 */
	private function getObjectIdsCreatedByUser(array $objectIds, int $userId): array
	{
		$result = [];
		foreach (array_chunk($objectIds, self::OBJECT_IDS_CHUNK_SIZE) as $objectIdChunk)
		{
			$rows = ObjectTable::query()
				->setSelect(['ID', 'CREATED_BY'])
				->whereIn('ID', $objectIdChunk)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				if ((int)$row['CREATED_BY'] === $userId)
				{
					$result[(int)$row['ID']] = (int)$row['ID'];
				}
			}
		}

		return $result;
	}

	/**
	 * @param array<int, string> $objectConditions
	 */
	private function getUserOperationsByObjectConditions(
		array $objectConditions,
		int $userId,
		string $objectsJoin = '',
	): array
	{
		$selectedObjectConditions = $objectConditions;
		$selectedObjectIds = [];
		$objectIds = [];
		foreach ($objectConditions as $objectCondition)
		{
			$sql = "
				SELECT o.ID O_OBJECT_ID, o.REAL_OBJECT_ID O_REAL_OBJECT_ID
				FROM b_disk_object o
				WHERE {$objectCondition}
			";
			foreach ($this->getRightsRows($sql) as $row)
			{
				$selectedObjectIds[(int)$row['O_OBJECT_ID']] = (int)$row['O_OBJECT_ID'];
				$objectIds[(int)$row['O_OBJECT_ID']] = (int)$row['O_OBJECT_ID'];
				$objectIds[(int)$row['O_REAL_OBJECT_ID']] = (int)$row['O_REAL_OBJECT_ID'];
			}
		}

		// Read each object's own path: shortcut depth and creator cannot be applied to its original.
		$objectConditions = [];
		if ($objectsJoin !== '')
		{
			// Children stay a server-side set, regardless of the number of objects on the level.
			$objectConditions = $objectIds ? ['1=1'] : [];
		}
		else
		{
			foreach (array_chunk($objectIds, self::OBJECT_IDS_CHUNK_SIZE) as $chunk)
			{
				$objectConditions[] = 'o.ID IN (' . implode(',', $chunk) . ')';
			}
		}

		$rightsByObjectId = [];
		$this->appendRightsForObjectConditions($objectConditions, $userId, $rightsByObjectId, $objectsJoin);

		$this->appendCrRightsForObjectConditions($objectConditions, $userId, $rightsByObjectId, $objectsJoin);
		$this->appendAuRightsForObjectConditions($objectConditions, $rightsByObjectId, $objectsJoin);

		if (
			$objectsJoin !== ''
			&& array_diff_key($objectIds, $selectedObjectIds)
			&& !BatchRightsEventPolicy::supportsBatch()
		)
		{
			// Only newly introduced original keys must fall back to the single-object event.
			$legacyOriginalIds = $this->getLegacyChildrenOriginalIds($selectedObjectConditions, $userId);
			$rightsByObjectId = array_intersect_key($rightsByObjectId, $selectedObjectIds + $legacyOriginalIds);
		}

		foreach ($rightsByObjectId as &$rights)
		{
			Collection::sortByColumn($rights, ['DEPTH_LEVEL' => SORT_DESC]);
		}
		unset($rights);

		$rightsByObjectId = $this->dispatchPreloadUserRightsEvent($userId, $rightsByObjectId);

		$operations = [];
		foreach ($rightsByObjectId as $objectId => $rights)
		{
			$operations[$objectId] = $this->reformatRightsToOperations($rights);
		}

		return BatchRightsEventPolicy::supportsBatch()
			? $operations + array_fill_keys($objectIds, [])
			: $operations
		;
	}

	/**
	 * Preserve the legacy event's key coverage without projecting shortcut rights onto originals.
	 *
	 * @param array<int, string> $objectConditions
	 * @return array<int, int> original IDs as keys and values, without rights or operations
	 */
	private function getLegacyChildrenOriginalIds(array $objectConditions, int $userId): array
	{
		$hasUserRightsOnShortcut = false;
		$connectedIds = [];
		$originalIds = [];
		$rightsJoin = '
			INNER JOIN b_disk_right r ON r.OBJECT_ID = p.PARENT_ID
			INNER JOIN b_task_operation task_op ON task_op.TASK_ID = r.TASK_ID
			INNER JOIN b_operation op ON op.ID = task_op.OPERATION_ID
		';
		$userAccessJoin = 'INNER JOIN b_user_access uaccess ON uaccess.ACCESS_CODE = r.ACCESS_CODE';
		foreach ($objectConditions as $objectCondition)
		{
			$shortcutCondition = "{$objectCondition} AND o.ID <> o.REAL_OBJECT_ID";
			$sql = "
				SELECT o.REAL_OBJECT_ID ORIGINAL_ID, 1 OWN_PATH
				FROM b_disk_object o
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = o.ID
					{$rightsJoin}
					{$userAccessJoin}
				WHERE {$shortcutCondition} AND uaccess.USER_ID = {$userId}
				UNION
				SELECT o.REAL_OBJECT_ID ORIGINAL_ID, 0 OWN_PATH
				FROM b_disk_object o
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = o.REAL_OBJECT_ID
					{$rightsJoin}
					{$userAccessJoin}
				WHERE {$shortcutCondition} AND uaccess.USER_ID = {$userId}
			";
			foreach ($this->getRightsRows($sql) as $row)
			{
				if ((int)$row['OWN_PATH'] === 1)
				{
					$hasUserRightsOnShortcut = true;
				}
				else
				{
					$connectedIds[(int)$row['ORIGINAL_ID']] = (int)$row['ORIGINAL_ID'];
				}
			}

			$sql = "
				SELECT o.REAL_OBJECT_ID ORIGINAL_ID
				FROM b_disk_object o
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = o.ID
					{$rightsJoin}
				WHERE {$shortcutCondition} AND r.ACCESS_CODE = 'AU'
				UNION
				SELECT o.REAL_OBJECT_ID ORIGINAL_ID
				FROM b_disk_object o
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = o.REAL_OBJECT_ID
					{$rightsJoin}
				WHERE {$shortcutCondition} AND o.CREATED_BY = {$userId} AND r.ACCESS_CODE = 'CR'
			";
			foreach ($this->getRightsRows($sql) as $row)
			{
				$originalIds[(int)$row['ORIGINAL_ID']] = (int)$row['ORIGINAL_ID'];
			}
		}

		return $originalIds + ($hasUserRightsOnShortcut ? $connectedIds : []);
	}

	protected function dispatchPreloadUserRightsEvent(int $userId, array $rightsByObjectId): array
	{
		$event = new Event(
			'disk',
			'OnPreloadUserRights',
			[
				'userId' => $userId,
				'rightsByObjectId' => $rightsByObjectId,
			],
		);

		$event->send();

		$eventResults = $event->getResults();
		foreach ($eventResults as $eventResult)
		{
			$rightsByObjectId = $eventResult->getParameters();
		}

		return $rightsByObjectId;
	}

	/**
	 * @param array<int, string> $objectConditions
	 */
	private function appendRightsForObjectConditions(
		array $objectConditions,
		int $userId,
		array &$rightsByObjectId,
		string $objectsJoin,
	): void
	{
		foreach ($objectConditions as $objectCondition)
		{
			$sql = "
				SELECT
					op.NAME,
					r.TASK_ID,
					r.DOMAIN,
					r.NEGATIVE,
					p.DEPTH_LEVEL,
					o.REAL_OBJECT_ID O_REAL_OBJECT_ID,
					o.ID O_OBJECT_ID,
					r.ACCESS_CODE
				FROM b_disk_right r
					INNER JOIN b_disk_object_path p ON p.PARENT_ID = r.OBJECT_ID
					INNER JOIN b_disk_object o ON p.OBJECT_ID = o.ID
					{$objectsJoin}
					INNER JOIN b_task_operation task_op ON r.TASK_ID = task_op.TASK_ID
					INNER JOIN b_operation op ON task_op.OPERATION_ID = op.ID
					INNER JOIN b_user_access uaccess ON r.ACCESS_CODE = uaccess.ACCESS_CODE

				WHERE {$objectCondition} AND uaccess.USER_ID = {$userId}
			";

			foreach ($this->getRightsRows($sql) as $row)
			{
				$rightsByObjectId[$row['O_OBJECT_ID']][] = [
					'ACCESS_CODE' => $row['ACCESS_CODE'],
					'NAME' => $row['NAME'],
					'TASK_ID' => $row['TASK_ID'],
					'DOMAIN' => $row['DOMAIN'],
					'NEGATIVE' => $row['NEGATIVE'],
					'DEPTH_LEVEL' => $row['DEPTH_LEVEL'],
					'REAL_OBJECT_ID' => $row['O_REAL_OBJECT_ID'],
					'OBJECT_ID' => $row['O_OBJECT_ID'],
				];
			}
		}
	}

	/**
	 * @param array<int, string> $objectConditions
	 */
	private function appendCrRightsForObjectConditions(
		array $objectConditions,
		int $userId,
		array &$rightsByObjectId,
		string $objectsJoin,
	): void
	{
		foreach ($objectConditions as $objectCondition)
		{
			$sql = "
				SELECT
					op.NAME,
					r.TASK_ID,
					r.DOMAIN,
					r.NEGATIVE,
					p.DEPTH_LEVEL,
					o.REAL_OBJECT_ID O_REAL_OBJECT_ID,
					o.ID O_OBJECT_ID
				FROM b_disk_right r
					INNER JOIN b_disk_object_path p ON p.PARENT_ID = r.OBJECT_ID
					INNER JOIN b_disk_object o ON p.OBJECT_ID = o.ID
					{$objectsJoin}
					INNER JOIN b_task_operation task_op ON r.TASK_ID = task_op.TASK_ID
					INNER JOIN b_operation op ON task_op.OPERATION_ID = op.ID

				WHERE {$objectCondition} AND o.CREATED_BY = {$userId} AND r.ACCESS_CODE = 'CR'
			";

			foreach ($this->getRightsRows($sql) as $row)
			{
				$rightsByObjectId[$row['O_OBJECT_ID']][] = [
					'ACCESS_CODE' => 'CR',
					'NAME' => $row['NAME'],
					'TASK_ID' => $row['TASK_ID'],
					'DOMAIN' => $row['DOMAIN'],
					'NEGATIVE' => $row['NEGATIVE'],
					'DEPTH_LEVEL' => $row['DEPTH_LEVEL'],
					'REAL_OBJECT_ID' => $row['O_REAL_OBJECT_ID'],
					'OBJECT_ID' => $row['O_OBJECT_ID'],
				];
			}
		}
	}

	/**
	 * @param array<int, string> $objectConditions
	 */
	private function appendAuRightsForObjectConditions(
		array $objectConditions,
		array &$rightsByObjectId,
		string $objectsJoin,
	): void
	{
		foreach ($objectConditions as $objectCondition)
		{
			$sql = "
				SELECT
					op.NAME,
					r.TASK_ID,
					r.DOMAIN,
					r.NEGATIVE,
					p.DEPTH_LEVEL,
					o.REAL_OBJECT_ID O_REAL_OBJECT_ID,
					o.ID O_OBJECT_ID
				FROM b_disk_right r
					INNER JOIN b_disk_object_path p ON p.PARENT_ID = r.OBJECT_ID
					INNER JOIN b_disk_object o ON p.OBJECT_ID = o.ID
					{$objectsJoin}
					INNER JOIN b_task_operation task_op ON r.TASK_ID = task_op.TASK_ID
					INNER JOIN b_operation op ON task_op.OPERATION_ID = op.ID

				WHERE {$objectCondition} AND r.ACCESS_CODE = 'AU'
			";

			foreach ($this->getRightsRows($sql) as $row)
			{
				$rightsByObjectId[$row['O_OBJECT_ID']][] = [
					'ACCESS_CODE' => 'AU',
					'NAME' => $row['NAME'],
					'TASK_ID' => $row['TASK_ID'],
					'DOMAIN' => $row['DOMAIN'],
					'NEGATIVE' => $row['NEGATIVE'],
					'DEPTH_LEVEL' => $row['DEPTH_LEVEL'],
					'REAL_OBJECT_ID' => $row['O_REAL_OBJECT_ID'],
					'OBJECT_ID' => $row['O_OBJECT_ID'],
				];
			}
		}
	}

	protected function getRightsRows(string $sql): iterable
	{
		$query = Application::getConnection()->query($sql);

		while ($row = $query->fetch())
		{
			yield $row;
		}
	}

	/**
	 * Get tasks associated with module
	 * @return array
	 */
	public function getTasks()
	{
		$this->loadAccessTasks();

		return $this->accessTasks;
	}

	/**
	 * Tasks offered in the rights windows: the task "Share" is kept for the rights granted already,
	 * but is not offered for new ones.
	 * @return array Tasks indexed by id.
	 */
	public function getAssignableTasks(): array
	{
		return array_filter(
			$this->getTasks(),
			static fn(array $task): bool => ($task['NAME'] ?? null) !== self::TASK_SHARING,
		);
	}

	public function isValidTaskName($taskName)
	{
		return in_array($taskName, array_column($this->getTasks(), 'NAME'), true);
	}

	/**
	 * Tasks a sharing may grant. The task "Read and share" is granted in the rights windows only:
	 * a recipient given it by a sharing could share the object on and on, while a sharing is never forwardable.
	 * @param mixed $taskName Task name.
	 * @return bool
	 */
	public function isValidSharingTaskName($taskName): bool
	{
		return $taskName !== self::TASK_READ_SHARING && $this->isValidTaskName($taskName);
	}

	public function getTaskById($taskId)
	{
		$this->loadAccessTasks();
		if(isset($this->accessTasks[$taskId]))
		{
			return $this->accessTasks[$taskId];
		}

		return null;
	}

	public function getTaskIdByName($name)
	{
		$this->loadAccessTasks();
		foreach($this->accessTasks as $task)
		{
			if(isset($task['NAME']) && $task['NAME'] == $name)
			{
				return $task['ID'];
			}
		}
		unset($task);

		return null;
	}

	public function getTaskNameById($taskId)
	{
		$this->loadAccessTasks();
		if(isset($this->accessTasks[$taskId]))
		{
			return $this->accessTasks[$taskId]['NAME'];
		}

		return null;
	}

	public function getTaskTitleByName($name)
	{
		$this->loadAccessTasks();
		foreach($this->accessTasks as $task)
		{
			if(isset($task['NAME']) && $task['NAME'] == $name)
			{
				return $task['TITLE'];
			}
		}

		return null;
	}

	/**
	 * This is specific function for Sharing model. And you can't use this to compare rights task in another contexts.
	 * We don't check operations in task, Compare only pseudo-names.
	 * @param $taskName1
	 * @param $taskName2
	 * @return int Returns < 0 if $taskName1 is less than $taskName2; > 0 if $taskName1 is greater than $taskName2, and 0 if they are equal.
	 * @internal
	 */
	public function pseudoCompareTaskName($taskName1, $taskName2)
	{
		switch($taskName1)
		{
			case 'disk_access_read':
				self::TASK_READ;
				$taskName1Pos = 2;

				break;
			case self::TASK_READ_SHARING:
				//the sharing model knows reading and sharing as reading
				$taskName1Pos = 2;

				break;
			case 'disk_access_add':
				self::TASK_ADD;
				$taskName1Pos = 3;

				break;
			case 'disk_access_edit':
				self::TASK_EDIT;
				$taskName1Pos = 4;

				break;
			case 'disk_access_full':
				self::TASK_FULL;
				$taskName1Pos = 5;

				break;
			default:
				//unknown task names
				$taskName1Pos = -1;
		}
		switch($taskName2)
		{
			case 'disk_access_read':
				self::TASK_READ;
				$taskName2Pos = 2;

				break;
			case self::TASK_READ_SHARING:
				//the sharing model knows reading and sharing as reading
				$taskName2Pos = 2;

				break;
			case 'disk_access_add':
				self::TASK_ADD;
				$taskName2Pos = 3;

				break;
			case 'disk_access_edit':
				self::TASK_EDIT;
				$taskName2Pos = 4;

				break;
			case 'disk_access_full':
				self::TASK_FULL;
				$taskName2Pos = 5;

				break;
			default:
				//unknown task names
				$taskName2Pos = -1;
		}
		if($taskName1Pos == $taskName2Pos)
		{
			return 0;
		}

		return $taskName1Pos > $taskName2Pos ? 1 : -1;
	}

	/**
	 * This is specific function for Sharing model. And you can't use this in another contexts.
	 * @param BaseObject $object
	 * @param        $userId
	 * @return null|string
	 * @internal
	 */
	public function getPseudoMaxTaskByObjectForUser(BaseObject $object, $userId)
	{
		$maxTaskName = null;
		foreach($this->getAllListNormalizeRightsForUserId($object->getRealObject(), $userId) as $rightOnObject)
		{
			if(empty($rightOnObject['NEGATIVE']))
			{
				$taskName = $this->getTaskNameById($rightOnObject['TASK_ID']);
				if($taskName && ($this->pseudoCompareTaskName($taskName, $maxTaskName) > 0))
				{
					$maxTaskName = $taskName;
				}
			}
		}
		unset($rightOnObject);

		if ($maxTaskName === self::TASK_READ_SHARING)
		{
			//the sharing popups know the level of reading only
			return self::TASK_READ;
		}

		return $maxTaskName;
	}

	protected function loadAccessTasks()
	{
		if($this->accessTasks)
		{
			return $this;
		}

		$this->accessTasks = [];
		/** @noinspection PhpUndefinedClassInspection */
		$query = \CTask::getList(['ID' => 'asc'], ['MODULE_ID' => 'disk']);
		while($task = $query->fetch())
		{
			$this->accessTasks[$task['ID']] = $task;
		}

		return $this;
	}

	/**
	 * @param \Bitrix\Disk\BaseObject|BaseObject $object
	 * @param array                      $rights
	 * @return bool
	 */
	private function insertRightsInternal(BaseObject $object, array $rights)
	{
		$rightsToInsert = [];
		foreach ($rights as $right)
		{
			if (isset($right['NEGATIVE']))
			{
				$right['NEGATIVE'] = (int)$right['NEGATIVE'];
			}
			else
			{
				$right['NEGATIVE'] = 0; //default value @see \Bitrix\Disk\Internals\RightTable
			}

			if (!isset($right['DOMAIN']))
			{
				$right['DOMAIN'] = null;
			}

			$rightsToInsert[] = [
				'OBJECT_ID' => $object->getId(),
				'TASK_ID' => $right['TASK_ID'],
				'ACCESS_CODE' => $right['ACCESS_CODE'],
				'DOMAIN' => $right['DOMAIN'],
				'NEGATIVE' => $right['NEGATIVE'],
			];
		}

		RightTable::insertBatch($rightsToInsert);
		// A new checkpoint may now stand inside a subtree whose verdict is already folded.
		DiskSecurityContext::invalidateSubtreeVerdicts();

		return true;
	}

	private function checkUseInternalsRightsOnStorage(BaseObject $object, $rights)
	{
		$storageModel = Storage::loadById($object->getStorageId());
		if($storageModel && !empty($rights) && !$storageModel->isUseInternalRights())
		{
			throw new SystemException('Attempt to set the rights, but not to use the internal rights.');
		}
	}

	/**
	 * @param array $rights
	 * @return array
	 */
	private function reformatRightsToOperations(array $rights)
	{
		$operations = [];
		foreach($rights as $right)
		{
			$key = $right['TASK_ID'] . '-' . $right['ACCESS_CODE'];
			if(!empty($right['NEGATIVE']))
			{
				if(isset($operations[$key]))
				{
					unset($operations[$key]);
				}

				continue;
			}

			if(!isset($key))
			{
				$operations[$key] = [];
			}
			$operations[$key][] = $right['NAME'];
		}
		unset($right);

		$operationNames = [];
		foreach($operations as $key => $item)
		{
			$operationNames = array_merge($operationNames, array_values($item));
		}
		unset($key);
		$values = array_values(array_unique($operationNames));

		//https://bugs.php.net/bug.php?id=29972
		return $values ? array_combine($values, $values) : [];
	}

	/**
	 * @param $objectId
	 * @param $userId
	 * @return array
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	private function getUserRightsByObject($objectId, $userId)
	{
		$query = new Query(RightTable::getEntity());
		$rights = $query
			->setSelect([
				'ACCESS_CODE',
				'TASK_ID',
				'NEGATIVE',
				'NAME' => 'TASK_OPERATION.OPERATION.NAME',
				'DEPTH_LEVEL' => 'PATH_PARENT.DEPTH_LEVEL',
			])
			->setFilter([
				'PATH_PARENT.OBJECT_ID' => $objectId,
				'USER_ACCESS.USER_ID' => $userId,
			])->exec()->fetchAll()
		;

		$query = new Query(RightTable::getEntity());
		$query
			->setSelect(
				[
					'ACCESS_CODE',
					'TASK_ID',
					'NEGATIVE',
					'NAME' => 'TASK_OPERATION.OPERATION.NAME',
					'DEPTH_LEVEL' => 'PATH_PARENT.DEPTH_LEVEL',
				],
			)
			->setFilter(
				[
					'LOGIC' => 'OR',
					[
						'PATH_PARENT.OBJECT_ID' => $objectId,
						'=ACCESS_CODE' => 'CR',
					],
					[
						'PATH_PARENT.OBJECT_ID' => $objectId,
						'=ACCESS_CODE' => 'AU',
					],
				],
			)
		;

		$creatorRights = [];
		foreach($query->exec()->fetchAll() as $additionalRight)
		{
			if($additionalRight['ACCESS_CODE'] === 'AU')
			{
				$rights[] = $additionalRight;
			}
			elseif($additionalRight['ACCESS_CODE'] === 'CR')
			{
				$creatorRights[] = $additionalRight;
			}
		}

		if($creatorRights)
		{
			$query = new Query(ObjectTable::getEntity());
			$query
				->setSelect(['CREATED_BY'])
				->addFilter('=ID', $objectId)
			;
			$creatorData = $query->exec()->fetch();
			if($creatorData && $creatorData['CREATED_BY'] == $userId)
			{
				$rights = array_merge($rights, $creatorRights);
			}
		}

		Collection::sortByColumn($rights, ['DEPTH_LEVEL' => SORT_DESC]);

		$event = new Event('disk', 'OnRetrievingUserRights', ['userId' => $userId, 'objectId' => $objectId, 'rights' => $rights]);
		$event->send();

		$eventResults = $event->getResults();
		foreach($eventResults as $eventResult)
		{
			$rights = $eventResult->getParameters();
		}

		return $rights;
	}

	/**
	 * Add to parameters rights check by security context for use in getList.
	 *
	 * @param Security\SecurityContext $securityContext
	 * @param array                    $parameters
	 * @param array                    $specificColumns List of columns to use in $securityContext->getSqlExpressionForList.
	 * @return array<string, mixed>
	 */
	public function addRightsCheck(
		Security\SecurityContext $securityContext,
		array $parameters,
		array $specificColumns,
	): array {
		return $this->addRightsCheckByExpression(
			$securityContext->getSqlExpressionForList('%1$s', '%2$s'),
			$parameters,
			$specificColumns,
		);
	}

	/**
	 * Add to parameters rights check by security context for use in getList over root objects only.
	 * Every candidate row of the query must be an object with PARENT_ID IS NULL.
	 *
	 * @param Security\SecurityContext $securityContext
	 * @param array                    $parameters
	 * @param array                    $specificColumns List of columns to use in $securityContext->getSqlExpressionForRootObjectList.
	 * @return array<string, mixed>
	 */
	public function addRightsCheckForRootObjects(
		Security\SecurityContext $securityContext,
		array $parameters,
		array $specificColumns,
	): array {
		return $this->addRightsCheckByExpression(
			$securityContext->getSqlExpressionForRootObjectList('%1$s', '%2$s'),
			$parameters,
			$specificColumns,
		);
	}

	private function addRightsCheckByExpression(
		string $rightsExpression,
		array $parameters,
		array $specificColumns,
	): array {
		$parameters['filter'] ??= [];
		$parameters['runtime'] ??= [];

		// CASE WHEN ... THEN bounds whatever stands between the two words, so the computed field needs no
		// parentheses of its own and keeps the expression a producer wrote.
		$parameters['runtime'][] = new ExpressionField(
			'RIGHTS_CHECK',
			'CASE WHEN ' . $rightsExpression . ' THEN 1 ELSE 0 END',
			$specificColumns,
			['data_type' => 'boolean'],
		);

		// A legacy filter array cannot carry the predicate itself: Query::setFilterChains() descends into
		// nested arrays only and drops an object under a numeric key, so there the computed field compared
		// against truth stays the only form. The field is registered for both branches all the same - one
		// nothing refers to builds no chain and reaches no SQL, and an outside consumer depends on it being
		// registered regardless: im\V2\Link\File\FileCollection::processDiskFileFilters() takes
		// $parameters['runtime'][0] by position and registers it on a query of its own.
		//
		// The condition tree gets the predicate parenthesised: unlike the field above it bounds nothing, and
		// an OR inside the expression would bind to the conditions standing beside it in that tree and leave
		// the rights check optional.
		$parameters['filter'] instanceof ConditionTree
			? $parameters['filter']->addCondition(
				Query::filter()->whereExpr('(' . $rightsExpression . ')', $specificColumns),
			)
			: $parameters['filter']['=RIGHTS_CHECK'] = true;

		return $parameters;
	}

	public function getUnifiedLinkAccessLevelsByOperation(string $operation): array
	{
		return $this->getOpToUnifiedLinkAccessLevelsMap()[$operation] ?? [];
	}

	public function getMinUnifiedLinkAccessLevelByOperation(string $operation): ?UnifiedLinkAccessLevel
	{
		$accessLevels = $this->getUnifiedLinkAccessLevelsByOperation($operation);

		if (empty($accessLevels))
		{
			return null;
		}

		$minAccessLevel = min($accessLevels);

		return UnifiedLinkAccessLevel::tryFrom($minAccessLevel);
	}

	public function getOperationsByUnifiedLinkAccessLevel(UnifiedLinkAccessLevel $accessLevel): array
	{
		return $this->unifiedLinkAccessLevelToOperationsMap[$accessLevel->value] ?? [];
	}

	protected function getOpToUnifiedLinkAccessLevelsMap(): array
	{
		if (is_null($this->opToUnifiedLinkAccessLevelsMap))
		{
			foreach ($this->unifiedLinkAccessLevelToOperationsMap as $accessLevelString => $accessLevelOperations)
			{
				foreach ($accessLevelOperations as $accessLevelOperation)
				{
					$this->opToUnifiedLinkAccessLevelsMap[$accessLevelOperation][] = $accessLevelString;
				}
			}
		}

		return $this->opToUnifiedLinkAccessLevelsMap;
	}
}

final class SimpleReBuilder
{
	private const SCENARIO_AS_NEW_LEAF = 'leaf';
	private const SCENARIO_FULL_RECALC = 'recalc';
	private const SCENARIO_SKIP = 'skip';

	private const BATCH_SIZE = 1_000;

	/** @var \Bitrix\Disk\BaseObject */
	protected $object;
	/** @var array */
	protected $specificRights;
	/** @var array */
	protected $simpleRights;
	/**
	 * Compact readable rights state keyed by the TASK_ID + ACCESS_CODE pair.
	 *
	 * The key format is TASK_ID|ACCESS_CODE and the value stores ACCESS_CODE.
	 *
	 * @var array<string, string>
	 */
	protected array $readableRightsState;
	/** @var array */
	protected $parentRights;
	/** @var array<int, bool> */
	private array $readableTaskIdMap = [];
	/** @var \Bitrix\Main\DB\Connection */
	protected $connection;
	/** @var \Bitrix\Main\DB\SqlHelper */
	protected $sqlHelper;
	/** @var  SetupSession */
	protected $setupSession;
	/** @var string */
	protected $scenario = self::SCENARIO_FULL_RECALC;
	/** @var array<int, int> */
	private array $parentIdByObjectId = [];
	/** @var array<int, int> */
	private array $checkpointSourceIdByObjectId = [];

	public function __construct(BaseObject $object, array $specificRights)
	{
		$this->object = $object;
		$this->specificRights = $specificRights;
		$this->connection = Application::getConnection();
		$this->sqlHelper = $this->connection->getSqlHelper();
		$this->setupSession = SetupSession::register($this->object->getId());
	}

	/**
	 * Id of the session which recalculates simple rights, or 0 when it could not be registered.
	 * @return int
	 */
	public function getSetupSessionId()
	{
		return $this->setupSession ? (int)$this->setupSession->getId() : 0;
	}

	/**
	 * Access codes of the simple rights computed for the object itself, empty before a run.
	 * @return string[]
	 */
	public function getAccessCodes(): array
	{
		return array_column($this->simpleRights ?? [], 'ACCESS_CODE');
	}

	/**
	 * Set rights and calculate simple rights with children.
	 */
	public function run()
	{
		$this->scenario = self::SCENARIO_FULL_RECALC;

		$this->runByOnceObject();

		$this->fillDescendants();

		$this->finalize();
	}

	/**
	 * Set rights and calculate simple rights without operation with children.
	 */
	public function runAsNewLeaf(bool $finishRightsInCallerTransaction = false): void
	{
		$this->scenario = self::SCENARIO_AS_NEW_LEAF;

		$this->runByOnceObject();

		$this->finalize($finishRightsInCallerTransaction);
	}

	public function finalize(bool $finishRightsInCallerTransaction = false): void
	{
		if($this->scenario === self::SCENARIO_SKIP)
		{
			return;
		}

		$this->setupSession->finish(manageTransaction: !$finishRightsInCallerTransaction);

		$this->scenario = self::SCENARIO_SKIP;
	}

	private function runByOnceObject()
	{
		$this->readableRightsState = $this->buildReadableRightsState(
			$this->buildReadableRightsStateFromParentRights($this->getParentRights()),
			$this->specificRights,
		);
		$this->simpleRights = $this->buildSimpleRightsFromReadableRightsState($this->readableRightsState);
		if (!$this->isCheckpointObject($this->specificRights))
		{
			return;
		}

		$items = [];
		$this->appendSimpleRightItemsForObject($this->object->getId(), $this->simpleRights, $items);
		$this->flushSimpleRightItems($items);
	}

	/**
	 * Builds compact readable rights state from parent rights and keeps only effective read permissions.
	 *
	 * The resulting state is keyed by the TASK_ID + ACCESS_CODE pair.
	 *
	 * @param array $parentRights
	 * @return array
	 */
	private function buildReadableRightsStateFromParentRights(array $parentRights): array
	{
		$readableRightsState = [];

		foreach ($parentRights as $parentRight)
		{
			if (!$this->isReadableTaskId((int)$parentRight['TASK_ID']))
			{
				continue;
			}

			$stateKey = $this->getReadableRightsStateKey((int)$parentRight['TASK_ID'], (string)$parentRight['ACCESS_CODE']);
			if (empty($parentRight['NEGATIVE']))
			{
				$readableRightsState[$stateKey] = (string)$parentRight['ACCESS_CODE'];

				continue;
			}

			unset($readableRightsState[$stateKey]);
		}
		unset($parentRight);

		return $readableRightsState;
	}

	/**
	 * Applies object-specific read rights to inherited readable state and returns effective read permissions.
	 * Formula: child_read_state = (parent_read_state - local_negative_read_pairs) + local_positive_read_pairs.
	 *
	 * Both input and output state are keyed by the TASK_ID + ACCESS_CODE pair.
	 *
	 * @param array $parentReadableRightsState
	 * @param array $specificRights
	 * @return array
	 */
	private function buildReadableRightsState(array $parentReadableRightsState, array $specificRights): array
	{
		$readableRightsState = $parentReadableRightsState;

		foreach ($specificRights as $right)
		{
			if (
				!$this->isReadableTaskId((int)$right['TASK_ID'])
				|| empty($right['NEGATIVE'])
			)
			{
				continue;
			}

			unset($readableRightsState[$this->getReadableRightsStateKey((int)$right['TASK_ID'], (string)$right['ACCESS_CODE'])]);
		}

		foreach ($specificRights as $right)
		{
			if (
				!$this->isReadableTaskId((int)$right['TASK_ID'])
				|| !empty($right['NEGATIVE'])
			)
			{
				continue;
			}

			$readableRightsState[$this->getReadableRightsStateKey((int)$right['TASK_ID'], (string)$right['ACCESS_CODE'])] = (string)$right['ACCESS_CODE'];
		}
		unset($right);

		return $readableRightsState;
	}

	/**
	 * Converts pair-based readable rights state to unique simple rights grouped by access code.
	 *
	 * @param array $readableRightsState
	 * @return array
	 */
	private function buildSimpleRightsFromReadableRightsState(array $readableRightsState): array
	{
		$simpleRights = [];
		foreach ($readableRightsState as $accessCode)
		{
			if (!isset($simpleRights[$accessCode]))
			{
				$simpleRights[$accessCode] = [
					'ACCESS_CODE' => $accessCode,
				];
			}
		}

		return array_values($simpleRights);
	}

	/**
	 * Builds a readable rights state key in the TASK_ID|ACCESS_CODE format.
	 *
	 * @param int $taskId
	 * @param string $accessCode
	 * @return string
	 */
	private function getReadableRightsStateKey(int $taskId, string $accessCode): string
	{
		return $taskId . '|' . $accessCode;
	}

	private function getParentRights()
	{
		if($this->parentRights !== null)
		{
			return $this->parentRights;
		}
		$this->parentRights = Driver::getInstance()->getRightsManager()->getParentsRights($this->object->getId());
		Collection::sortByColumn($this->parentRights, ['DEPTH_LEVEL' => SORT_DESC]);

		return $this->parentRights;
	}

	private function isReadableTaskId(int $taskId): bool
	{
		if (!$this->readableTaskIdMap)
		{
			$rightsManager = Driver::getInstance()->getRightsManager();
			foreach ($rightsManager->getTasks() as $task)
			{
				$taskIdValue = (int)$task['ID'];
				if ($rightsManager->containsOperationInTask($rightsManager::OP_READ, $taskIdValue))
				{
					$this->readableTaskIdMap[$taskIdValue] = true;
				}
			}
			unset($task);
		}

		return isset($this->readableTaskIdMap[$taskId]);
	}

	/**
	 * @return void
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	private function fillDescendants(): void
	{
		if ($this->object instanceof File)
		{
			return;
		}

		$rootFolderId = $this->object->getId();
		$rightsManager = Driver::getInstance()->getRightsManager();

		$checkpointReadableRightsStateByObjectId = [
			$rootFolderId => $this->readableRightsState,
		];
		$lastDepthLevel = 0;
		$lastObjectId = 0;
		$allItems = [];
		while (true)
		{
			$checkpointDescendants = $rightsManager->getCheckpointDescendantsBatch(
				$rootFolderId,
				$lastDepthLevel,
				$lastObjectId,
				self::BATCH_SIZE,
			);
			if (empty($checkpointDescendants))
			{
				break;
			}

			$this->processCheckpointDescendantsBatch(
				$checkpointDescendants,
				$rootFolderId,
				$checkpointReadableRightsStateByObjectId,
				$allItems,
			);

			$lastCheckpointDescendant = end($checkpointDescendants);
			$lastDepthLevel = (int)$lastCheckpointDescendant['DEPTH_LEVEL'];
			$lastObjectId = (int)$lastCheckpointDescendant['ID'];
			reset($checkpointDescendants);

			$this->flushSimpleRightItems($allItems);
		}

		$this->flushSimpleRightItems($allItems);
	}

	private function processCheckpointDescendantsBatch(
		array $checkpointDescendants,
		int $rootFolderId,
		array &$checkpointReadableRightsStateByObjectId,
		array &$allItems,
	): void {
		$checkpointObjectIds = [];
		foreach ($checkpointDescendants as $checkpointDescendant)
		{
			$objectId = (int)$checkpointDescendant['ID'];
			$checkpointObjectIds[] = $objectId;
			$this->parentIdByObjectId[$objectId] = (int)$checkpointDescendant['PARENT_ID'];
		}
		unset($checkpointDescendant);

		$specificRightsByObjectId = [];
		foreach ($this->getSpecificRightsForObjects($checkpointObjectIds) as $descendantRight)
		{
			$specificRightsByObjectId[(int)$descendantRight['OBJECT_ID']][] = $descendantRight;
		}
		unset($descendantRight);

		foreach ($checkpointDescendants as $checkpointDescendant)
		{
			$objectId = (int)$checkpointDescendant['ID'];
			$specificRights = $specificRightsByObjectId[$objectId] ?? [];
			if (!$this->isCheckpointObject($specificRights))
			{
				continue;
			}

			$parentReadableRightsState = $this->resolveParentReadableRightsState(
				(int)$checkpointDescendant['PARENT_ID'],
				$rootFolderId,
				$checkpointReadableRightsStateByObjectId,
			);
			$checkpointReadableRightsStateByObjectId[$objectId] = $this->buildReadableRightsState($parentReadableRightsState, $specificRights);
			$this->appendSimpleRightItemsForObject(
				$objectId,
				$this->buildSimpleRightsFromReadableRightsState($checkpointReadableRightsStateByObjectId[$objectId]),
				$allItems,
			);
		}
		unset($checkpointDescendant);
	}

	private function isCheckpointObject(array $specificRights): bool
	{
		foreach ($specificRights as $right)
		{
			if ($this->isReadableTaskId((int)$right['TASK_ID']))
			{
				return true;
			}
		}
		unset($right);

		return false;
	}

	private function appendSimpleRightItemsForObject(int $objectId, array $simpleRights, array &$items): void
	{
		foreach ($simpleRights as $right)
		{
			$items[] = [
				'OBJECT_ID' => $objectId,
				'ACCESS_CODE' => $right['ACCESS_CODE'],
			];

			if (count($items) >= self::BATCH_SIZE)
			{
				$this->flushSimpleRightItems($items);
			}
		}
		unset($right);
	}

	private function resolveParentReadableRightsState(
		int $parentId,
		int $rootFolderId,
		array $checkpointReadableRightsStateByObjectId,
	): array {
		$sourceObjectId = $this->resolveCheckpointSourceId($parentId, $rootFolderId, $checkpointReadableRightsStateByObjectId);

		return $sourceObjectId === $rootFolderId
			? $this->readableRightsState
			: ($checkpointReadableRightsStateByObjectId[$sourceObjectId] ?? $this->readableRightsState);
	}

	private function resolveCheckpointSourceId(int $objectId, int $rootFolderId, array $checkpointReadableRightsStateByObjectId): int
	{
		if ($objectId === $rootFolderId)
		{
			return $rootFolderId;
		}

		if (isset($this->checkpointSourceIdByObjectId[$objectId]))
		{
			return $this->checkpointSourceIdByObjectId[$objectId];
		}

		$visitedObjectIds = [];
		$currentObjectId = $objectId;
		while ($currentObjectId !== $rootFolderId && !isset($checkpointReadableRightsStateByObjectId[$currentObjectId]))
		{
			$visitedObjectIds[] = $currentObjectId;
			$currentObjectId = $this->getParentIdByObjectId($currentObjectId);
			if ($currentObjectId <= 0)
			{
				$currentObjectId = $rootFolderId;

				break;
			}
		}

		$sourceObjectId = $currentObjectId === $rootFolderId ? $rootFolderId : $currentObjectId;
		foreach ($visitedObjectIds as $visitedObjectId)
		{
			$this->checkpointSourceIdByObjectId[$visitedObjectId] = $sourceObjectId;
		}
		unset($visitedObjectId);

		return $sourceObjectId;
	}

	private function getParentIdByObjectId(int $objectId): int
	{
		if (isset($this->parentIdByObjectId[$objectId]))
		{
			return $this->parentIdByObjectId[$objectId];
		}

		$row = $this->connection->query("SELECT PARENT_ID FROM b_disk_object WHERE ID = {$objectId}")->fetch();
		$this->parentIdByObjectId[$objectId] = $row ? (int)$row['PARENT_ID'] : 0;

		return $this->parentIdByObjectId[$objectId];
	}

	private function flushSimpleRightItems(array &$items): void
	{
		if (empty($items))
		{
			return;
		}

		TmpSimpleRight::insertBatchBySessionId($items, $this->setupSession->getId());
		$items = [];
	}

	private function getSpecificRightsForObjects(array $objectIds): array
	{
		if (empty($objectIds))
		{
			return [];
		}

		$objectIdsSql = implode(', ', array_map('intval', array_unique($objectIds)));

		return $this->connection->query("SELECT OBJECT_ID, ACCESS_CODE, TASK_ID, NEGATIVE FROM b_disk_right WHERE OBJECT_ID IN ({$objectIdsSql}) ORDER BY OBJECT_ID ASC")->fetchAll();
	}
}

final class RightsSetter implements Internals\Error\IErrorable
{
	/** @var  ErrorCollection */
	protected $errorCollection;
	/** @var \Bitrix\Main\DB\Connection */
	protected $connection;
	/** @var \Bitrix\Main\Db\SqlHelper */
	protected $sqlHelper;

	/** @var BaseObject */
	protected $object;
	/** @var array */
	protected $parentRights;
	/** @var array */
	protected $rights = [];

	/** @var array */
	protected $currentRightsOnObject = [];

	/**
	 * Constructor RightsSetter.
	 * @param BaseObject $object
	 * @param array      $rights
	 */
	public function __construct(BaseObject $object, array $rights)
	{
		$this->object = $object;
		$this->rights = $rights;

		$this->connection = Application::getConnection();
		$this->sqlHelper = Application::getConnection()->getSqlHelper();
	}

	public function run()
	{
		foreach($this->rights as $right)
		{
			$this->appendOne($right);
		}
		unset($right);
	}

	private function appendOne(array $right)
	{
		$hadOppositeRight = false;
		foreach($this->getCurrentRightsOnObject() as $currentRight)
		{
			if($this->isEqual($currentRight, $right))
			{
				return true;
			}
			if($this->isOpposite($currentRight, $right))
			{
				$hadOppositeRight = true;
				RightTable::delete($currentRight['ID']);
			}
		}
		unset($currentRight);

		return empty($right['NEGATIVE'])
			? $this->appendOnePositive($right, $hadOppositeRight) : $this->appendOneNegative($right, $hadOppositeRight);
	}

	private function isEqual(array $right1, array $right2)
	{
		return 	$right1['TASK_ID'] == $right2['TASK_ID']
				&& $right1['NEGATIVE'] == $right2['NEGATIVE']
				&& $right1['ACCESS_CODE'] == $right2['ACCESS_CODE'];
	}

	private function isOpposite(array $right1, array $right2)
	{
		return 	$right1['TASK_ID'] == $right2['TASK_ID']
				&& $right1['NEGATIVE'] != $right2['NEGATIVE']
				&& $right1['ACCESS_CODE'] == $right2['ACCESS_CODE'];
	}

	private function appendOnePositive(array $right, $hadOppositeRight = false)
	{
		//May we have to add record to b_disk_right in final.
		$right['OBJECT_ID'] = $this->object->getId();
		$result = RightTable::add($right);
		if (!$result->isSuccess())
		{
			$this->errorCollection->addFromResult($result);

			return false;
		}

		$rightsManager = Driver::getInstance()->getRightsManager();
		if(!$rightsManager->containsOperationInTask($rightsManager::OP_READ, $right['TASK_ID']))
		{
			return true;
		}

		$conflictRightsInSubTree = $this->getConflictRightsInSubTree($right['ACCESS_CODE'], $right['TASK_ID']);
		$accessCode = $this->sqlHelper->forSql($right['ACCESS_CODE']);
		if(empty($conflictRightsInSubTree))
		{
			//we have to add simple right to all descendants and to current OBJECT_ID
			$this->connection->queryExecute("
				INSERT INTO b_disk_simple_right (OBJECT_ID, ACCESS_CODE)
				SELECT OBJECT_ID, '{$accessCode}' FROM b_disk_object_path
					WHERE PARENT_ID = {$this->object->getId()}
			");
		}
		else
		{
			$objectIds = [];
			foreach($conflictRightsInSubTree as $conflictRight)
			{
				$objectIds[] = $conflictRight['OBJECT_ID'];
			}
			unset($conflictRight);
			//we have to add simple right to all descendants and to current OBJECT_ID without nodes with conflict rights in path.
			//when I write conflict I mean right with same ACCESS_CODE and same TASK_ID
			$this->connection->queryExecute("
				INSERT INTO b_disk_simple_right (OBJECT_ID, ACCESS_CODE)
				SELECT OBJECT_ID, '{$accessCode}' FROM b_disk_object_path
					WHERE PARENT_ID = {$this->object->getId()} AND
					NOT EXISTS(
						SELECT 'x' FROM b_disk_object_path pp
							WHERE pp.OBJECT_ID = p.OBJECT_ID AND
							pp.PARENT_ID IN (" . implode(',', $objectIds) . ") )
			");
		}

		$this->removeDuplicates($this->object->getId());

		return true;
	}

	private function removeDuplicates($parentObjectId)
	{
	}

	private function hasAlreadySimpleRight($accessCode)
	{
		$objectId = (int)$this->object->getId();
		$accessCode = $this->sqlHelper->forSql($accessCode);

		return (bool)$this->connection->query("
			SELECT 1 FROM b_disk_simple_right WHERE OBJECT_ID = {$objectId} AND ACCESS_CODE = '{$accessCode}'
		")->fetch();
	}

	private function getConflictRightsInSubTree($accessCode, $taskId)
	{
		$objectId = (int)$this->object->getId();
		$accessCode = $this->sqlHelper->forSql($accessCode);
		$accessCodeForSql = $this->sqlHelper->forSql($accessCode);
		$taskId = (int)$taskId;

		$rights = $this->connection->query("
			SELECT r.OBJECT_ID, r.NEGATIVE, r.DOMAIN
			FROM b_disk_right r
				INNER JOIN b_disk_object_path p ON p.OBJECT_ID = r.OBJECT_ID
			WHERE
				p.PARENT_ID = {$objectId} AND
				r.ACCESS_CODE = '{$accessCodeForSql}' AND
				r.TASK_ID = {$taskId}
		")->fetchAll();

		foreach($rights as $i => $right)
		{
			$rights[$i]['ACCESS_CODE'] = $accessCode;
			$rights[$i]['TASK_ID'] = $taskId;
		}
		unset($right);

		return $rights;
	}

	private function splitNegativeAndPositive(array $rights)
	{
		$negative = $positive = [];
		foreach($rights as $i => $right)
		{
			if(empty($right['NEGATIVE']))
			{
				$positive[] = $right;
			}
			else
			{
				$negative[] = $right;
			}
		}
		unset($right);

		return [$negative, $positive];
	}

	private function appendOneNegative(array $right, $hadOppositeRight = false)
	{
		$isValidNegaviteRight = $this->validateNegaviteRight($right);
		if(!$isValidNegaviteRight && !$hadOppositeRight)
		{
			$this->errorCollection->addOne(new Error('Invalid negative right'));

			return false;
		}

		//we don't have to add negative right. We must only delete old simple rights. condition($hadOppositeRight && !$isValidNegaviteRight)
		if($isValidNegaviteRight)
		{
			//May we have to add record to b_disk_right in final.
			$right['OBJECT_ID'] = $this->object->getId();
			$result = RightTable::add($right);
			if (!$result->isSuccess())
			{
				$this->errorCollection->addFromResult($result);

				return false;
			}
		}

		$rightsManager = Driver::getInstance()->getRightsManager();
		if(!$rightsManager->containsOperationInTask($rightsManager::OP_READ, $right['TASK_ID']))
		{
			return true;
		}

		if(!$this->hasAlreadySimpleRight($right['ACCESS_CODE']))
		{
			//below we already have negative rights, which deleted simple rights.
			return true;
		}
		//need to delete simple rights from descendants
		$conflictRightsInSubTree = $this->getConflictRightsInSubTree($right['ACCESS_CODE'], $right['TASK_ID']);
		$accessCode = $this->sqlHelper->forSql($right['ACCESS_CODE']);
		if(empty($conflictRightsInSubTree))
		{
			//we have to destroy simple right from all descendants and from current OBJECT_ID
			$this->connection->queryExecute("
				DELETE simple FROM b_disk_simple_right simple
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = simple.OBJECT_ID
				WHERE p.PARENT_ID = {$this->object->getId()} AND simple.ACCESS_CODE = '{$accessCode}'
			");
		}
		else
		{
			$objectIds = [];
			foreach($conflictRightsInSubTree as $conflictRight)
			{
				$objectIds[] = $conflictRight['OBJECT_ID'];
			}
			unset($conflictRight);
			//we have to destroy simple right from all descendants and from current OBJECT_ID without nodes with conflict rights in path.
			$this->connection->queryExecute("
				DELETE simple FROM b_disk_simple_right simple
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = simple.OBJECT_ID
				WHERE
					p.PARENT_ID = {$this->object->getId()} AND simple.ACCESS_CODE = '{$accessCode}' AND
					NOT EXISTS(
						SELECT 'x' FROM b_disk_object_path pp
							WHERE pp.OBJECT_ID = p.OBJECT_ID AND
							pp.PARENT_ID IN (" . implode(',', $objectIds) . ") )
			");
		}

		return true;
	}

	private function deleteOnePositive(array $right)
	{
		foreach($this->getParentRights() as $parentRight)
		{
			if($this->isEqual($parentRight, $right))
			{
				//we don't have to clean negative rights in subtree and recalculate simple right, when in under-tree exists similar right.
				$result = RightTable::delete($right['ID']);
				if($result->isSuccess())
				{
					$this->errorCollection->addFromResult($result);

					return false;
				}

				return true;
			}
		}
		//we don't find right in under-tree.

		/**
		 * 1. Delete all negative rights in sub-tree before positive rights.
		 *  r.NEGATIVE = 1 AND ... r_p.NEGATIVE=0 AND r_p.DEPTH_LEVEL > r.DEPTH_LEVEL
		 * 2. Delete all simple rights in sub-tree before positive rights.
		 */

		return true;
	}

	private function deleteOneNegative(array $right)
	{
		$result = RightTable::delete($right['ID']);
		if($result->isSuccess())
		{
			$this->errorCollection->addFromResult($result);

			return false;
		}

		$firstNegative = false;
		foreach($this->getParentRights() as $parentRight)
		{
			if($this->isEqual($parentRight, $right))
			{
				$firstNegative = true;

				break;
			}
			if($this->isOpposite($parentRight, $right))
			{
				$firstNegative = false;

				break;
			}
		}

		if($firstNegative)
		{
			//parent negative is like current negative right ($right)
			return true;
		}


		/**
		 * Insert all simple rights in sub-tree before positive rights and negative rights.
		 */

		return true;
	}

	private function updateOnePositive(array $oldRight, array $newRight)
	{
		$rightsManager = Driver::getInstance()->getRightsManager();
		if(!$rightsManager->containsOperationInTask($rightsManager::OP_READ, $oldRight['TASK_ID']))
		{
			//simple appendOnePositive
			return true;
		}

		if(!$rightsManager->containsOperationInTask($rightsManager::OP_READ, $newRight['TASK_ID']))
		{
			//? delete old right?
			return true;
		}

		//shame. It is false.
	}

	private function getCurrentRightsOnObject()
	{
		if($this->currentRightsOnObject !== null)
		{
			return $this->currentRightsOnObject;
		}
		$this->currentRightsOnObject = Driver::getInstance()->getRightsManager()->getSpecificRights($this->object);

		return $this->currentRightsOnObject;
	}

	private function getParentRights()
	{
		if($this->parentRights !== null)
		{
			return $this->parentRights;
		}
		$this->parentRights = Driver::getInstance()->getRightsManager()->getParentsRights($this->object->getId());
		Collection::sortByColumn($this->parentRights, ['DEPTH_LEVEL' => SORT_DESC]);

		return $this->parentRights;
	}

	private function validateNegaviteRight(array $potentialRight)
	{
		foreach($this->getParentRights() as $parentRight)
		{
			if($this->isOpposite($parentRight, $potentialRight))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Getting array of errors.
	 * @return Error[]
	 */
	public function getErrors()
	{
		return $this->errorCollection->toArray();
	}

	/**
	 * Getting array of errors with the necessary code.
	 * @param string $code Code of error.
	 * @return Error[]
	 */
	public function getErrorsByCode($code)
	{
		return $this->errorCollection->getErrorsByCode($code);
	}

	/**
	 * Getting once error with the necessary code.
	 * @param string $code Code of error.
	 * @return Error[]
	 */
	public function getErrorByCode($code)
	{
		return $this->errorCollection->getErrorByCode($code);
	}
}

/**
 * Class SimpleRightBuilder
 * @package Bitrix\Disk
 * @internal
 */
final class SimpleRightBuilder
{
	/** @var \Bitrix\Main\DB\Connection */
	private $connection;
	/** @var \Bitrix\Main\Db\SqlHelper */
	private $sqlHelper;
	private $objectId;

	/**
	 * SimpleRightBuilder constructor.
	 * @param int $objectId Object id. Root of storage.
	 */
	public function __construct($objectId)
	{
		$this->objectId = $objectId;
		$this->connection = Application::getConnection();
		$this->sqlHelper = Application::getConnection()->getSqlHelper();
	}

	/**
	 * Runs simple right builder.
	 * @return void
	 */
	public function run()
	{
		$this
			->cleanTree()
			->fillTree()
			->workWithNegativeNodes()
		;
	}

	/**
	 * Works with nodes which have negative rights.
	 *
	 * We have to get all negative nodes in subtree and order by DEPTH_LEVEL ASC.
	 * Then we go from each negative node up and calculate opportunity to read this object by ACCESS_CODE.
	 * If we have positive right on different TASK_ID in subtree, then we can't delete simple rights from subtree.
	 * If we don't have positive right on different TASK_ID in subtree, then we delete simple rights from subtree
	 * before we find another positive rights with same ACCESS_CODE.
	 *
	 * @return $this
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	private function workWithNegativeNodes()
	{
		$negativeNodes = $this->connection->query("
			SELECT
				r.ACCESS_CODE, r.TASK_ID,
				r.OBJECT_ID, p.DEPTH_LEVEL
			FROM b_disk_right r
				INNER JOIN b_disk_object_path p ON p.OBJECT_ID = r.OBJECT_ID
			WHERE
				p.PARENT_ID = {$this->objectId} AND r.NEGATIVE = 1
		")->fetchAll();

		$rightsManager = Driver::getInstance()->getRightsManager();
		Collection::sortByColumn($negativeNodes, ['DEPTH_LEVEL' => SORT_ASC]);
		foreach($negativeNodes as $negativeNode)
		{
			$nodeObject = BaseObject::buildFromArray([
				'ID' => $negativeNode['OBJECT_ID'],
				'TYPE' => ObjectTable::TYPE_FOLDER,
			]);

			$runClean = true;
			foreach($rightsManager->getAllListNormalizeRights($nodeObject) as $right)
			{
				if($right['ACCESS_CODE'] !== $negativeNode['ACCESS_CODE'])
				{
					continue;
				}
				//the right goes from parent
				if(
					!empty($right['NEGATIVE'])
					&& $right['OBJECT_ID'] != $negativeNode['OBJECT_ID']
					&& $right['TASK_ID'] == $negativeNode['TASK_ID']
				)
				{
					$runClean = false;

					break;
				}
				if(!empty($right['NEGATIVE']))
				{
					continue;
				}

				if($rightsManager->containsOperationInTask($rightsManager::OP_READ, $right['TASK_ID']))
				{
					$runClean = false;

					break;
				}
			}
			unset($right);

			if(!$runClean)
			{
				//the node and all sub-elements inherit OP_READ from another positive right.
				continue;
			}

			$this->deleteSimpleRightFromSubTree($negativeNode['OBJECT_ID'], $negativeNode['ACCESS_CODE']);
		}
		unset($negativeNode);

		return $this;
	}

	/**
	 * Deletes simple rights from subtree of object by ACCESS_CODE.
	 * Skips nodes affected by positive right with same ACCESS_CODE.
	 * @param int $objectId Object id.
	 * @param string $accessCode Access code.
	 * @return void
	 */
	private function deleteSimpleRightFromSubTree($objectId, $accessCode)
	{
		//need to delete simple rights from descendants
		$objectIds = $this->getConflictRightsInSubTree($objectId, $accessCode);

		$objectId = (int)$objectId;
		$accessCode = $this->sqlHelper->forSql($accessCode);

		if(!$objectIds)
		{
			//we have to destroy simple right from all descendants and from current OBJECT_ID
			$this->connection->queryExecute("
				DELETE simple FROM b_disk_simple_right simple
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = simple.OBJECT_ID
				WHERE p.PARENT_ID = {$objectId} AND simple.ACCESS_CODE = '{$accessCode}'
			");
		}
		else
		{
			//we have to destroy simple right from all descendants and from current OBJECT_ID without nodes with conflict rights in path.
			$this->connection->queryExecute("
				DELETE simple FROM b_disk_simple_right simple
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = simple.OBJECT_ID
				WHERE
					p.PARENT_ID = {$objectId} AND simple.ACCESS_CODE = '{$accessCode}' AND
					NOT EXISTS(
						SELECT 'x' FROM b_disk_object_path pp
							WHERE pp.OBJECT_ID = p.OBJECT_ID AND
							pp.PARENT_ID IN (" . implode(',', $objectIds) . ") )
			");
		}
	}

	/**
	 * Returns list of id of objects which act by positive rights on descendants objects by the same ACCESS_CODE.
	 * @param int $objectId Object id.
	 * @param string $accessCode Access code.
	 * @return array
	 */
	private function getConflictRightsInSubTree($objectId, $accessCode)
	{
		$objectId = (int)$objectId;
		$accessCode = $this->sqlHelper->forSql($accessCode);

		$rights = $this->connection->query("
			SELECT r.OBJECT_ID
			FROM b_disk_right r
				INNER JOIN b_disk_object_path p ON p.OBJECT_ID = r.OBJECT_ID
			WHERE
				p.PARENT_ID = {$objectId} AND
				r.NEGATIVE = 0 AND
				r.ACCESS_CODE = '{$accessCode}'
		")->fetchAll();

		$ids = [];
		foreach($rights as $i => $right)
		{
			$ids[] = $right['OBJECT_ID'];
		}
		unset($right);

		return $ids;
	}

	/**
	 * Deletes all simple rights from subtree.
	 * @return $this
	 */
	private function cleanTree(): self
	{
		if ($this->connection instanceof MysqlCommonConnection)
		{
			$this->connection->queryExecute("
				DELETE r FROM b_disk_simple_right r
					INNER JOIN b_disk_object_path p ON p.OBJECT_ID = r.OBJECT_ID
				WHERE p.PARENT_ID = {$this->objectId}
			");
		}
		else
		{
			$this->connection->queryExecute("
				DELETE FROM b_disk_simple_right r
					USING b_disk_object_path p
				WHERE p.OBJECT_ID = r.OBJECT_ID AND p.PARENT_ID = {$this->objectId}
			");
		}

		return $this;
	}

	/**
	 * Fills subtree by simple rights.
	 * Any positive rights, which contains operation OP_READ, will fill subtree. It's unnecessary has node negative rights
	 * and not.
	 * @return $this
	 */
	private function fillTree()
	{
		if($this->hasAllTasksWithOperationRead())
		{
			$this->connection->queryExecute("
				INSERT INTO b_disk_simple_right (OBJECT_ID, ACCESS_CODE)
				SELECT DISTINCT pathchild.OBJECT_ID, r.ACCESS_CODE FROM b_disk_object_path path
				    INNER JOIN b_disk_right r ON r.OBJECT_ID = path.OBJECT_ID
				    INNER JOIN b_disk_object_path pathchild ON pathchild.PARENT_ID = r.OBJECT_ID
				WHERE path.PARENT_ID = {$this->objectId} AND r.NEGATIVE = 0
			");
		}
		else
		{
			$ids = [];
			foreach($this->getTasksWithOperationRead() as $task)
			{
				$ids[] = (int)$task['ID'];
			}
			unset($task);

			if(!$ids)
			{
				return $this;
			}

			$this->connection->queryExecute("
				INSERT INTO b_disk_simple_right (OBJECT_ID, ACCESS_CODE)
				SELECT DISTINCT pathchild.OBJECT_ID, r.ACCESS_CODE FROM b_disk_object_path path
				    INNER JOIN b_disk_right r ON r.OBJECT_ID = path.OBJECT_ID
				    INNER JOIN b_disk_object_path pathchild ON pathchild.PARENT_ID = r.OBJECT_ID
				WHERE path.PARENT_ID = {$this->objectId} AND r.NEGATIVE = 0 AND r.TASK_ID IN (" . implode(', ', $ids) . ")
			");
		}

		return $this;
	}

	/**
	 * Returns tasks which contains operation OP_READ.
	 * @return array
	 */
	private function getTasksWithOperationRead()
	{
		$rightsManager = Driver::getInstance()->getRightsManager();

		$tasks = $rightsManager->getTasks();
		$readableTasks = [];
		foreach($tasks as $task)
		{
			if($rightsManager->containsOperationInTask($rightsManager::OP_READ, $task['ID']))
			{
				$readableTasks[$task['ID']] = $task;
			}
		}
		unset($task);

		return $readableTasks;
	}

	/**
	 * Tells true if all tasks in module disk have operation OP_READ.
	 * @return bool
	 */
	private function hasAllTasksWithOperationRead()
	{
		$rightsManager = Driver::getInstance()->getRightsManager();
		$tasks = $rightsManager->getTasks();

		return count($tasks) === count($this->getTasksWithOperationRead());
	}
}

final class DataSetOfRights extends \Bitrix\Disk\Type\DataSet
{
	public function filterByTaskId($taskId)
	{
		return $this->filterByField('TASK_ID', $taskId);
	}

	public function filterByAccessCode($accessCode)
	{
		return $this->filterByField('ACCESS_CODE', $accessCode);
	}

	public function filterNegative()
	{
		return $this->filterByField('NEGATIVE', true);
	}

	public function filterPositive()
	{
		return $this->filterByCallback(function($item) {
			return empty($item['NEGATIVE']);
		});
	}
}
