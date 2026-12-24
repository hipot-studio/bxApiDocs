<?php

namespace Bitrix\Disk;

use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryNudgeHandler;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkSupportService;
use Bitrix\Disk\Internal\Enum\ExternalLinkScenario;
use Bitrix\Disk\Internal\Enum\SharingMemberType;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkScenarioRegistry;
use Bitrix\Disk\Internal\Service\ExternalLink\MailAttachmentLinkContract;
use Bitrix\Disk\Internal\Service\Folder\MailAttachmentsFolderPredicate;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeSessionTerminator;
use Bitrix\Disk\Internal\Service\Sharing\FolderLinkCoverage;
use Bitrix\Disk\Internal\Service\Sync\Access\PublicAccessPublisher;
use Bitrix\Disk\Internal\Service\Sync\Journal\ChangeType;
use Bitrix\Disk\Internal\Service\Sync\Journal\JournalWriter;
use Bitrix\Disk\Internal\Service\Sync\Journal\TombstoneReason;
use Bitrix\Disk\Internal\Service\Trash\TrashSessionTerminator;
use Bitrix\Disk\Internal\Service\UnifiedLink\UniqueCodeBackfiller;
use Bitrix\Disk\Internal\Service\Audit\AuditObjectEventProducer;
use Bitrix\Disk\Internal\Service\Audit\AuditOperationContext;
use Bitrix\Disk\Internal\Service\Audit\AuditOperationContextStack;
use Bitrix\Disk\Internal\Service\Audit\AuditPublicLinkEventProducer;
use Bitrix\Disk\Internal\Service\Audit\AuditCommitBoundary;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionException;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionResult;
use Bitrix\Disk\Internal\Service\UploadCleanup\MarkerService;
use Bitrix\Disk\Internals\Entity\ModelSynchronizer;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Internals\ObjectNameService;
use Bitrix\Disk\Internals\ObjectOptionsTable;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\SharingTable;
use Bitrix\Disk\Realtime\Events\ObjectEvent;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\Ui\Avatar;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Entity\AddResult;
use Bitrix\Main\Entity\Result;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

abstract class BaseObject extends Internals\Model implements \JsonSerializable
{
	public const ERROR_NON_UNIQUE_NAME                  = 'DISK_OBJ_22000';
	public const ERROR_RESTORE_UNDER_LINK_WRONG_TYPE    = 'DISK_OBJ_22001';
	public const ERROR_MOVE_ROLLBACK_FAILED             = 'DISK_OBJ_22002';
	public const ERROR_MOVE_RIGHTS_TRANSFER_FAILED      = 'DISK_OBJ_22003';
	public const ERROR_EXTERNAL_LINK_ON_STORAGE_ROOT    = 'DISK_OBJ_22004';
	public const ERROR_MOVE_INSIDE_EXTERNAL_TRANSACTION = 'DISK_OBJ_22005';
	public const ERROR_RESTORE_LINK_REAL_OBJECT_NOT_FOUND = 'DISK_OBJ_22006';

	private const OBJECT_OPTIONS_PRELOAD_CHUNK = 500;

	/** @var string */
	protected $name;
	/** @var string */
	protected $label;
	/** @var string */
	protected $code;
	/** @var string */
	protected $xmlId;
	/** @var int */
	protected $storageId;
	/** @var  Storage */
	protected $storage;
	/** @var int */
	protected $type;
	/** @var int */
	protected $realObjectId;
	/** @var BaseObject */
	protected $realObject;
	/** @var int */
	protected $parentId;
	/** @var Folder */
	protected $parent;
	/** @var Document\CloudImport\Entry */
	protected $lastCloudImport;
	/** @var string */
	protected $contentProvider;
	/** @var int */
	protected $deletedType;
	/** @var ObjectLock */
	protected $lock;
	/** @var ObjectTtl */
	protected $ttl;

	/** @var DateTime */
	protected $createTime;
	/** @var DateTime */
	protected $updateTime;
	/** @var DateTime */
	protected $syncUpdateTime;
	/** @var DateTime */
	protected $deleteTime;

	/** @var int */
	protected $createdBy;
	/** @var  User */
	protected $createUser;
	/** @var int */
	protected $updatedBy;
	/** @var  User */
	protected $updateUser;
	/** @var int */
	protected $deletedBy;
	/** @var  User */
	protected $deleteUser;
	/** @var string|null */
	protected $uniqueCode;
	protected bool $hasUploadCleanupMarker = false;
	protected ?array $objectOptions = null;

	/**
	 * Whether an operation over a subtree reached this object rather than started on it. The journal of
	 * changes takes one record on the root of such an operation, and the object a cascade merely reached
	 * publishes nothing: a folder of ten thousand children would otherwise write ten thousand records
	 * saying what the record of the root already says.
	 *
	 * Set by the cascade itself - {@see Folder::deleteTree()}, {@see Folder::restore()} - because the
	 * root of an operation is known to the code running it and cannot be told from the state of a row.
	 * A restore from the depth of a trashed folder sets it too, on the folders of the chain it trashes
	 * again only to restore them a moment later {@see recalculateDeletedTypeAfterRestore()}.
	 */
	protected bool $journalCascadeChild = false;

	/**
	 * Whether this file has sessions waiting for the drop of the trash, when the restore of a folder has asked it for
	 * the whole portion at once {@see Folder::restore()}; null - not known, the restore of the file asks itself.
	 */
	protected ?bool $hasDropPendingSessions = null;

	private ?JournalWriter $journalWriter = null;

	/**
	 * Returns the fully qualified name of table class which belongs to current model.
	 * @throws \Bitrix\Main\NotImplementedException
	 * @return string
	 */
	public static function getTableClassName()
	{
		return ObjectTable::className();
	}

	/**
	 * Checks rights to change rights on current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canChangeRights(SecurityContext $securityContext)
	{
		return $securityContext->canChangeRights($this->id);
	}

	/**
	 * Checks rights to delete current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canDelete(SecurityContext $securityContext)
	{
		return $securityContext->canDelete($this->id);
	}

	/**
	 * Checks rights to mark deleted current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canMarkDeleted(SecurityContext $securityContext)
	{
		return $securityContext->canMarkDeleted($this->id);
	}

	/**
	 * Checks rights to move current object in new destination object.
	 * @param SecurityContext $securityContext Security context.
	 * @param BaseObject $targetObject New destination object.
	 * @return bool
	 */
	public function canMove(SecurityContext $securityContext, self $targetObject)
	{
		return $securityContext->canMove($this->id, $targetObject->getRealObjectId());
	}

	/**
	 * Checks rights to read current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canRead(SecurityContext $securityContext)
	{
		return $securityContext->canRead($this->id);
	}

	/**
	 * Checks rights to download current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canDownload(SecurityContext $securityContext): bool
	{
		return $securityContext->canDownload($this->getRealObjectId());
	}

	/**
	 * Checks rights to rename current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canRename(SecurityContext $securityContext)
	{
		return $securityContext->canRename($this->id);
	}

	/**
	 * Checks rights to restore current object from trash can.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canRestore(SecurityContext $securityContext)
	{
		return
			$securityContext->canRestore($this->id)
			|| (
				$securityContext->canMarkDeleted($this->id)
				&& $this->deletedBy == $securityContext->getUserId()
				&& $this->deletedBy
			);
	}

	/**
	 * Checks rights to share current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canShare(SecurityContext $securityContext)
	{
		return $securityContext->canShare($this->id);
	}

	/**
	 * Checks rights to update (content) current object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canUpdate(SecurityContext $securityContext)
	{
		return $securityContext->canUpdate($this->id);
	}

	/**
	 * Checks rights to update current object by cloud import.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canUpdateByCloudImport(SecurityContext $securityContext)
	{
		return
				$this->getContentProvider()
				&& $this->getCreatedBy() == $securityContext->getUserId()
				&& $securityContext->canUpdate($this->id);
	}

	/**
	 * Checks rights to lock (content) the object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canLock(SecurityContext $securityContext)
	{
		return $securityContext->canUpdate($this->id);
	}

	/**
	 * Checks rights to unlock (content) the object.
	 * @param SecurityContext $securityContext Security context.
	 * @return bool
	 */
	public function canUnlock(SecurityContext $securityContext)
	{
		return $securityContext->canUpdate($this->id);
	}

	/**
	 * Returns time of create object.
	 * @return DateTime
	 */
	public function getCreateTime()
	{
		return $this->createTime;
	}

	/**
	 * Returns id of user, who created object.
	 * @return int
	 */
	public function getCreatedBy()
	{
		return $this->createdBy;
	}

	/**
	 * Returns user model, who created object.
	 * @return User
	 */
	public function getCreateUser()
	{
		if($this->isLoadedAttribute('createUser') && $this->createUser && $this->createdBy == $this->createUser->getId())
		{
			return $this->createUser;
		}
		$this->createUser = User::getModelForReferenceField($this->createdBy, $this->createUser);
		$this->setAsLoadedAttribute('createUser');

		return $this->createUser;
	}

	/**
	 * Returns time of delete object.
	 * @return DateTime
	 */
	public function getDeleteTime()
	{
		return $this->deleteTime;
	}

	public function getUniqueCode(): ?string
	{
		if (empty($this->uniqueCode))
		{
			$uniqueCodeBackfiller = ServiceLocator::getInstance()->get(UniqueCodeBackfiller::class);

			return $uniqueCodeBackfiller->getBackfilledUniqueCode((int)$this->getId());
		}

		return $this->uniqueCode;
	}

	public function getStoredUniqueCode(): ?string
	{
		return $this->uniqueCode === '' ? null : $this->uniqueCode;
	}

	protected function update(array $data)
	{
		$hasUploadCleanupMarker = $this->getUploadCleanupMarkerPresenceHint();
		if ($hasUploadCleanupMarker !== null)
		{
			$data['HAS_UPLOAD_CLEANUP_MARKER'] = $hasUploadCleanupMarker ? 1 : 0;
		}

		return parent::update($data);
	}

	/**
	 * Returns id of user, who deleted object.
	 * @return int
	 */
	public function getDeletedBy()
	{
		return $this->deletedBy;
	}

	/**
	 * Returns deleted type (@see ObjectTable).
	 * @return int
	 */
	public function getDeletedType()
	{
		return $this->deletedType;
	}

	/**
	 * Returns user model, who deleted object.
	 * @return User
	 */
	public function getDeleteUser()
	{
		if($this->isLoadedAttribute('deleteUser') && $this->deleteUser && $this->deletedBy == $this->deleteUser->getId())
		{
			return $this->deleteUser;
		}
		$this->deleteUser = User::getModelForReferenceField($this->deletedBy, $this->deleteUser);
		$this->setAsLoadedAttribute('deleteUser');

		return $this->deleteUser;
	}

	/**
	 * Returns real object of object.
	 *
	 * For example if object is link (@see FolderLink, @see FileLink), then method returns original object.
	 * @return BaseObject|Folder|File
	 */
	public function getRealObject()
	{
		if(!$this->isLink())
		{
			return $this;
		}

		// The id of a model loaded from the database is a string, the one of a model built in code is an int.
		$isResolved = $this->isLoadedAttribute('realObject')
			&& $this->realObject
			&& (int)$this->realObjectId === (int)$this->realObject->getId()
		;
		if($isResolved)
		{
			return $this->realObject;
		}
		$this->realObject = BaseObject::loadById($this->realObjectId);
		$this->setAsLoadedAttribute('realObject');

		return $this->realObject;
	}

	/**
	 * Hands over the original of the link loaded elsewhere, so that a batch read of originals serves this
	 * model too and getRealObject() sends no query. An object which is not a link or an original of another
	 * object is ignored.
	 *
	 * @internal
	 * @param BaseObject $realObject Original of the link.
	 * @return void
	 */
	public function primeRealObject(BaseObject $realObject): void
	{
		if (!$this->isLink() || (int)$realObject->getId() !== (int)$this->realObjectId)
		{
			return;
		}

		$this->realObject = $realObject;
		$this->setAsLoadedAttribute('realObject');
	}

	/**
	 * Returns id of real object of object.
	 *
	 * For example if object is link (@see FolderLink, @see FileLink), then method returns id of original object.
	 * @return int
	 */
	public function getRealObjectId()
	{
		return $this->isLink() ? $this->realObjectId : $this->id;
	}

	public function getUploadCleanupMarkerPresenceHint(): ?bool
	{
		if (!$this->isLoadedAttribute('hasUploadCleanupMarker'))
		{
			return null;
		}

		return (new MarkerService())->markerPresenceHint(
			(int)$this->getId(),
			$this->hasUploadCleanupMarker,
		);
	}

	/**
	 * Returns true if object is moved in trash can.
	 * @return boolean
	 */
	public function isDeleted()
	{
		return $this->deletedType != ObjectTable::DELETED_TYPE_NONE;
	}

	/**
	 * Returns name of object.
	 * Be careful: the method returns name without possible trash can suffix.
	 * @return string
	 */
	public function getName()
	{
		if($this->label === null)
		{
			$this->label = $this->getNameWithoutTrashCanSuffix();
		}

		return $this->label;
	}

	/**
	 * Returns original name of object.
	 * May contains trash can suffix.
	 * @return string
	 */
	public function getOriginalName()
	{
		return $this->name;
	}

	protected function getNameWithTrashCanSuffix()
	{
		return Ui\Text::appendTrashCanSuffix($this->name);
	}

	protected function getNameWithoutTrashCanSuffix()
	{
		return Ui\Text::cleanTrashCanSuffix($this->name);
	}

	/**
	 * Returns code of object.
	 * Code is used for working with object by symbolic name.
	 * @return string
	 */
	public function getCode()
	{
		return $this->code;
	}

	/**
	 * Returns xml id of object.
	 * @return string
	 */
	public function getXmlId()
	{
		return $this->xmlId;
	}

	/**
	 * Returns id of parent object.
	 * If object is root, then method returns null.
	 * @return int
	 */
	public function getParentId()
	{
		return $this->parentId;
	}

	/**
	 * Returns content provider of object.
	 * Content provider determines service which provided object (for ex. Dropbox).
	 * @return string
	 */
	public function getContentProvider()
	{
		return $this->contentProvider;
	}

	/**
	 * Returns id of storage.
	 * @return int
	 */
	public function getStorageId()
	{
		return $this->storageId;
	}

	/**
	 * Returns storage model.
	 * @return Storage|null
	 */
	public function getStorage()
	{
		if(!$this->storageId)
		{
			return null;
		}

		if($this->isLoadedAttribute('storage') && $this->storage && $this->storageId == $this->storage->getId())
		{
			return $this->storage;
		}
		$this->storage = Storage::loadById($this->storageId, ['ROOT_OBJECT']);
		$this->setAsLoadedAttribute('storage');

		return $this->storage;
	}

	/**
	 * Returns type (folder or file).
	 * @see ObjectTable::TYPE_FOLDER, ObjectTable::TYPE_FILE.
	 * @return int
	 */
	public function getType()
	{
		return $this->type;
	}

	/**
	 * Returns size in bytes.
	 *
	 * @param null $filter
	 *
	 * @return int
	 */
	abstract public function getSize($filter = null);

	/**
	 * Returns time of update object. If not set returns create time.
	 * @return DateTime
	 */
	public function getUpdateTime()
	{
		return $this->updateTime ?: $this->createTime;
	}

	/**
	 * Returns sync time object.
	 * @return DateTime
	 */
	public function getSyncUpdateTime()
	{
		return $this->syncUpdateTime;
	}

	/**
	 * Returns id of user, who updated object.
	 * @return int
	 */
	public function getUpdatedBy()
	{
		return $this->updatedBy;
	}

	/**
	 * Returns user model, who created object.
	 * @return User
	 */
	public function getUpdateUser()
	{
		if($this->isLoadedAttribute('updateUser') && $this->updateUser && $this->updatedBy == $this->updateUser->getId())
		{
			return $this->updateUser;
		}
		$this->updateUser = User::getModelForReferenceField($this->updatedBy, $this->updateUser);
		$this->setAsLoadedAttribute('updateUser');

		return $this->updateUser;
	}

	/**
	 * Adds external link.
	 * @param array $data Data to create new external link (@see ExternalLink).
	 * @return bool|ExternalLink
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public function addExternalLink(array $data, ?AuditTransaction $auditTransaction = null)
	{
		$this->errorCollection->clear();
		$cleanupObject = $this->getRealObject();
		if ($cleanupObject?->isRoot())
		{
			$this->errorCollection[] = new Error(
				Loc::getMessage('DISK_OBJECT_MODEL_ERROR_EXTERNAL_LINK_ON_STORAGE_ROOT'),
				self::ERROR_EXTERNAL_LINK_ON_STORAGE_ROOT,
			);

			return false;
		}
		$cleanupObjectId = (int)($cleanupObject?->getId() ?: $this->getId());
		$hasCleanupMarker = $cleanupObject?->getUploadCleanupMarkerPresenceHint();
		$markerService = new MarkerService();
		if (!$markerService->revokeBeforeUse($cleanupObjectId, $hasCleanupMarker))
		{
			$this->errorCollection[] = new Error(MarkerService::ERROR_FILE_IS_BEING_REMOVED);

			return false;
		}

		$data['OBJECT_ID'] = $this->id;

		// Only internal services assign a scenario, never the calling code.
		unset($data['SCENARIO']);

		$predicate = ServiceLocator::getInstance()->get(MailAttachmentsFolderPredicate::class);
		$isInsideMailAttachmentsTree = $predicate->isInsideMailAttachmentsTree((int)$this->id);

		if ($isInsideMailAttachmentsTree)
		{
			// Invariant: links to objects anywhere inside the mail attachments folder tree always
			// keep their settings locked. The client-supplied CAN_EDIT_SETTINGS is ignored so the
			// flag cannot be reset on link re-creation or by passing an explicit value in the request.
			$data['CAN_EDIT_SETTINGS'] = false;
		}

		$scenario = $this->resolveExternalLinkScenario($data, $isInsideMailAttachmentsTree);
		if ($scenario === ExternalLinkScenario::MailAttachments)
		{
			// The object remembers that its public link is a service one, so a link re-created from the
			// interface comes back as a service link and with the whole contract of it, not just with
			// its name: the settings of the request cannot widen what the recipient of the letter gets.
			$data = MailAttachmentLinkContract::applyTo($data);
		}

		$mutation = function () use ($data, $markerService, $cleanupObjectId, $hasCleanupMarker) {
			$addResult = ExternalLink::add(
				$data,
				$this->errorCollection,
				$markerService->markerPresenceHint($cleanupObjectId, $hasCleanupMarker ?? true),
			);
			if (!$addResult)
			{
				return null;
			}

			$authorId = isset($data['CREATED_BY']) ? (int)$data['CREATED_BY'] : null;
			$auditResult = (new AuditPublicLinkEventProducer())->publishCreated($addResult, $authorId);
			if (!$this->applyAuditResult($auditResult))
			{
				return null;
			}

			(new PublicAccessPublisher())->publishEnabled($addResult, $authorId);

			return $addResult;
		};
		$afterCommit = function () use ($data): void {
			$event = new Event(Driver::INTERNAL_MODULE_ID, 'onAfterAddExternalLinkToObject', [$this, $data]);
			$event->send();
		};

		if ($auditTransaction !== null)
		{
			$addResult = $this->runAuditCoveredMutation($mutation);
			if ($addResult)
			{
				$auditTransaction->addAfterCommit($afterCommit);
			}

			return $addResult;
		}

		$transactionResult = (new AuditTransaction(Application::getConnection()))->execute(
			function (AuditTransaction $transaction) use ($mutation, $afterCommit): AuditTransactionOutcome {
				$addResult = $mutation();
				if (!$addResult)
				{
					return AuditTransactionOutcome::failure(null);
				}

				$transaction->addAfterCommit($afterCommit);

				return AuditTransactionOutcome::success($addResult);
			},
		);

		if ($transactionResult->isSuccess())
		{
			return $transactionResult->getOutcome()->getValue();
		}

		$this->applyAuditTransactionFailure($transactionResult);

		return null;
	}

	private function applyAuditTransactionFailure(AuditTransactionResult $result): void
	{
		$exception = $result->getExceptions()[0] ?? null;
		if ($exception !== null)
		{
			$this->errorCollection[] = new Error($exception->getMessage());

			return;
		}

		if (!$result->isRollbackConfirmed())
		{
			$this->errorCollection[] = new Error('External link transaction failed.');
		}
	}

	/**
	 * The service nature of a link is bounded by three conditions at once: the object is marked as a
	 * service one, the link being created is a manual one and the object still lies inside the mail
	 * attachments folder tree. An automatic link and an object taken out of the tree get no scenario,
	 * so they keep asking the portal policy as any regular link does.
	 */
	private function resolveExternalLinkScenario(array $data, bool $isInsideMailAttachmentsTree): ?ExternalLinkScenario
	{
		if (!$isInsideMailAttachmentsTree || (int)($data['TYPE'] ?? 0) !== ExternalLink::TYPE_MANUAL)
		{
			return null;
		}

		return ServiceLocator::getInstance()->get(ExternalLinkScenarioRegistry::class)->getFor($this);
	}

	/**
	 * Returns external links by file.
	 * @param array $parameters Parameters.
	 * @return ExternalLink[]
	 * @deprecated
	 */
	public function getExternalLinks(array $parameters = [])
	{
		if (!isset($parameters['filter']))
		{
			$parameters['filter'] = [];
		}
		$parameters['filter']['OBJECT_ID'] = $this->id;

		if (!isset($parameters['order']))
		{
			$parameters['order'] = [
				'CREATE_TIME' => 'DESC',
			];
		}

		return ExternalLink::getModelList($parameters);
	}

	/**
	 * Tells if object is a link on another object.
	 * @return bool
	 */
	public function isLink()
	{
		return isset($this->realObjectId) && $this->realObjectId != $this->id;
	}

	/**
	 * Returns last cloud import entry of object.
	 * @see Document\CloudImport\ImportManager, @see Document\CloudImport\Entry.
	 * @return Document\CloudImport\Entry|
	 */
	public function getLastCloudImportEntry()
	{
		if($this->lastCloudImport === null)
		{
			$lastCloudImport = Document\CloudImport\Entry::getModelList([
				'filter' => [
					'OBJECT_ID' => $this->getRealObjectId(),
				],
				'order' => [
					'ID' => 'DESC',
				],
				'limit' => 1,
			]);
			if(!$lastCloudImport)
			{
				return null;
			}
			$this->lastCloudImport = array_pop($lastCloudImport);
		}

		return $this->lastCloudImport;
	}

	/**
	 * Renames object.
	 * @param string $newName New name.
	 * @param bool $generateUniqueName Generates unique name for object in directory.
	 * @return bool
	 * @internal
	 */
	public function renameInternal(string $newName, bool $generateUniqueName = false): bool
	{
		$this->errorCollection->clear();

		if (!$newName)
		{
			$this->errorCollection[] = new Error('Empty name.');

			return false;
		}

		if ($this->name === $newName)
		{
			return true;
		}

		$nameService = new ObjectNameService($newName, $this->getParentId(), $this->getType());
		$nameService->requireOpponentId();
		$nameService->excludeId($this->getId());
		if ($generateUniqueName)
		{
			$nameService->requireUniqueName();
		}

		$result = $nameService->prepareName();
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return false;
		}

		$newName = $result->getName();
		$now = new DateTime();

		$data = [
			'NAME' => $newName,
			'SYNC_UPDATE_TIME' => $now,
			'UPDATE_TIME' => $now,
		];
		$currentUserId = (int)CurrentUser::get()->getId();
		if ($currentUserId > 0)
		{
			$data['UPDATED_BY'] = $currentUserId;
		}

		$oldName = $this->name;
		$success = $this->runAuditCoveredMutation(function () use ($data, $newName, $oldName): bool {
			if ($this instanceof File)
			{
				Driver::getInstance()->getIndexManager()->lockBoardBeforeRename($this);
			}
			$success = $this->update($data);
			if (!$success)
			{
				return false;
			}

			if ($this instanceof File)
			{
				// getName() keeps the old name in the label
				$this->label = null;
				Driver::getInstance()->getIndexManager()->changeBoardHeadInRename($this);
			}

			$auditResult = (new AuditObjectEventProducer())->publishRenamed($this, $oldName, $newName);

			return $this->applyAuditResult($auditResult);
		});
		if (!$success)
		{
			return false;
		}

		$this->label = null;
		Driver::getInstance()->getIndexManager()->changeName($this, $oldName);
		Driver::getInstance()->sendChangeStatusToSubscribers($this, 'quick');
		$this->publishRenameToJournal();

		$event = new Event(Driver::INTERNAL_MODULE_ID, 'onAfterRenameObject', [$this, $oldName, $newName]);
		$event->send();

		return true;
	}

	/**
	 * A rename reported to the journal, which is kept over real objects.
	 *
	 * A link carries a name of its own and it is that name the client shows, while the object behind the
	 * link keeps the one it had. What changed for the audience of that object is a place of it and not
	 * its name, and it is published in the same shape the appearance and the disappearance of a link are.
	 *
	 * The author is the user of the request. The method is reached from a dozen callers that pass none
	 * and the row of a rename carries no author of its own either; where there is no user - an agent, the
	 * console - the record belongs to a background mechanism and says so by carrying no author (DTO-03).
	 */
	private function publishRenameToJournal(): void
	{
		$currentUserId = (int)CurrentUser::get()->getId();
		$authorId = $currentUserId > 0 ? $currentUserId : null;

		if ($this->isLink())
		{
			$this->publishToJournal(ChangeType::Updated, $authorId, ['places']);

			return;
		}

		$this->publishToJournal(ChangeType::Renamed, $authorId, ['name']);
	}

	/**
	 * Renames object.
	 * @param string $newName New name.
	 * @return bool
	 */
	public function rename(string $newName, bool $generateUniqueName = false)
	{
		$success = $this->renameInternal($newName, $generateUniqueName);
		if ($success)
		{
			$this->changeParentUpdateTime();

			$objectEvent = $this->makeObjectEvent(
				'objectRenamed',
				[
					'object' => [
						'id' => (int)$this->getId(),
						'type' => (int)$this->getType(),
						'name' => $this->getName(),
						'parentId' => (int)$this->getParentId(),
					],
				],
			);
			$objectEvent->sendToObjectChannel();
		}

		return $success;
	}

	/**
	 * Changes field update time of parent.
	 * @param DateTime|null $datetime Datetime.
	 * @return bool
	 */
	protected function changeParentUpdateTime(?DateTime $datetime = null, $updatedBy = null)
	{
		$parent = $this->getParent();
		if (!$parent)
		{
			return false;
		}

		$data = [
			'UPDATE_TIME' => $datetime ?: new DateTime(),
		];

		if ($updatedBy)
		{
			$data['UPDATED_BY'] = $updatedBy;
		}

		return $parent->update($data);
	}

	/**
	 * Changes field update time.
	 * @param DateTime|null $datetime Datetime.
	 * @return bool
	 */
	protected function changeSelfUpdateTime(?DateTime $datetime = null)
	{
		return $this->update([
			'UPDATE_TIME' => $datetime ?: new DateTime(),
		]);
	}

	/**
	 * Changes xml id on current element.
	 * @param string $newXmlId New xml id.
	 * @return bool
	 */
	public function changeXmlId($newXmlId)
	{
		return $this->update(['XML_ID' => $newXmlId]);
	}

	/**
	 * Changes code on current element.
	 * @param string $newCode New code.
	 * @return bool
	 */
	public function changeCode($newCode)
	{
		return $this->update(['CODE' => $newCode]);
	}

	/**
	 * Copies object to target folder.
	 * @param Folder $targetFolder Target folder.
	 * @param int    $updatedBy Id of user.
	 * @param bool   $generateUniqueName Generates unique name for object in directory.
	 * @return BaseObject|null
	 */
	abstract public function copyTo(Folder $targetFolder, $updatedBy, $generateUniqueName = false);

	/**
	 * @param array $options Options of the write operation (@see \Bitrix\Disk\File::addVersion()): what the
	 *                       content copied inside the transaction is judged by. A model writing no content
	 *                       of its own leaves them unread.
	 */
	protected function copyToInsideAuditTransaction(
		Folder $targetFolder,
		$updatedBy,
		bool $generateUniqueName,
		AuditTransaction $auditTransaction,
		bool $publishRootAudit,
		array $options = [],
	): ?BaseObject
	{
		return $this->copyTo($targetFolder, $updatedBy, $generateUniqueName);
	}

	protected function unwrapAuditCommandResult(AuditTransactionResult $result): mixed
	{
		$callbackException = $result->getCallbackException();
		if (
			$callbackException !== null
			&& $result->isRollbackConfirmed()
			&& count($result->getCallbackExceptions()) === 1
			&& $result->getCompensationExceptions() === []
		)
		{
			throw $callbackException;
		}

		if (
			$result->isRollbackConfirmed()
			&& $result->getCallbackExceptions() === []
			&& $result->getCompensationExceptions() === []
		)
		{
			return $result->getOutcome()->getValue();
		}

		if ($result->isSuccess())
		{
			return $result->getOutcome()->getValue();
		}

		throw new AuditTransactionException($result);
	}

	/**
	 * A write which carries a name is refused by the index over the pair of name and parent, so it means
	 * a name already taken in the folder. The other unique index of the table guards the unique code and
	 * keeps the generic error.
	 */
	protected function createDuplicateEntryError(array $data): Error
	{
		if (!array_key_exists('NAME', $data))
		{
			return parent::createDuplicateEntryError($data);
		}

		return new Error(
			Loc::getMessage('DISK_OBJECT_MODEL_ERROR_NON_UNIQUE_NAME'),
			self::ERROR_NON_UNIQUE_NAME
		);
	}

	/**
	 * Builds a name which is free in any folder, so the object can be parked under it while it travels
	 * between folders.
	 */
	protected function generateUniqueTmpName(): string
	{
		$uniqueTmpName = $this->name;

		$uniquePart = '_' . Random::getString(32);
		$maxAllowedLength = 255 - mb_strlen($uniquePart);

		if (mb_strlen($this->name) > $maxAllowedLength)
		{
			$uniqueTmpName = mb_substr($this->name, 0, $maxAllowedLength);
		}
		$uniqueTmpName .= $uniquePart;

		return $uniqueTmpName;
	}

	/**
	 * Moves object to another folder.
	 * Support cross-storage move (mark deleted + create new)
	 * A cross-storage move inside an open database transaction runs under a savepoint of its own; it is refused
	 * inside an active audit transaction.
	 * @param Folder $folder             Destination folder.
	 * @param int    $movedBy            User id of user, which move file.
	 * @param bool   $generateUniqueName Generates unique name for object if in destination directory.
	 * @return BaseObject|null
	 */
	public function moveTo(Folder $folder, $movedBy, $generateUniqueName = false)
	{
		$this->errorCollection->clear();

		if($this->getId() == $folder->getId())
		{
			return $this;
		}

		if (!$this->getParentId() && $this instanceof Folder)
		{
			return $this;
		}

		$realStorageIdSource = $this->getStorageId();
		$realStorageIdTarget = $folder->getRealObject()->getStorageId();
		$oldParentId = (int)$this->getParentId();

		if (AuditOperationContextStack::current() === null)
		{
			return AuditOperationContextStack::runWithContext(
				AuditOperationContext::create(
					actionKind: $realStorageIdSource == $realStorageIdTarget
						? AuditOperationContext::ACTION_EXPLICIT_MOVE
						: AuditOperationContext::ACTION_CROSS_STORAGE_MOVE,
					selectedTargetIds: [(string)$this->getId()],
				),
				fn() => $this->moveTo($folder, $movedBy, $generateUniqueName),
			);
		}

		$realFolderId = $folder->getRealObject()->getId();
		if($this->getParentId() == $realFolderId)
		{
			return $this;
		}

		$ancestors = ObjectPathTable::getAncestors($folder->getId());
		if (in_array($this->getRealObjectId(), array_column($ancestors, 'PARENT_ID'), true))
		{
			$this->errorCollection[] = new Error(Loc::getMessage('DISK_OBJECT_MODEL_INVALID_MOVEMENT_TO_CHILD'));

			return null;
		}

		$nameService = new ObjectNameService($this->name, $realFolderId, $this->getType());
		if ($generateUniqueName)
		{
			$nameService->requireUniqueName();
		}

		$result = $nameService->prepareName();
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return null;
		}

		$possibleNewName = $result->getName();

		$formatPolicyError = $this->findFormatPolicyErrorForMove((int)$movedBy);
		if ($formatPolicyError)
		{
			$this->errorCollection[] = $formatPolicyError;

			return null;
		}

		if ($realStorageIdSource != $realStorageIdTarget)
		{
			return $this->moveToAnotherStorageInsideAuditTransaction(
				$folder,
				$movedBy,
				$possibleNewName,
				$realStorageIdSource,
				$oldParentId,
			);
		}

		$object = $this->runAuditCoveredMutation(function (AuditTransaction $transaction) use (
			$folder,
			$movedBy,
			$possibleNewName,
			$generateUniqueName,
			$realStorageIdSource,
			$oldParentId
		) {
			$object = $this->moveInSameStorageUnderName(
				$folder,
				$movedBy,
				$possibleNewName,
				$generateUniqueName,
				$transaction,
			);

			if($object === null)
			{
				return null;
			}
			$transaction->addCompensation(function (): void {
				$sourceRow = ObjectTable::getByPrimary($this->getId())->fetch();
				if ($sourceRow)
				{
					$this->setAttributes($sourceRow);
				}
			});

			$auditResult = (new AuditObjectEventProducer())->publishMoved(
				$object,
				(int)$movedBy,
				$oldParentId,
				(int)$object->getParentId(),
				(int)$realStorageIdSource,
				(int)$object->getStorageId()
			);
			if (!$this->applyAuditResult($auditResult))
			{
				return null;
			}

			return $object;
		});

		if($object !== null)
		{
			$folder->changeSelfUpdateTime();

			// A move across storages keeps no identity to report a move of: it is a copy and a trashing
			// of the source, and each of the two has already published a record of its own.
			if ($object === $this)
			{
				$this->publishToJournal(ChangeType::Moved, $movedBy, ['places']);
			}

			$event = new Event(Driver::INTERNAL_MODULE_ID, "onAfterMoveObject", [$this]);
			$event->send();
		}

		return $object;
	}

	/**
	 * Returns the refusal of the format policy of the one moving for what this object carries, or
	 * null when the move is allowed. Asked before anything of the move is written, whether the move
	 * stays within the storage or crosses to another one.
	 *
	 * @param int $movedBy User id of user, which moves object.
	 * @return Error|null
	 */
	protected function findFormatPolicyErrorForMove(int $movedBy): ?Error
	{
		return null;
	}

	private function moveToAnotherStorageInsideAuditTransaction(
		Folder $folder,
		$movedBy,
		string $possibleNewName,
		int $realStorageIdSource,
		int $oldParentId,
	): ?BaseObject
	{
		$connection = Application::getConnection();
		$transaction = new AuditTransaction($connection);
		$insideAuditTransaction = AuditTransaction::isActive($connection);
		$insideSavepoint = !$insideAuditTransaction && $transaction->canExecuteInsideSavepoint();
		if ($insideAuditTransaction || (!$insideSavepoint && $transaction->hasOpenDatabaseTransaction()))
		{
			$this->errorCollection[] = new Error(
				Loc::getMessage('DISK_OBJECT_MODEL_ERROR_MOVE_INSIDE_EXTERNAL_TRANSACTION'),
				self::ERROR_MOVE_INSIDE_EXTERNAL_TRANSACTION,
			);

			return null;
		}

		$runTransaction = $insideSavepoint
			? $transaction->executeInsideSavepoint(...)
			: $transaction->execute(...);
		// the source goes to the trash can as a step of the move, its author is not told about a deletion;
		// the notification is collected and sent by after-commit callbacks, which run inside the transaction call
		$deletionNotifyManager = Driver::getInstance()->getDeletionNotifyManager();
		$execute = static function (callable $command) use (
			$runTransaction,
			$deletionNotifyManager,
		): AuditTransactionResult {
			$deletionNotifyManager->mute();
			try
			{
				return $runTransaction($command);
			}
			finally
			{
				$deletionNotifyManager->unmute();
			}
		};
		$originalName = $this->name;
		$newObject = null;
		$result = $execute(
			function (AuditTransaction $transaction) use (
				$folder,
				$movedBy,
				$possibleNewName,
				$realStorageIdSource,
				$oldParentId,
				&$newObject,
			): AuditTransactionOutcome {
				$this->name = $possibleNewName;

				$object = $this->moveInAnotherStorage($folder, $movedBy, $transaction, $newObject);
				if ($object === null)
				{
					return AuditTransactionOutcome::failure();
				}

				if (!$folder->changeSelfUpdateTime())
				{
					$this->errorCollection->add($folder->getErrors());

					return AuditTransactionOutcome::failure();
				}

				$auditResult = (new AuditObjectEventProducer())->publishMoved(
					$this,
					(int)$movedBy,
					$oldParentId,
					(int)$object->getParentId(),
					$realStorageIdSource,
					(int)$object->getStorageId(),
				);
				if (!$this->applyAuditResult($auditResult))
				{
					return AuditTransactionOutcome::failure();
				}

				$transaction->addAfterCommit(function (): void {
					$event = new Event(Driver::INTERNAL_MODULE_ID, 'onAfterMoveObject', [$this]);
					$event->send();
				});

				return AuditTransactionOutcome::success($object);
			},
		);

		if ($result->isRollbackConfirmed())
		{
			$sourceRow = ObjectTable::getByPrimary($this->getId())->fetch();
			if ($sourceRow)
			{
				// the row brings the id back as a string, while the id itself cannot change
				unset($sourceRow['ID']);
				$this->setAttributes($sourceRow);
			}
			else
			{
				$this->name = $originalName;
			}
		}

		return $this->unwrapMoveToAnotherStorageResult($result, $newObject, $folder);
	}

	/**
	 * Moves the object and only then gives it the name prepared for the target folder.
	 * The prepared name is free in the target folder, but can be taken in the source one, and the unique index
	 * of the object table covers the pair of name and parent, so renaming before the move breaks on a collision
	 * which has nothing to do with the destination. While the object travels it wears a temporary name free
	 * in any folder.
	 * @return $this|null
	 */
	private function moveInSameStorageUnderName(
		Folder $folder,
		$movedBy,
		string $preparedName,
		bool $generateUniqueName,
		?AuditTransaction $auditTransaction = null,
	)
	{
		$originalName = $this->name;
		$needToRename = $preparedName !== $originalName;

		if ($needToRename && !$this->updateName($this->generateUniqueTmpName()))
		{
			return null;
		}

		$object = $this->moveInSameStorage($folder, $movedBy, $auditTransaction);
		if ($object === null)
		{
			if ($needToRename)
			{
				$this->restoreNameAfterFailedMove($originalName);
			}

			return null;
		}

		if ($needToRename && !$this->renameAfterMove($originalName, $folder, $generateUniqueName))
		{
			return null;
		}

		return $object;
	}

	/**
	 * Picks the final name in the folder the object already belongs to.
	 */
	private function renameAfterMove(string $desiredName, Folder $folder, bool $generateUniqueName): bool
	{
		$nameService = new ObjectNameService($desiredName, $folder->getRealObject()->getId(), $this->getType());
		$nameService->excludeId($this->getId());
		if ($generateUniqueName)
		{
			$nameService->requireUniqueName();
		}

		$result = $nameService->prepareName();
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return false;
		}

		return $this->updateName($result->getName());
	}

	private function restoreNameAfterFailedMove(string $originalName): void
	{
		// update() resets the error collection, so the errors of the failed move have to outlive the rollback
		$errors = $this->getErrors();
		$this->updateName($originalName);

		$this->errorCollection->clear();
		$this->errorCollection->add($errors);
	}

	/**
	 * Writes the name and keeps the model in sync: an update result carries no fields back, and the label
	 * caches the name it was built from.
	 */
	private function updateName(string $name): bool
	{
		if (!$this->update(['NAME' => $name]))
		{
			return false;
		}
		$this->name = $name;
		$this->label = null;

		return true;
	}

	/**
	 * A move recalculates the rights of the object, so an editor who has lost the right must not go on writing
	 * (Bitrix24 task 794061).
	 */
	protected function scheduleSessionTerminationAfterMove(int $movedBy): void
	{
		ServiceLocator::getInstance()
			->get(RightsRevokeSessionTerminator::class)
			->scheduleFor($this->getRealObject() ?? $this, $movedBy)
		;
	}

	/**
	 * Writes the object to the trash can in one transaction with the run of its deletion taken under the lock of its
	 * row: a restore and another deletion of the object wait for the commit, and the run is kept with the object, so
	 * their run is later whatever the clock of the database says (Bitrix24 task 798630). A deletion run in no
	 * transaction gets one for the write of the object, and what the write leaves to the confirmed commit (the
	 * notification of the author of a shared file among them) runs after the commit of it. A link needs no run: its
	 * original lives on.
	 *
	 * @param \Closure $write `fn(): bool`, the write of the object to the trash can
	 * @param int|null $deletionRun set to the run of the deletion, null for a link
	 */
	protected function writeToTrashInOrder(\Closure $write, ?int &$deletionRun): bool
	{
		$deletionRun = null;
		if ($this->isLink())
		{
			return (bool)$write();
		}

		$terminator = ServiceLocator::getInstance()->get(TrashSessionTerminator::class);
		$connection = Application::getConnection();
		if ((new AuditTransaction($connection))->hasOpenDatabaseTransaction())
		{
			$deletionRun = $terminator->takeDeletionRunOf($this);

			return (bool)$write();
		}

		$boundary = new AuditCommitBoundary($connection);
		$connection->startTransaction();
		try
		{
			$success = (bool)AuditTransaction::runWithExternalCommitOwner(
				$boundary,
				function () use ($terminator, $write, &$deletionRun): bool {
					$deletionRun = $terminator->takeDeletionRunOf($this);

					return (bool)$write();
				},
			);
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
		$connection->commitTransaction();
		$boundary->confirmCommitted();

		return $success;
	}

	/**
	 * The trash can keeps the rights of the owner and the editors, so a check of the rights finds none of their
	 * sessions: the deletion itself ends them (Bitrix24 task 798338). The call waits for the commit of the
	 * transaction the deletion runs in, so that a rolled back deletion ends nothing. A link is left alone: its
	 * original lives on.
	 *
	 * @param int $deletionRun the run of the deletion taken with the write of the object, see
	 *     self::writeToTrashInOrder()
	 */
	protected function scheduleSessionTerminationAfterTrash(
		int $deletedBy,
		?AuditTransaction $auditTransaction,
		int $deletionRun,
	): void
	{
		if ($this->isLink())
		{
			return;
		}

		$terminator = ServiceLocator::getInstance()->get(TrashSessionTerminator::class);
		$schedule = function () use ($terminator, $deletedBy, $deletionRun): void {
			$terminator->scheduleFor($this, $deletedBy, $deletionRun);
		};
		if ($auditTransaction !== null)
		{
			$auditTransaction->addAfterCommit($schedule);
		}
		else
		{
			$schedule();
		}
	}

	/**
	 * @param Folder $folder
	 * @param  int   $movedBy
	 * @return $this|null
	 * @throws \Bitrix\Main\ArgumentException
	 */
	protected function moveInSameStorage(
		Folder $folder,
		$movedBy,
		?AuditTransaction $auditTransaction = null,
	)
	{
		$driver = Driver::getInstance();
		$subscriberManager = $driver->getSubscriberManager();

		$subscribersBeforeMove = $subscriberManager->collectSubscribersSmart($this);
		$rightsCodesBeforeMove = $driver->getRightsManager()->captureCodesBeforeMove($this);

		$realFolderId = $folder->getRealObject()->getId();
		/** @var ObjectTable $tableClassName */
		$tableClassName = $this->getTableClassName();

		$moveResult = $tableClassName::move(
			$this->id,
			$realFolderId,
			$this->getRealObject()->getUploadCleanupMarkerPresenceHint(),
		);
		if(!$moveResult->isSuccess())
		{
			foreach($moveResult->getErrors() as $error)
			{
				if($error->getCode() === self::ERROR_NON_UNIQUE_NAME)
				{
					$this->errorCollection[] = new Error(
						Loc::getMessage('DISK_OBJECT_MODEL_ERROR_NON_UNIQUE_NAME'),
						self::ERROR_NON_UNIQUE_NAME
					);

					continue;
				}

				$this->errorCollection[] = new Error($error->getMessage());
			}

			return null;
		}
		$this->setAttributesFromResult($moveResult);

		$driver->getRightsManager()->setAfterMove($this, $rightsCodesBeforeMove, $auditTransaction);

		$subscribersAfterMove = $subscriberManager->collectSubscribersSmart($this);
		ObjectTable::updateSyncTime($this->id, new DateTime());
		// the move may end the cover of a link to a folder inside by a link to a folder above (task 795758)
		$storagesOfLinksInside = ($this instanceof Folder && !$this->isLink())
			? (new FolderLinkCoverage())->touchLinksToSubtreeOf((int)$this->id)
			: [];
		$afterCommit = function () use (
			$driver,
			$subscriberManager,
			$subscribersBeforeMove,
			$subscribersAfterMove,
			$movedBy,
			$storagesOfLinksInside,
		): void {
			$this->scheduleSessionTerminationAfterMove((int)$movedBy);
			$driver->getDeletedLogManager()->markAfterMove(
				$this,
				array_unique(array_diff($subscribersBeforeMove, $subscribersAfterMove)),
				$movedBy,
			);
			if($this instanceof Folder)
			{
				$driver->cleanCacheTreeBitrixDisk(array_unique(array_merge(
					array_keys($subscribersAfterMove),
					$storagesOfLinksInside,
				)));
			}
			$driver->sendChangeStatus($subscribersAfterMove);
			$driver->sendChangeStatus($subscriberManager->collectSubscribersFromSubtree($this));
		};
		if ($auditTransaction !== null)
		{
			$auditTransaction->addAfterCommit($afterCommit);
		}
		else
		{
			$afterCommit();
		}

		return $this;
	}

	/**
	 * Simple logic: create copy in another storage and move in trash can.
	 * Move counts as done only after the source is in the trash can: a step which failed on the way
	 * answers with a refusal, and the audit transaction of the move takes the copy back.
	 * @param Folder $targetFolder
	 * @param int    $movedBy
	 * @param AuditTransaction $auditTransaction Transaction of the move.
	 * @param BaseObject|null $newObject Receives the copy once it exists, so that the caller can name it
	 * when the transaction fails to take it back.
	 * @return null|BaseObject
	 */
	protected function moveInAnotherStorage(
		Folder $targetFolder,
		$movedBy,
		AuditTransaction $auditTransaction,
		?BaseObject &$newObject = null,
	)
	{
		$newObject = $this->copyForMove($targetFolder, $movedBy, $auditTransaction);
		if(!$newObject)
		{
			return null;
		}

		if (!$newObject->update([
			'UPDATE_TIME'  => $this->getUpdateTime(),
			'CREATE_TIME'  => $this->getCreateTime(),
		]))
		{
			$this->errorCollection->add($newObject->getErrors());

			return null;
		}

		if (!$this->transferSpecificRights($newObject, $auditTransaction))
		{
			return null;
		}

		if (!$this->markDeletedInsideAuditTransaction($movedBy, $auditTransaction))
		{
			return null;
		}

		return $newObject;
	}

	protected function markDeletedInsideAuditTransaction(
		$movedBy,
		AuditTransaction $auditTransaction,
	): bool
	{
		return $this->markDeleted($movedBy);
	}

	/**
	 * Carries the own rights of the source over to the copy the move has created.
	 * A refusal and a throw mean the same thing here: the copy has rights it should not have, so both
	 * name the failure and let the caller roll the copy back. The text of a throw reaches the log alone:
	 * errors of the model travel to the client.
	 * @param BaseObject $newObject Copy created by the move.
	 * @param AuditTransaction $auditTransaction Transaction of the move.
	 * @return bool
	 */
	protected function transferSpecificRights(BaseObject $newObject, AuditTransaction $auditTransaction)
	{
		$rightsManager = $this->getRightsManager();
		try
		{
			$specificRights = $rightsManager->getSpecificRights($this);
			if($rightsManager->set($newObject, $specificRights, $auditTransaction, isServiceEdit: true))
			{
				return true;
			}

			$this->errorCollection->add($rightsManager->getErrors());
		}
		catch(\Throwable $exception)
		{
			$this->writeRightsTransferFailure($newObject, $exception);
		}

		$this->errorCollection[] = new Error(
			Loc::getMessage('DISK_OBJECT_MODEL_ERROR_MOVE_RIGHTS_TRANSFER_FAILED'),
			self::ERROR_MOVE_RIGHTS_TRANSFER_FAILED,
			array(
				'objectId' => $newObject->getId(),
			)
		);

		return false;
	}

	protected function writeRightsTransferFailure(BaseObject $newObject, \Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);

		(new \Bitrix\Main\Diag\LoggerFactory())
			->createById('disk.move')
			?->warning('Rights transfer of a cross-storage move failed', [
				'objectId' => (int)$this->getId(),
				'copyId' => (int)$newObject->getId(),
				'exception' => $exception,
			])
		;
	}

	/**
	 * Result of the audit transaction of a cross-storage move.
	 * A transaction whose database rollback failed leaves the copy in the target folder. That does not turn
	 * the unfinished move into a success: it is a refusal with an error to write down on the calling side.
	 * A failed compensation runs after the rows of the copy are already rolled back, so it says nothing
	 * about the copy and, like every other failure of the transaction, keeps its exception.
	 * @param AuditTransactionResult $result Result of the move transaction.
	 * @param BaseObject|null $newObject Copy created by the move, if it got that far.
	 * @param Folder $targetFolder Destination folder.
	 * @return BaseObject|null
	 */
	protected function unwrapMoveToAnotherStorageResult(
		AuditTransactionResult $result,
		?BaseObject $newObject,
		Folder $targetFolder,
	): ?BaseObject
	{
		try
		{
			return $this->unwrapAuditCommandResult($result);
		}
		catch (AuditTransactionException $exception)
		{
			if ($result->getStatus() !== AuditTransactionResult::STATUS_ROLLBACK_FAILED || $newObject === null)
			{
				throw $exception;
			}

			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		$this->errorCollection[] = new Error(
			Loc::getMessage('DISK_OBJECT_MODEL_ERROR_MOVE_ROLLBACK_FAILED'),
			self::ERROR_MOVE_ROLLBACK_FAILED,
			[
				'objectId' => $newObject->getId(),
				'folderId' => $targetFolder->getId(),
			]
		);

		return null;
	}

	/**
	 * @return RightsManager
	 */
	protected function getRightsManager()
	{
		return Driver::getInstance()->getRightsManager();
	}

	/**
	 * The copy step of a cross-storage move. A move within one storage rewrites the parent of the
	 * object and touches its content not at all; between storages the same move is done by copying
	 * the content over and taking the source to the trash can. The step is named here so that a
	 * model whose write is judged by more than the copy itself can tell the two apart.
	 *
	 * @param Folder $targetFolder Destination folder.
	 * @param int    $movedBy User id of user, which moves object.
	 * @param AuditTransaction $auditTransaction Transaction of the move the copy is made inside.
	 * @return BaseObject|null
	 */
	protected function copyForMove(Folder $targetFolder, $movedBy, AuditTransaction $auditTransaction)
	{
		return $this->copyToInsideAuditTransaction($targetFolder, $movedBy, false, $auditTransaction, false);
	}

	/**
	 * Builds model from array.
	 * @param array $attributes Model attributes.
	 * @param array &$aliases Aliases.
	 * @internal
	 * @return static
	 */
	public static function buildFromArray(array $attributes, ?array &$aliases = null)
	{
		/** @var BaseObject $className */
		$className = static::getClassNameModel($attributes);
		/** @var BaseObject $model */
		$model = new $className();

		return $model->setAttributes($attributes, $aliases);
	}

	/**
	 * Builds model from \Bitrix\Main\Entity\Result.
	 * @param Result $result Query result.
	 * @return static
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public static function buildFromResult(Result $result)
	{
		$data = $result->getData();
		if($result instanceof AddResult)
		{
			$data['ID'] = $result->getId();
		}
		$className = static::getClassNameModel($data);
		/** @var BaseObject $model */
		$model = new $className();

		return $model->setAttributesFromResult($result);
	}

	protected static function getClassNameModel(array $row)
	{
		if(!isset($row['ID']))
		{
			throw new ArgumentTypeException('Invalid ID');
		}
		if(!isset($row['TYPE']))
		{
			throw new ArgumentTypeException('Invalid TYPE');
		}

		if(empty($row['REAL_OBJECT_ID']) || $row['REAL_OBJECT_ID'] == $row['ID'])
		{
			if($row['TYPE'] == ObjectTable::TYPE_FILE)
			{
				return File::className();
			}

			return Folder::className();
		}
		if($row['TYPE'] == ObjectTable::TYPE_FILE)
		{
			return FileLink::className();
		}

		return FolderLink::className();
	}

	/**
	 * Returns once model by specific filter.
	 * @param array $filter Filter.
	 * @param array $with List of eager loading.
	 * @throws \Bitrix\Main\NotImplementedException
	 * @return static
	 */
	public static function load(array $filter, array $with = [])
	{
		$objectData = static::getList([
			'with' => $with,
			'filter'=> $filter,
			'limit' => 1,
		])->fetch();

		if(empty($objectData))
		{
			return null;
		}
		/** @var BaseObject $className */
		$className = static::getClassNameModel($objectData);

		return $className::buildFromArray($objectData);
	}

	/**
	 * @param string $uniqueCode
	 * @param array $with
	 * @return File|null
	 * @noinspection PhpDocMissingThrowsInspection
	 */
	public static function loadByUniqueCode(string $uniqueCode, array $with = []): ?static
	{
		/** @noinspection PhpUnhandledExceptionInspection */
		return static::load(['=UNIQUE_CODE' => $uniqueCode], $with);
	}

	/**
	 * Marks deleted object. It equals to move in trash can.
	 * @param int $deletedBy Id of user (or SystemUser::SYSTEM_USER_ID).
	 * @return bool
	 */
	abstract public function markDeleted($deletedBy);

	/**
	 * Restores object from trash can.
	 * @param int $restoredBy Id of user (or SystemUser::SYSTEM_USER_ID).
	 * @return bool
	 */
	abstract public function restore($restoredBy);

	/**
	 * Restores object under link and destroy itself.
	 * It's special case. @see \Bitrix\Disk\BaseObject::markDeletedInternal.
	 * There we put file/folder in original trash can and in trash can of user, who delete the object.
	 *
	 * @param int $restoredBy Id of user (or SystemUser::SYSTEM_USER_ID).
	 * @return bool
	 */
	protected function restoreByLinkObject($restoredBy)
	{
		if ($this->deletedType != ObjectTable::DELETED_TYPE_ROOT)
		{
			$this->errorCollection[] = new Error(
				"It's not possible to restore object, which was deleted with TYPE_CHILD",
				self::ERROR_RESTORE_UNDER_LINK_WRONG_TYPE,
			);

			return false;
		}

		$realObject = $this->getRealObject();
		if (!$realObject)
		{
			$this->errorCollection[] = new Error(
				Loc::getMessage('DISK_OBJECT_MODEL_ERROR_RESTORE_LINK_REAL_OBJECT_NOT_FOUND'),
				self::ERROR_RESTORE_LINK_REAL_OBJECT_NOT_FOUND,
			);

			return false;
		}

		// the link stays in the trash can while the object it points at is not restored
		if (!$realObject->restore($restoredBy))
		{
			$this->takeErrorsOfRealObject($realObject);

			return false;
		}

		// the restore of the object takes its links out of the trash can already, this one included
		$this->deleteInternal();
		$this->errorCollection->clear();
		// a folder is restored with the refusals of the files it left in the trash can
		$this->takeErrorsOfRealObject($realObject);

		return true;
	}

	private function takeErrorsOfRealObject(BaseObject $realObject): void
	{
		$this->errorCollection->add($realObject->getErrors());
		$realObject->errorCollection->clear();
	}

	/**
	 * Makes an object trashed along with its parent a root of its own in the trash can. The object is
	 * in the trash can already, so none of the effects of a deletion repeat.
	 */
	protected function keepInTrashCanAsRoot(): bool
	{
		$this->errorCollection->clear();

		$nameService = new ObjectNameService(
			Ui\Text::appendTrashCanSuffix($this->getNameWithoutTrashCanSuffix()),
			$this->getParentId(),
			$this->getType(),
		);
		$nameService->requireUniqueName();
		$nameService->excludeId($this->getId());

		$result = $nameService->prepareName();
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return false;
		}

		return $this->update([
			'NAME' => $result->getName(),
			'DELETED_TYPE' => ObjectTable::DELETED_TYPE_ROOT,
		]);
	}

	/**
	 * @param int $deletedBy
	 * @param int $deletedType
	 * @throws \Bitrix\Main\ArgumentException
	 * @return bool
	 */
	protected function markDeletedInternal(
		$deletedBy,
		$deletedType = ObjectTable::DELETED_TYPE_ROOT,
		?AuditTransaction $auditTransaction = null,
	)
	{
		if ($this->deletedType == $deletedType)
		{
			return true;
		}

		$this->errorCollection->clear();

		$subscriberManager = Driver::getInstance()->getSubscriberManager();
		foreach($subscriberManager->getSharingsByObject($this) as $sharing)
		{
			$sharing->delete($deletedBy);
		}

		//with status unreplied, declined (not approved)
		SharingTable::deleteByFilter([
			'REAL_OBJECT_ID' => $this->id,
		]);

		if ($deletedType == ObjectTable::DELETED_TYPE_CHILD)
		{
			$nameAfterDelete = $this->getNameWithoutTrashCanSuffix();
		}
		elseif ($deletedType == ObjectTable::DELETED_TYPE_ROOT)
		{
			//we want to delete object as root. It means it has to have unique name. In this way we clean the name,
			//and after we make it unique.
			$nameAfterDelete = Ui\Text::appendTrashCanSuffix($this->getNameWithoutTrashCanSuffix());
		}
		else
		{
			$nameAfterDelete = $this->getNameWithoutTrashCanSuffix();
		}

		$nameService = new ObjectNameService($nameAfterDelete, $this->getParentId(), $this->getType());
		$nameService->requireUniqueName();
		$nameService->excludeId($this->getId());

		$result = $nameService->prepareName();
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return false;
		}

		$nameAfterDelete = $result->getName();

		$data = [
			'CODE' => null,
			'NAME' => $nameAfterDelete,
			'DELETED_TYPE' => $deletedType,
			// trashing changes the object for a sync client the way restoreInternal() does, so it moves
			// the sync mark too; written here because the ORM hook raises it only along with UPDATE_TIME
			'SYNC_UPDATE_TIME' => new DateTime(),
		];

		$alreadyDeleted = $this->isDeleted();
		if (!$alreadyDeleted)
		{
			$data['DELETE_TIME'] = new DateTime();
			$data['DELETED_BY'] = $deletedBy;
		}

		$mutation = function () use ($data, $deletedBy, $deletedType): bool {
			$status = $this->update($data);
			if (!$status)
			{
				return false;
			}

			$this->publishToJournal(
				ChangeType::Trashed,
				$deletedBy,
				['name', 'places'],
				isCascadeRoot: (int)$deletedType === ObjectTable::DELETED_TYPE_ROOT && !$this->journalCascadeChild,
			);

			$auditResult = (new AuditObjectEventProducer())->publishMarkedDeleted($this, (int)$deletedBy, (int)$deletedType);
			if (!$this->applyAuditResult($auditResult))
			{
				return false;
			}

			if ($deletedType == ObjectTable::DELETED_TYPE_ROOT)
			{
				$this->createLinkInTrashcan($deletedBy);
			}

			return true;
		};
		if ($auditTransaction !== null)
		{
			$status = $auditTransaction
				->join(
					static fn() => $mutation()
						? AuditTransactionOutcome::success(true)
						: AuditTransactionOutcome::failure(false),
				)
				->getValue()
			;
		}
		else
		{
			$status = $this->runAuditCoveredMutation($mutation);
		}

		if ($status)
		{
			$afterCommit = function () use ($deletedBy, $deletedType): void {
				$driver = Driver::getInstance();
				$driver->getDeletionNotifyManager()->put($this, $deletedBy);
				$driver->getIndexManager()->dropIndexByModuleSearch($this);

				$event = new Event(
					Driver::INTERNAL_MODULE_ID,
					'onAfterMarkDeletedObject',
					[$this, $deletedBy, $deletedType],
				);
				$event->send();
			};

			if ($auditTransaction !== null)
			{
				$auditTransaction->addAfterCommit($afterCommit);
			}
			else
			{
				$afterCommit();
			}
		}

		return $status;
	}

	private function createLinkInTrashcan($deletedBy)
	{
		$userStorage = Driver::getInstance()->getStorageByUserId($deletedBy);
		if (!$userStorage || $userStorage->getId() == $this->getStorageId())
		{
			return;
		}

		if ($this instanceof File)
		{
			$userStorage->addFileLink(
				$this,
				[
					'CREATED_BY' => $deletedBy,
					'DELETED_BY' => $deletedBy,
					'DELETED_TYPE' => ObjectTable::DELETED_TYPE_ROOT,
					'DELETE_TIME' => new DateTime(),
				],
			);
		}
		elseif ($this instanceof Folder)
		{
			$userStorage->addFolderLink(
				$this,
				[
					'CREATED_BY' => $deletedBy,
					'DELETED_BY' => $deletedBy,
					'DELETED_TYPE' => ObjectTable::DELETED_TYPE_ROOT,
					'DELETE_TIME' => new DateTime(),
				],
			);
		}
	}

	/**
	 * Restores object from trash can.
	 * @param int $restoredBy Id of user (or SystemUser::SYSTEM_USER_ID).
	 * @return bool
	 * @internal
	 */
	public function restoreInternal($restoredBy)
	{
		$nameService = new ObjectNameService($this->getNameWithoutTrashCanSuffix(), $this->parentId, $this->getType());
		$nameService->requireUniqueName();
		$nameService->excludeId($this->id);

		$result = $nameService->prepareName();
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return false;
		}

		$this->name = $result->getName();
		/** @var ObjectTable $tableClassName */
		$tableClassName = $this->getTableClassName();

		$status = $this->runAuditCoveredMutation(function () use ($tableClassName, $restoredBy): bool {
			$status = $this->update([
				'NAME' => $this->getNameWithoutTrashCanSuffix(),
				'DELETED_TYPE' => $tableClassName::DELETED_TYPE_NONE,
				'UPDATE_TIME' => new DateTime(),
				'UPDATED_BY' => $restoredBy,
			]);
			if (!$status)
			{
				return false;
			}

			// in the transaction of the restore: a file back from the trash never keeps the wait of its drop
			if ($this instanceof File && !$this->isLink() && $this->hasDropPendingSessions !== false)
			{
				DocumentSessionTable::reactivateDropPendingKeepingSave((int)$this->id);
			}

			//we have to delete links which are in trashcan. It's special case. @see \Bitrix\Disk\BaseObject::markDeletedInternal.
			$links = BaseObject::getModelList([
				'filter' => [
					'REAL_OBJECT_ID' => $this->id,
					'!=DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
				],
			]);
			foreach($links as $link)
			{
				if ($link instanceof FileLink)
				{
					$link->delete($restoredBy);
				}
				elseif ($link instanceof FolderLink)
				{
					$link->deleteTree($restoredBy);
				}
			}

			$this->publishToJournal(
				ChangeType::Restored,
				$restoredBy,
				['name', 'places'],
				isCascadeRoot: !$this->journalCascadeChild,
			);

			$auditResult = (new AuditObjectEventProducer())->publishRestored($this, (int)$restoredBy);

			return $this->applyAuditResult($auditResult);
		});

		if($status)
		{
			$event = new Event(Driver::INTERNAL_MODULE_ID, 'onAfterRestoreObject', [$this, $restoredBy]);
			$event->send();
			if ($this instanceof File)
			{
				DeliveryNudgeHandler::onAfterRestoreObject($this);
			}
		}

		return $status;
	}

	protected function runAuditCoveredMutation(callable $callback)
	{
		return AuditTransaction::run($callback);
	}

	protected function applyAuditResult(\Bitrix\Main\Result $result): bool
	{
		if ($result->isSuccess())
		{
			return true;
		}

		$this->errorCollection->add($result->getErrors());

		return false;
	}

	protected function recalculateDeletedTypeAfterRestore($restoredBy)
	{
		$fakeContext = Storage::getFakeSecurityContext();
		$parents = $this->getParents($fakeContext, ['filter' => ['MIXED_SHOW_DELETED' => true]], SORT_ASC);
		$chainFolderIds = [];
		foreach ($parents as $parent)
		{
			if ($parent instanceof Folder && $parent->isDeleted())
			{
				$chainFolderIds[(int)$parent->getId()] = true;
			}
		}

		$newRoots = [];
		foreach ($parents as $parent)
		{
			if(!$parent instanceof Folder || !$parent->isDeleted())
			{
				continue;
			}

			/** @var $parent Folder */
			foreach ($parent->getChildren($fakeContext, ['filter' => ['!==DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE]]) as $childPotentialRoot)
			{
				if($childPotentialRoot->getId() == $this->getId())
				{
					continue;
				}
				$isChainFolder = isset($chainFolderIds[(int)$childPotentialRoot->getId()]);
				if ($isChainFolder)
				{
					// a folder of the chain is restored right below, so its trashing here is not news for the journal
					$childPotentialRoot->journalCascadeChild = true;
				}
				$isNewRoot = !$isChainFolder
					&& (int)$childPotentialRoot->getDeletedType() === ObjectTable::DELETED_TYPE_CHILD
				;
				$isMarked = false;
				if($childPotentialRoot instanceof Folder)
				{
					/** @var $childPotentialRoot Folder */
					$isMarked = $childPotentialRoot->markDeletedNonRecursiveInternal(
						$childPotentialRoot->getDeletedBy(),
					);
				}
				elseif($childPotentialRoot instanceof File)
				{
					$isMarked = $childPotentialRoot->markDeletedInternal($childPotentialRoot->getDeletedBy());
				}
				if ($isNewRoot && $isMarked)
				{
					$newRoots[$childPotentialRoot instanceof Folder ? 'folders' : 'files'][] =
						(int)$childPotentialRoot->getId()
					;
				}
			}
		}

		// the folders of the chain are restored only below, so their agents are still there to be found
		if ($newRoots !== [] && $this->isTrashSessionTerminationPendingFor(array_keys($chainFolderIds)))
		{
			$this->handTrashSessionTerminationOver($newRoots['folders'] ?? [], $newRoots['files'] ?? []);
		}

		foreach ($parents as $parent)
		{
			if (!$parent instanceof Folder || !$parent->isDeleted())
			{
				continue;
			}

			$parent->restoreNonRecursive($restoredBy);
		}
	}

	/**
	 * Whether the termination of sessions of any of the deleted folders a restore is to bring back is not over. Asked
	 * before they are back: an agent seeing its folder restored stops and would leave nothing to find.
	 *
	 * @param int[] $folderIds
	 */
	protected function isTrashSessionTerminationPendingFor(array $folderIds): bool
	{
		$terminator = ServiceLocator::getInstance()->get(TrashSessionTerminator::class);
		foreach ($folderIds as $folderId)
		{
			if ($terminator->isPendingFor((int)$folderId))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A restore brings folders back from the trash, so their termination of sessions stops: the objects it leaves in
	 * the trash as roots of their own go on with it by themselves (Bitrix24 task 798626).
	 *
	 * They go to one agent of a job by their ids, see TrashSessionTerminator::handOverLeftInTrash().
	 *
	 * @param int[] $folderIds
	 * @param int[] $fileIds
	 */
	protected function handTrashSessionTerminationOver(array $folderIds, array $fileIds): void
	{
		ServiceLocator::getInstance()->get(TrashSessionTerminator::class)->handOverLeftInTrash($folderIds, $fileIds);
	}

	/**
	 * Reports a change of this object to the journal of changes read by disk.sync.changes.list.
	 *
	 * The call belongs where the operation already tells search, recents, the realtime channel and the
	 * subscribers about itself: only there are the meaning of the operation and the root of its cascade
	 * both known.
	 *
	 * @param string[]|null $changedFields the fields of the card
	 *        {@see \Bitrix\Disk\Infrastructure\Rest\V3\Dto\Sync\ObjectCardDto} the operation is about,
	 *        not every column its statement touched
	 */
	protected function publishToJournal(
		ChangeType $changeType,
		?int $authorId = null,
		?array $changedFields = null,
		bool $isCascadeRoot = true,
	): void
	{
		$this->getJournalWriter()->publishObjectChange($this, $changeType, $authorId, $changedFields, $isCascadeRoot);
	}

	/**
	 * The audience of the tombstone of this object, taken before the deletion tears down the rights and
	 * the interaction set it is read from.
	 *
	 * @return string[]|null
	 */
	protected function captureTombstoneAudience(): ?array
	{
		return $this->getJournalWriter()->captureTombstoneAudience($this);
	}

	/**
	 * Reports the disappearance of this object from the portal.
	 *
	 * A tombstone tells the client to forget the object, so the call belongs after the deletion has
	 * succeeded and not before it. The audience is the one {@see captureTombstoneAudience()} took while
	 * the object was still whole: read here it would be empty, and a record without a single code is not
	 * published at all.
	 *
	 * @param string[]|null $audienceCodes
	 */
	protected function publishTombstoneToJournal(?int $authorId = null, ?array $audienceCodes = null): void
	{
		$this->getJournalWriter()->publishTombstone($this, TombstoneReason::Deleted, $authorId, $audienceCodes);
	}

	protected function getJournalWriter(): JournalWriter
	{
		return $this->journalWriter ??= new JournalWriter();
	}

	/**
	 * Returns list parents of object.
	 * @param SecurityContext $securityContext Security context.
	 * @param array           $parameters Parameters.
	 * @param int             $orderDepthLevel Order for depth level (default asc).
	 * @return array|Folder[]|File[]|FileLink[]|FolderLink[]
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public function getParents(SecurityContext $securityContext, array $parameters = [], $orderDepthLevel = SORT_ASC)
	{
		if(!isset($parameters['filter']))
		{
			$parameters['filter'] = [];
		}
		if(!isset($parameters['select']))
		{
			$parameters['select'] = ['*'];
		}

		if(!empty($parameters['filter']['MIXED_SHOW_DELETED']))
		{
			unset($parameters['filter']['DELETED_TYPE'], $parameters['filter']['MIXED_SHOW_DELETED']);
		}
		elseif (
			!array_key_exists('DELETED_TYPE', $parameters['filter'])
			&& !array_key_exists('!DELETED_TYPE', $parameters['filter'])
			&& !array_key_exists('!=DELETED_TYPE', $parameters['filter'])
			&& !array_key_exists('!==DELETED_TYPE', $parameters['filter'])
		)
		{
			$parameters['filter']['DELETED_TYPE'] = ObjectTable::DELETED_TYPE_NONE;
		}
		$parameters['select']['DEPTH_LEVEL'] = 'PATH_PARENT.DEPTH_LEVEL';
		$parameters = Driver::getInstance()->getRightsManager()->addRightsCheck($securityContext, $parameters, ['ID', 'CREATED_BY']);

		/** @var ObjectTable $tableClassName */
		$tableClassName = $this->getTableClassName();
		$data = $tableClassName::getAncestors($this->id, static::prepareGetListParameters($parameters))->fetchAll();
		Collection::sortByColumn($data, ['DEPTH_LEVEL' => $orderDepthLevel]);

		$modelData = [];
		foreach($data as $item)
		{
			$modelData[] = BaseObject::buildFromArray($item);
		}
		unset($item);

		return $modelData;
	}

	/**
	 * Returns parent model.
	 * If object does not have parent, then returns null.
	 * @return Folder|null
	 * @throws \Bitrix\Main\NotImplementedException
	 */
	public function getParent()
	{
		if(!$this->parentId)
		{
			return null;
		}

		if($this->isLoadedAttribute('parent') && $this->parent && $this->parentId === $this->parent->getId())
		{
			return $this->parent;
		}
		//todo - BaseObject - knows about Folder ^( Nu i pust'
		$this->parent = Folder::loadById($this->getParentId());
		$this->setAsLoadedAttribute('parent');

		return $this->parent;
	}

	/**
	 * Tells if object is root folder.
	 * @return bool
	 */
	public function isRoot()
	{
		return !$this->parentId && $this instanceof Folder && !$this->isLink();
	}

	/**
	 * Tells if name is not unique in object.
	 * @param string $name Name.
	 * @param int $underObjectId Id of parent object.
	 * @param null $excludeId Id which will be excluded from query.
	 * @param null &$opponentId Opponent object which has same name.
	 * @return bool
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public static function isUniqueName($name, $underObjectId, $excludeId = null, &$opponentId = null): bool
	{
		$nameService = new ObjectNameService($name, $underObjectId);
		if ($excludeId !== null)
		{
			$nameService->excludeId($excludeId);
		}
		$shouldReturnOpponentId = \func_num_args() >= 4;

		$isUnique = $nameService->isUniqueName(
			$excludeId,
			$shouldReturnOpponentId,
		);

		if (($shouldReturnOpponentId === false) || $isUnique->isSuccess())
		{
			return $isUnique->isSuccess();
		}

		$opponentId = $isUnique->getData()['opponentId'] ?? null;

		return false;
	}

	protected function updateLinksAttributes(array $attr)
	{
		/** @var ObjectTable $tableClassName */
		$tableClassName = $this->getTableClassName();
		//todo don't update object with REAL_OBJECT_ID == ID. Exlucde form update. It is not necessary.
		$tableClassName::updateAttributesByFilter($attr, ['REAL_OBJECT_ID' => $this->id]);

		ModelSynchronizer::getInstance()->trigger($this, $attr);
	}

	/**
	 * Returns all sharings where the object is as source (real_object_id).
	 *
	 * @param array{TO_ENTITY: string} $options
	 * @return Sharing[]
	 */
	public function getSharingsAsReal(array $options = [])
	{
		$filter = [
			'REAL_OBJECT_ID' => $this->id,
			'REAL_STORAGE_ID' => $this->storageId,
			'!=STATUS' => SharingTable::STATUS_IS_DECLINED,
		];
		if (isset($options['TO_ENTITY']))
		{
			$filter['=TO_ENTITY'] = $options['TO_ENTITY'];
		}

		$sharings = Sharing::getModelList([
			'with' => ['LINK_OBJECT'],
			'filter' => $filter,
		]);
		foreach($sharings as $sharing)
		{
			$sharing->setAttributes(['REAL_OBJECT' => $this]);
		}

		return $sharings;
	}

	/**
	 * Returns all sharing where the object is as link (link_object_id).
	 * @return Sharing[]
	 * @throws \Bitrix\Main\NotImplementedException
	 */
	public function getSharingsAsLink()
	{
		/** @var Sharing[] $sharings */
		$sharings = Sharing::getModelList([
			'filter' => [
				'LINK_OBJECT_ID' => $this->id,
				'LINK_STORAGE_ID' => $this->storageId,
			],
		]);
		foreach($sharings as $sharing)
		{
			$sharing->setAttributes(['LINK_OBJECT' => $this]);
		}
		unset($sharing);

		return $sharings;
	}

	/**
	 * Returns list users who have sharing on this object.
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function getMembersOfSharing()
	{
		$realObject = $this->getRealObject();
		if(!$realObject)
		{
			return [];
		}

		$sharings = $realObject->getSharingsAsReal();
		$members = [];
		$membersToSharing = [];
		foreach($sharings as $sharing)
		{
			if($sharing->isToDepartmentChild())
			{
				continue;
			}
			[$type, $id] = Sharing::parseEntityValue($sharing->getToEntity());
			$members[$type][] = $id;
			$membersToSharing[$type . '|' . $id] = $sharing;
		}
		unset($sharing);

		$enabledSocialnetwork = Loader::includeModule('socialnetwork');

		$entityList = [];
		foreach(SharingTable::getListOfTypeValues() as $type)
		{
			if(empty($members[$type]))
			{
				continue;
			}
			if($type == SharingTable::TYPE_TO_USER)
			{
				// UF_DEPARTMENT is the condition by which User::buildFromArray() resolves the model
				// flags from the row; the values read are EXTERNAL_AUTH_ID and UF_USER_CRM_ENTITY
				$select = array(
					'ID', 'PERSONAL_PHOTO', 'NAME', 'LOGIN', 'LAST_NAME', 'SECOND_NAME',
					'UF_DEPARTMENT', 'EXTERNAL_AUTH_ID',
				);
				if (ModuleManager::isModuleInstalled('crm'))
				{
					$select[] = 'UF_USER_CRM_ENTITY';
				}

				$query = UserTable::getList(array(
					'select' => $select,
					'filter' => array('ID' => array_values($members[$type])),
				));
				while($userRow = $query->fetch())
				{
					/** @var User $userModel */
					$userModel = User::buildFromRow($userRow);
					/** @var Sharing $sharing */
					$sharing = $membersToSharing[$type . '|' . $userRow['ID']];
					$entityList[] = [
						'sharingId' => $sharing->getId(),
						'entityId' => Sharing::CODE_USER . $userRow['ID'],
						'name' => $userModel->getFormattedName(),
						'right' => $sharing->getTaskName(),
						'avatar' => $userModel->getAvatarSrc(),
						'ownAvatar' => $userModel->getOwnAvatarSrc(),
						'url' => $userModel->getDetailUrl(),
						'type' => 'users',
						'memberType' => SharingMemberType::forUser($userModel)?->value,
					];
				}
			}
			elseif($type == SharingTable::TYPE_TO_GROUP && $enabledSocialnetwork)
			{
				$query = \CSocNetGroup::getList([], ['ID' => array_values($members[$type])], false, false, [
					'ID',
					'IMAGE_ID',
					'NAME',
				]);
				while($query && $groupRow = $query->fetch())
				{
					/** @var Sharing $sharing */
					$sharing = $membersToSharing[$type . '|' . $groupRow['ID']];
					$entityList[] = [
						'sharingId' => $sharing->getId(),
						'entityId' => Sharing::CODE_SOCNET_GROUP . $groupRow['ID'],
						'name' => Emoji::decode($groupRow['NAME']),
						'right' => $sharing->getTaskName(),
						'avatar' => Avatar::getGroup($groupRow['IMAGE_ID']),
						'ownAvatar' => Avatar::getSrc($groupRow['IMAGE_ID']) ?: null,
						'type' => 'groups',
						'memberType' => SharingMemberType::Group->value,
					];
				}
			}
			elseif($type == SharingTable::TYPE_TO_DEPARTMENT && $enabledSocialnetwork)
			{
				// intranet structure
				$structure = \CSocNetLogDestination::getStucture();
				foreach(array_values($members[$type]) as $departmentId)
				{
					if(empty($structure['department']['DR' . $departmentId]))
					{
						continue;
					}
					/** @var Sharing $sharing */
					$sharing = $membersToSharing[$type . '|' . $departmentId];
					$entityList[] = [
						'sharingId' => $sharing->getId(),
						'entityId' => Sharing::CODE_DEPARTMENT . $departmentId,
						'name' => $structure['department']['DR' . $departmentId]['name'],
						'right' => $sharing->getTaskName(),
						'avatar' => Avatar::getDefaultGroup(),
						'ownAvatar' => null,
						'type' => 'department',
						'memberType' => SharingMemberType::Department->value,
					];
				}
				unset($departmentId);
			}
			elseif($type == SharingTable::TYPE_TO_CHAT)
			{
				$chatNames = $this->getChatNames(array_values($members[$type]));
				foreach ($chatNames as $chat)
				{
					/** @var Sharing $sharing */
					$sharing = $membersToSharing[$type . '|' . $chat['id']];
					$entityList[] = [
						'sharingId' => $sharing->getId(),
						'entityId' => $sharing->getToEntity(),
						'name' => $chat['title'],
						'right' => $sharing->getTaskName(),
						'avatar' => Avatar::getDefaultGroup(),
						'ownAvatar' => null,
						'type' => 'chat',
						'memberType' => null,
					];
				}
			}
		}

		return $entityList;
	}

	private function getChatNames(array $ids): array
	{
		if (!Loader::includeModule('im'))
		{
			return [];
		}

		$result = [];
		$chats = ChatTable::getList([
			'select' => ['ID', 'TITLE'],
			'filter' => ['=ID' => $ids],
		]);

		foreach ($chats as $chat)
		{
			$result[$chat['ID']] = [
				'id' => $chat['ID'],
				'title' => $chat['TITLE'],
			];
		}

		return $result;
	}

	/**
	 * Returns object ttl model.
	 *
	 * @return ObjectTtl
	 */
	public function getTtl()
	{
		if($this->isLoadedAttribute('ttl'))
		{
			return $this->ttl;
		}
		$this->ttl = ObjectTtl::load(['OBJECT_ID' => $this->id]);
		$this->setAsLoadedAttribute('ttl');

		return $this->ttl;
	}

	/**
	 * Creates ttl object.
	 *
	 * @param int $ttl Seconds to live.
	 * @return ObjectTtl
	 */
	public function setTtl($ttl)
	{
		$ttl = (int)$ttl;
		$deathTime = DateTime::createFromTimestamp(time() + $ttl);

		$objectTtl = ObjectTtl::loadByObjectId($this->id);
		if ($objectTtl)
		{
			if($objectTtl->getDeathTime()->getTimestamp() > $deathTime->getTimestamp())
			{
				$objectTtl->changeDeathTime($deathTime);

				return $objectTtl;
			}
			else
			{
				return $objectTtl;
			}
		}

		return ObjectTtl::add(
			[
				'OBJECT_ID' => $this->id,
				'DEATH_TIME' => $deathTime,
			],
			$this->errorCollection,
		);
	}

	public function makeObjectEvent(string $category, array $data = []): ObjectEvent
	{
		return new ObjectEvent($this, $category, $data);
	}

	public function getObjectOptions(): array
	{
		if (is_null($this->objectOptions))
		{
			$items = ObjectOptionsTable::getList([
				'select' => ['NAME', 'VALUE'],
				'filter' => ['=OBJECT_ID' => $this->getId()],
			]);

			$this->objectOptions = self::buildObjectOptions($items->fetchAll());
		}

		return $this->objectOptions;
	}

	/**
	 * Reads the options of the given models by one query per chunk of ids, so that getObjectOptions() of a page
	 * of objects sends no query per object. Every model given is filled, the ones of the same id alike; a model
	 * which has read its options is left alone. The models are filled after all the chunks are read.
	 *
	 * The options of a link are asked through its original, so the originals of the links given are filled too:
	 * the ones not loaded yet are read by one query and handed over to their links.
	 *
	 * @param BaseObject[] $objects
	 * @return void
	 */
	public static function preloadObjectOptions(array $objects): void
	{
		$models = [];
		$linksByOriginalId = [];
		foreach ($objects as $object)
		{
			if (!$object instanceof self)
			{
				continue;
			}

			$models[] = $object;
			if (!$object->isLink() || (int)$object->realObjectId <= 0)
			{
				continue;
			}

			$isResolved = $object->isLoadedAttribute('realObject')
				&& $object->realObject
				&& (int)$object->realObjectId === (int)$object->realObject->getId()
			;
			if ($isResolved)
			{
				$models[] = $object->realObject;
			}
			else
			{
				$linksByOriginalId[(int)$object->realObjectId][] = $object;
			}
		}

		foreach (self::loadBatchById(array_keys($linksByOriginalId)) as $original)
		{
			foreach ($linksByOriginalId[(int)$original->getId()] as $link)
			{
				$link->primeRealObject($original);
			}

			$models[] = $original;
		}

		$objectsById = [];
		foreach ($models as $object)
		{
			if ($object->objectOptions === null && (int)$object->getId() > 0)
			{
				$objectsById[(int)$object->getId()][] = $object;
			}
		}

		$itemsById = [];
		foreach (array_chunk(array_keys($objectsById), self::OBJECT_OPTIONS_PRELOAD_CHUNK) as $ids)
		{
			$items = ObjectOptionsTable::getList([
				'select' => ['OBJECT_ID', 'NAME', 'VALUE'],
				'filter' => ['@OBJECT_ID' => $ids],
			]);
			while ($item = $items->fetch())
			{
				$itemsById[(int)$item['OBJECT_ID']][] = $item;
			}
		}

		foreach ($objectsById as $id => $sameObjects)
		{
			foreach ($sameObjects as $object)
			{
				$object->objectOptions = self::buildObjectOptions($itemsById[$id] ?? []);
			}
		}
	}

	/**
	 * @param array[] $items Rows of the options of one object.
	 * @return array
	 */
	private static function buildObjectOptions(array $items): array
	{
		$options = [
			ObjectOptionsTable::NAME_ALLOW_DOWNLOAD_ON_READ => true,
			ObjectOptionsTable::NAME_ALLOW_MANAGE_PUBLIC_ACCESS_ON_READ => false,
			ObjectOptionsTable::NAME_EXTERNAL_LINK_SCENARIO => null,
		];

		foreach ($items as $item)
		{
			if (array_key_exists($item['NAME'], $options) && $item['VALUE'])
			{
				$options[$item['NAME']] = json_decode($item['VALUE']);
			}
		}

		return $options;
	}

	public function isAllowManagePublicAccessOnRead(): bool
	{
		return (bool)$this->getObjectOptions()[ObjectOptionsTable::NAME_ALLOW_MANAGE_PUBLIC_ACCESS_ON_READ];
	}

	public function canManageExternalLink(SecurityContext $securityContext): bool
	{
		if (!$this->canRead($securityContext))
		{
			return false;
		}

		return $this->canUpdate($securityContext) || $this->isAllowManagePublicAccessOnRead();
	}

	public function setObjectOption($name, $value): self
	{
		$options = [
			ObjectOptionsTable::NAME_ALLOW_DOWNLOAD_ON_READ,
			ObjectOptionsTable::NAME_ALLOW_MANAGE_PUBLIC_ACCESS_ON_READ,
			ObjectOptionsTable::NAME_EXTERNAL_LINK_SCENARIO,
		];
		if (!in_array($name, $options))
		{
			throw new \Bitrix\Main\ArgumentException("Option is not allowed", "name");
		}

		$items = ObjectOptionsTable::getList([
			'filter' => [
				'=OBJECT_ID' => $this->getId(),
				'=NAME' => $name,
			],
		]);
		$item = $items->fetchObject();
		if (!$item)
		{
			$item = new \Bitrix\Disk\Internals\EO_ObjectOptions();
			$item->setObjectId($this->getId());
			$item->setName($name);
		}
		$item->setValue(json_encode($value));
		$item->save();
		$this->objectOptions = null;

		return $this;
	}

	/**
	 * Returns the list of pair for mapping.
	 * Key is field in DataManager, value is object property.
	 * @return array
	 */
	public static function getMapAttributes()
	{
		return [
			'ID' => 'id',
			'NAME' => 'name',
			'CODE' => 'code',
			'XML_ID' => 'xmlId',
			'STORAGE_ID' => 'storageId',
			'STORAGE' => 'storage',
			'TYPE' => 'type',
			'REAL_OBJECT_ID' => 'realObjectId',
			'REAL_OBJECT' => 'realObject',
			'PARENT_ID' => 'parentId',
			'PARENT' => 'parent',
			'LOCK' => 'lock',
			'TTL' => 'ttl',
			'CONTENT_PROVIDER' => 'contentProvider',
			'DELETED_TYPE' => 'deletedType',
			'TYPE_FILE' => null,
			'GLOBAL_CONTENT_VERSION' => null,
			'FILE_ID' => null,
			'SIZE' => null,
			'EXTERNAL_HASH' => null,
			'ETAG' => null,
			'CREATE_TIME' => 'createTime',
			'UPDATE_TIME' => 'updateTime',
			'SYNC_UPDATE_TIME' => 'syncUpdateTime',
			'DELETE_TIME' => 'deleteTime',
			'CREATED_BY' => 'createdBy',
			'CREATE_USER' => 'createUser',
			'UPDATED_BY' => 'updatedBy',
			'UPDATE_USER' => 'updateUser',
			'DELETED_BY' => 'deletedBy',
			'DELETE_USER' => 'deleteUser',
			'HAS_SUBFOLDERS' => null,
			'UNIQUE_CODE' => 'uniqueCode',
			'HAS_UPLOAD_CLEANUP_MARKER' => 'hasUploadCleanupMarker',
		];
	}

	/**
	 * Returns the list attributes which is connected with another models.
	 * @return array
	 */
	public static function getMapReferenceAttributes()
	{
		$userClassName = User::className();
		$fields = User::getFieldsForSelect();

		return [
			'CREATE_USER' => [
				'class' => $userClassName,
				'select' => $fields,
			],
			'UPDATE_USER' => [
				'class' => $userClassName,
				'select' => $fields,
			],
			'DELETE_USER' => [
				'class' => $userClassName,
				'select' => $fields,
			],
			'REAL_OBJECT' => BaseObject::className(),
			'STORAGE' => Storage::className(),
			'LOCK' => ObjectLock::className(),
			'TTL' => ObjectTtl::className(),
		];
	}

	public function supportsUnifiedLink(): bool
	{
		$realObject = $this->getRealObject();

		if ($realObject === null)
		{
			return false;
		}

		$unifiedLinkSupportService = ServiceLocator::getInstance()->get(UnifiedLinkSupportService::class);

		return $unifiedLinkSupportService->supports($realObject);
	}

	/**
	 * Specify data which should be serialized to JSON
	 * @link http://php.net/manual/en/jsonserializable.jsonserialize.php
	 * @return mixed data which can be serialized by <b>json_encode</b>,
	 * which is a value of any type other than a resource.
	 * @since 5.4.0
	 */
	public function jsonSerialize(): array
	{
		return [
			'id' => (int)$this->getId(),
			'name' => $this->getName(),
			'createTime' => $this->getCreateTime(),
			'updateTime' => $this->getUpdateTime(),
			'deleteTime' => $this->getDeleteTime(),
			'code' => $this->getCode(),
			'xmlId' => $this->getXmlId(),
			'storageId' => (int)$this->getStorageId(),
			'realObjectId' => (int)$this->getRealObjectId(),
			'parentId' => (int)$this->getParentId(),
			'deletedType' => (int)$this->getDeletedType(),
			'createdBy' => $this->getCreatedBy(),
			'updatedBy' => $this->getUpdatedBy(),
			'deletedBy' => $this->getDeletedBy(),
			'uniqueCode' => $this->getUniqueCode(),
		];
	}
}
