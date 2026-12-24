<?php

namespace Bitrix\Disk\Document\Models;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\OnlyOffice\Bitrix24Scenario;
use Bitrix\Disk\Document\Vibeoffice\SessionRegistry;
use Bitrix\Disk\File;
use Bitrix\Disk\Infrastructure\Agent\ExternalLinkExpirySessionTerminationAgent;
use Bitrix\Disk\Infrastructure\Agent\RestoredSessionCheckAgent;
use Bitrix\Disk\Internal\Service\Restrictions\EditingRestrictionResolver;
use Bitrix\Disk\Internal\Service\Restrictions\FormatEditingRestriction;
use Bitrix\Disk\Internal\Service\UploadCleanup\MarkerService;
use Bitrix\Disk\Internals\Entity\Model;
use Bitrix\Disk\Internals\Error\Error as DiskError;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Disk\ObjectLock;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\User;
use Bitrix\Disk\Version;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\Type\DateTime;

/**
 * @method File|null getObject()
 * @method Version|null getVersion()
 * @method DocumentInfo|null getInfo()
 * @method \Bitrix\Disk\EmptyUser|\Bitrix\Disk\SystemUser|User getUser()
 * @method \Bitrix\Disk\EmptyUser|\Bitrix\Disk\SystemUser|User getOwner()
 */
final class DocumentSession extends Model
{
	public const TYPE_VIEW = DocumentSessionTable::TYPE_VIEW;
	public const TYPE_EDIT = DocumentSessionTable::TYPE_EDIT;

	public const STATUS_ACTIVE = DocumentSessionTable::STATUS_ACTIVE;
	public const STATUS_NON_ACTIVE = DocumentSessionTable::STATUS_NON_ACTIVE;
	public const STATUS_BROKEN = DocumentSessionTable::STATUS_BROKEN;
	public const STATUS_TERMINATED = DocumentSessionTable::STATUS_TERMINATED;
	public const STATUS_DROP_PENDING = DocumentSessionTable::STATUS_DROP_PENDING;
	public const STATUS_DROP_PENDING_KEEPS_SAVE = DocumentSessionTable::STATUS_DROP_PENDING_KEEPS_SAVE;

	public const REF_USER = 'user';
	public const REF_OWNER = 'owner';
	public const REF_OBJECT = 'object';
	public const REF_VERSION = 'version';
	public const REF_INFO = 'info';

	/** @var int */
	protected $id;
	/** @var int */
	protected $objectId;
	/** @var int */
	protected $versionId;
	/** @var int */
	protected $userId;
	/** @var int */
	protected $ownerId;
	/** @var bool */
	protected $isExclusive;
	/** @var string */
	protected $externalHash;
	/** @var DateTime */
	protected $createTime;
	/** @var int */
	protected $type;
	/** @var int */
	protected $status;
	/** @var int|null */
	protected $externalLinkId;
	/** @var string */
	protected $context;
	/** @var string|null */
	protected $service;
	/** @var DateTime|null */
	protected $dropAttemptTime;
	/** @var string|null */
	protected $guestsToKick;
	/** @var array<int, Error|null> */
	private array $editingRefusals = [];

	/**
	 * Gets the fully qualified name of table class which belongs to current model.
	 * @return string
	 */
	public static function getTableClassName()
	{
		return DocumentSessionTable::class;
	}

	/**
	 * The hash is shared by every participant of a document, so a caller that names its session by id
	 * gets exactly that row, not an arbitrary one on the same hash. Without a usable id the filter is kept.
	 */
	public static function narrowFilterToRequestedId(array $filter, mixed $documentSessionId): array
	{
		if (is_scalar($documentSessionId) && (int)$documentSessionId > 0)
		{
			$filter['=ID'] = (int)$documentSessionId;
		}

		return $filter;
	}

	public static function add(
		array $data,
		ErrorCollection $errorCollection,
		?bool $hasUploadCleanupMarker = null,
	)
	{
		if (!array_key_exists('EXTERNAL_LINK_ID', $data))
		{
			$data['EXTERNAL_LINK_ID'] = self::extractExternalLinkId($data['CONTEXT'] ?? null);
		}

		$objectId = (int)($data['OBJECT_ID'] ?? 0);
		$markerService = new MarkerService();
		if (
			$objectId > 0
			&& !$markerService->revokeBeforeUse($objectId, $hasUploadCleanupMarker)
		)
		{
			$errorCollection->addOne(new DiskError(MarkerService::ERROR_FILE_IS_BEING_REMOVED));

			return null;
		}

		if (($data['SERVICE'] ?? null) !== DocumentService::Vibeoffice->value)
		{
			self::trackFirstEditForLimitedEdit($data);
		}

		return $objectId > 0
			? $markerService->runWithConfirmedRevokedMarker(
				$objectId,
				static fn() => parent::add($data, $errorCollection),
			)
			: parent::add($data, $errorCollection)
		;
	}

	protected function update(array $data)
	{
		if ($this->getServiceRaw() !== DocumentService::Vibeoffice->value)
		{
			self::trackFirstEditForLimitedEdit($data);
		}

		return parent::update($data);
	}

	private static function trackFirstEditForLimitedEdit(array $modelData): void
	{
		$type = $modelData['TYPE'] ?? null;
		if ($type === self::TYPE_EDIT)
		{
			$bitrix24Scenario = new Bitrix24Scenario();
			$bitrix24Scenario->trackFirstEditForLimitedEdit();
		}
	}

	/**
	 * @return int
	 */
	public function getObjectId(): ?int
	{
		return $this->objectId;
	}

	public function getFile(): ?File
	{
		return $this->getObject();
	}

	/**
	 * @return int
	 */
	public function getVersionId(): ?int
	{
		return $this->versionId;
	}

	public function isVersion(): bool
	{
		return (bool)$this->getVersionId();
	}

	public function getFilename(): string
	{
		if ($this->isVersion())
		{
			$version = $this->getVersion();

			return $version ? $version->getName() : '';
		}

		$file = $this->getObject();

		return $file ? $file->getName() : '';
	}

	public function setUserId(int $userId): self
	{
		$this->userId = $userId;
		$this->resetReferenceValue(self::REF_USER);

		return $this;
	}

	/**
	 * @return int
	 */
	public function getUserId(): int
	{
		return $this->userId;
	}

	public function belongsToUser(int $userId): bool
	{
		return $userId === $this->getUserId();
	}

	/**
	 * @return int
	 */
	public function getOwnerId(): int
	{
		return $this->ownerId;
	}

	/**
	 * @return bool
	 */
	public function isExclusive(): bool
	{
		return $this->isExclusive;
	}

	/**
	 * @return string
	 */
	public function getExternalHash(): string
	{
		return $this->externalHash;
	}

	/**
	 * @return DateTime
	 */
	public function getCreateTime(): DateTime
	{
		return $this->createTime;
	}

	/**
	 * The last kick of a session waiting for it which the service did not take, null before the first one.
	 */
	public function getDropAttemptTime(): ?DateTime
	{
		return $this->dropAttemptTime;
	}

	/**
	 * The guests read for a repeated kick of this session waiting for it, see DocumentSessionTable::keepGuestsToKick();
	 * null when none were kept.
	 *
	 * @return string[]|null
	 */
	public function getGuestsToKick(): ?array
	{
		if ($this->guestsToKick === null || $this->guestsToKick === '')
		{
			return null;
		}
		$guestIds = json_decode($this->guestsToKick, true);

		return is_array($guestIds) ? array_map('strval', $guestIds) : null;
	}

	public function isOutdatedByFileContent(): bool
	{
		// When the session recorded the file's content-version at creation time, compare
		// by that monotonic version instead of the second-granular SYNC_UPDATE_TIME.
		// `GLOBAL_CONTENT_VERSION` is bumped on every `uploadVersion`, so a strict `>`
		// here is race-free (no "created in the same second as the save" blind spot that
		// the timestamp comparison below suffers from). The snapshot is written only by
		// the vibeoffice session manager; OnlyOffice sessions never carry it and fall
		// through to the unchanged timestamp logic — keeping OnlyOffice behaviour intact.
		$contentVersionSnapshot = $this->getContentVersionSnapshot();
		if ($contentVersionSnapshot !== null)
		{
			$file = $this->getObject();
			if (!$file)
			{
				return false;
			}

			return (int)$file->getGlobalContentVersion() > $contentVersionSnapshot;
		}

		$syncUpdateTime = $this->getObject()?->getSyncUpdateTime();
		if (!$syncUpdateTime)
		{
			return false;
		}

		return ($syncUpdateTime->getTimestamp() - $this->getCreateTime()->getTimestamp()) > 0;
	}

	/**
	 * The file `GLOBAL_CONTENT_VERSION` captured when the session was created, if any.
	 *
	 * Neutral reader over the session CONTEXT: it is written only by the vibeoffice
	 * session manager (under its reserved `vo` key); for sessions that never stored it
	 * (e.g. OnlyOffice/Flipchart) this returns null and the caller keeps the legacy
	 * timestamp-based staleness check.
	 */
	public function getContentVersionSnapshot(): ?int
	{
		$context = self::decodeRawContext($this->getContextRaw());

		$vo = $context['vo'] ?? null;
		if (!is_array($vo))
		{
			return null;
		}

		$version = $vo['contentVersion'] ?? null;

		return is_numeric($version) ? (int)$version : null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function decodeRawContext(?string $raw): array
	{
		if ($raw === null || $raw === '')
		{
			return [];
		}

		try
		{
			$decoded = \Bitrix\Main\Web\Json::decode($raw);
		}
		catch (\Throwable)
		{
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @return int
	 */
	public function getType(): int
	{
		return $this->type;
	}

	public function createInfo(): DocumentInfo
	{
		$documentInfo = $this->getInfo();
		if ($documentInfo)
		{
			return $documentInfo;
		}

		$result = DocumentSessionTable::tryToAddInfo([
			'EXTERNAL_HASH' => $this->getExternalHash(),
			'OBJECT_ID' => $this->getObjectId(),
			'VERSION_ID'    => $this->getVersionId(),
			'OWNER_ID'  => $this->getOwnerId(),
		]);

		if (!$result)
		{
			throw new ObjectNotFoundException("Could not find or creat info for {$this->getExternalHash()}");
		}

		return DocumentInfo::buildFromResult($result);
	}

	/**
	 * @return int
	 */
	public function getStatus(): int
	{
		return $this->status;
	}

	public function getContextRaw(): ?string
	{
		return $this->context;
	}

	public function getExternalLinkId(): ?int
	{
		return $this->externalLinkId;
	}

	public function getServiceRaw(): ?string
	{
		return $this->service;
	}

	public function getService(): ?DocumentService
	{
		return DocumentService::tryFrom($this->service ?? '');
	}

	public function getContext(): ?DocumentSessionContext
	{
		return DocumentSessionContext::buildFromJson($this->getContextRaw());
	}

	public function matchesExternalContext(DocumentSessionContext $requestedContext): bool
	{
		$requestedExternalLinkId = $requestedContext->getExternalLinkId();
		if ($requestedExternalLinkId === null)
		{
			return true;
		}

		return $this->getExternalSessionContext()?->getExternalLinkId() === $requestedExternalLinkId;
	}

	public function isView(): bool
	{
		return $this->getType() === self::TYPE_VIEW;
	}

	public function isEdit(): bool
	{
		return $this->getType() === self::TYPE_EDIT;
	}

	/**
	 * An editing session of a file in the trash can. The trash keeps the rights of the owner and of the editors, so a
	 * check of the rights does not tell it from a live one. A link is judged by its original: the editor opens it.
	 */
	public function isEditOfFileInTrash(): bool
	{
		if (!$this->isEdit())
		{
			return false;
		}
		$realObject = $this->getFile()?->getRealObject();

		return $realObject instanceof BaseObject && $realObject->isDeleted();
	}

	public function isActive(): bool
	{
		return $this->getStatus() === self::STATUS_ACTIVE;
	}

	public function isBroken(): bool
	{
		return $this->getStatus() === self::STATUS_BROKEN;
	}

	public function isNonActive(): bool
	{
		return $this->getStatus() === self::STATUS_NON_ACTIVE;
	}

	public function isTerminated(): bool
	{
		return $this->getStatus() === self::STATUS_TERMINATED;
	}

	/**
	 * The session is over for everyone but a repeated drop, see {@see DocumentSessionTable::STATUS_DROP_PENDING}.
	 */
	public function isDropPending(): bool
	{
		return in_array($this->getStatus(), DocumentSessionTable::DROP_PENDING_STATUSES, true);
	}

	/**
	 * The session waits for a repeated drop without closing its key to the save, see
	 * {@see DocumentSessionTable::STATUS_DROP_PENDING_KEEPS_SAVE}.
	 */
	public function isDropPendingKeepingSave(): bool
	{
		return $this->getStatus() === self::STATUS_DROP_PENDING_KEEPS_SAVE;
	}

	/**
	 * The session is ended: terminated or waiting for a repeated drop.
	 */
	public function isTerminal(): bool
	{
		return in_array($this->getStatus(), DocumentSessionTable::TERMINAL_STATUSES, true);
	}

	public function setAsBroken(): bool
	{
		return $this->changeStatus(self::STATUS_BROKEN);
	}

	public function setAsActive(): bool
	{
		return $this->changeStatus(self::STATUS_ACTIVE);
	}

	public function setAsNonActive(): bool
	{
		return $this->changeStatus(self::STATUS_NON_ACTIVE);
	}

	/**
	 * Ends the session for everything but the final callback of the editor server. Only a session which has not
	 * been ended yet is terminated.
	 *
	 * @return bool true when this call changed the row
	 */
	public function setAsTerminated(): bool
	{
		if (!DocumentSessionTable::terminateUnlessEnded((int)$this->getId()))
		{
			return false;
		}
		$this->setAttributes(['STATUS' => self::STATUS_TERMINATED]);

		return true;
	}

	/**
	 * Ends the terminated session for everything but a repeated drop of it, once the document server did not take
	 * one. Only a terminated session turns into it.
	 *
	 * @param bool $keepsFinalSave the editor keeps the right to save, see self::STATUS_DROP_PENDING_KEEPS_SAVE
	 * @return bool true when this call changed the row
	 */
	public function setAsDropPending(bool $keepsFinalSave = false): bool
	{
		if (!DocumentSessionTable::markDropPendingIfTerminated((int)$this->getId(), $keepsFinalSave))
		{
			return false;
		}
		$this->setAttributes([
			'STATUS' => $keepsFinalSave ? self::STATUS_DROP_PENDING_KEEPS_SAVE : self::STATUS_DROP_PENDING,
		]);

		return true;
	}

	/**
	 * Brings back the record of the terminated session, taken away while its drop was on the way, as one waiting for
	 * the repeated drop: a cleanup after a final callback of the key, or the repeated drop of another session of it,
	 * may take a terminated record before the drop fails. Without the record the key has no session to repeat the
	 * drop for, and the editor who reconnects to it no session for his save. A record still there is left as it is.
	 *
	 * The lock of the row of the file is asked for again while the time of the pass lasts, a second of waiting at
	 * most each time, see DocumentSessionTable::addUnlessPresent(): a restore or a deletion of the file holds it for
	 * the time of its transaction. A record whose lock was not given in time comes back without it, and its file is
	 * checked under the lock later, see RestoredSessionCheckAgent: the key is kept in its record, and not elsewhere.
	 *
	 * @param bool $keepsFinalSave the editor keeps the right to save, see self::STATUS_DROP_PENDING_KEEPS_SAVE
	 * @param float|null $deadline the end of the time of the pass, a timestamp of microtime(true); null for one try
	 * @return bool true when this call brought the record back
	 */
	public function restoreAsDropPending(bool $keepsFinalSave = false, ?float $deadline = null): bool
	{
		$status = $keepsFinalSave ? self::STATUS_DROP_PENDING_KEEPS_SAVE : self::STATUS_DROP_PENDING;
		$fields = [
			'ID' => (int)$this->id,
			'SERVICE' => $this->service,
			'OBJECT_ID' => $this->objectId,
			'VERSION_ID' => $this->versionId,
			'USER_ID' => $this->userId,
			'OWNER_ID' => $this->ownerId,
			'IS_EXCLUSIVE' => (bool)$this->isExclusive,
			'EXTERNAL_HASH' => $this->externalHash,
			'CREATE_TIME' => $this->createTime,
			'TYPE' => $this->type,
			'STATUS' => $status,
			'EXTERNAL_LINK_ID' => $this->externalLinkId,
			'CONTEXT' => $this->context,
		];
		do
		{
			$isAdded = DocumentSessionTable::addUnlessPresent($fields);
		}
		while ($isAdded === null && $deadline !== null && $this->mayWaitForLockUntil($deadline));
		if ($isAdded === null)
		{
			$isAdded = DocumentSessionTable::addUnlessPresentWithoutLock($fields);
			if ($isAdded)
			{
				RestoredSessionCheckAgent::schedule((int)$this->id, (int)$this->objectId);
			}
		}
		if (!$isAdded)
		{
			return false;
		}
		$this->setAttributes(['STATUS' => $status]);

		return true;
	}

	/**
	 * Whether the lock of the file may be asked for once more before the deadline: one more wait of a second at most
	 * has to end within it. A lock refused at once, as by a deadlock, is asked for again after a pause.
	 */
	private function mayWaitForLockUntil(float $deadline): bool
	{
		usleep(100_000);

		return microtime(true) + 1.1 < $deadline;
	}

	/**
	 * Makes the wait of the pass of the trash for the drop a wait after a revoke of rights, see
	 * {@see DocumentSessionTable::markRevokedIfDropPendingKeepsSave()}.
	 *
	 * @return bool true when this call changed the row
	 */
	public function setAsDropPendingAfterRevoke(): bool
	{
		if (!DocumentSessionTable::markRevokedIfDropPendingKeepsSave((int)$this->getId()))
		{
			return false;
		}
		$this->setAttributes(['STATUS' => self::STATUS_DROP_PENDING]);

		return true;
	}

	public function setAsDropPendingUnlessEnded(bool $keepsFinalSave = false): bool
	{
		if (!DocumentSessionTable::markDropPendingUnlessEnded((int)$this->getId(), $keepsFinalSave))
		{
			return false;
		}
		$this->setAttributes([
			'STATUS' => $keepsFinalSave ? self::STATUS_DROP_PENDING_KEEPS_SAVE : self::STATUS_DROP_PENDING,
		]);

		return true;
	}

	private function changeStatus(int $status): bool
	{
		if ($this->isTerminal())
		{
			return false;
		}

		$this->errorCollection->clear();

		$actualStatus = DocumentSessionTable::changeStatusUnlessTerminal((int)$this->getId(), $status);
		if ($actualStatus === null)
		{
			return false;
		}

		$this->setAttributes(['STATUS' => $actualStatus]);

		return $actualStatus === $status;
	}

	public function forkForUser(int $userId, ?DocumentSessionContext $context = null): ?self
	{
		return $this->addClonedSession([
			'EXTERNAL_HASH' => $this->getExternalHash(),
			'OBJECT_ID' => $this->getObjectId(),
			'VERSION_ID' => $this->getVersionId(),
			'USER_ID' => $userId,
			'OWNER_ID' => $this->getOwnerId(),
			'IS_EXCLUSIVE' => $this->isExclusive(),
			'TYPE' => $this->getType(),
			'CONTEXT' => $context? $context->toJson() : $this->getContextRaw(),
			'SERVICE' => $this->getServiceRaw(),
		]);
	}

	public function cloneWithNewHash(int $userId, ?DocumentSessionContext $context = null): ?self
	{
		return $this->addClonedSession([
			'OBJECT_ID' => $this->getObjectId(),
			'VERSION_ID' => $this->getVersionId(),
			'USER_ID' => $userId,
			'OWNER_ID' => $this->getOwnerId(),
			'IS_EXCLUSIVE' => $this->isExclusive(),
			'TYPE' => $this->getType(),
			'CONTEXT' => $context? $context->toJson() : $this->getContextRaw(),
			'SERVICE' => $this->getServiceRaw(),
		]);
	}

	private function addClonedSession(array $fields): ?self
	{
		if ($this->getService() !== DocumentService::Vibeoffice || $fields['TYPE'] !== self::TYPE_EDIT || $this->isVersion())
		{
			return self::add($fields, $this->errorCollection);
		}
		$this->addSharedEditingAdmissionError();

		return null;
	}

	private function addSharedEditingAdmissionError(): void
	{
		$this->errorCollection->addOne(new DiskError(
			'Shared editing admission must be retried.',
			SessionRegistry::ERROR_CODE_BUSY,
		));
	}

	public function createEditSession(): ?self
	{
		$editSession = $this->createOrFindEditSession();
		$editSession?->scheduleLinkExpiry();

		return $editSession;
	}

	/**
	 * An editor opened by a public link with a lifetime is ended by the agent of the link when the lifetime runs
	 * out: nothing asks the link again while the editor stays open.
	 */
	private function scheduleLinkExpiry(): void
	{
		if ($this->getServiceRaw() !== DocumentService::OnlyOffice->value)
		{
			return;
		}

		$externalLink = $this->getContext()?->getExternalLink();
		$deathTime = $externalLink?->getDeathTime();
		if ($deathTime !== null)
		{
			ExternalLinkExpirySessionTerminationAgent::scheduleIfAbsent((int)$externalLink->getId(), $deathTime);
		}
	}

	private function createOrFindEditSession(): ?self
	{
		if ($this->isTerminated())
		{
			$this->errorCollection->addOne(new Error("Session {$this->getId()} is terminated."));

			return null;
		}

		$currentEditSessionFilter = [
			'OBJECT_ID' => $this->getObjectId(),
			'VERSION_ID' => $this->getVersionId(),
			'TYPE' => self::TYPE_EDIT,
			'STATUS' => self::STATUS_ACTIVE,
		];
		if ($this->getServiceRaw() !== null)
		{
			$currentEditSessionFilter['SERVICE'] = $this->getServiceRaw();
		}

		$externalContext = $this->getExternalSessionContext();
		$currentEditSession = $externalContext === null
			? self::load($currentEditSessionFilter)
			: $this->findEditSessionByExternalContext($currentEditSessionFilter, $externalContext);

		if ($currentEditSession && $currentEditSession->belongsToUser($this->getUserId()))
		{
			return $currentEditSession;
		}

		if ($currentEditSession)
		{
			return $currentEditSession->forkForUser($this->getUserId(), $this->getContext());
		}

		if ($this->isSingleUsageOfExternalHash() && !$this->isOutdatedByFileContent())
		{
			return $this->transformToEdit()? $this : null;
		}

		return $this->addClonedSession([
			'OBJECT_ID' => $this->getObjectId(),
			'USER_ID' => $this->getUserId(),
			'OWNER_ID' => $this->getUserId(),
			'IS_EXCLUSIVE' => $this->isExclusive(),
			'VERSION_ID' => $this->getVersionId(),
			'TYPE' => self::TYPE_EDIT,
			'CONTEXT' => $this->getContextRaw(),
			'SERVICE' => $this->getServiceRaw(),
		]);
	}

	private function findEditSessionByExternalContext(
		array $filter,
		DocumentSessionContext $context,
	): ?self
	{
		$filter['=EXTERNAL_LINK_ID'] = $context->getExternalLinkId();
		$sessions = self::getModelList([
			'select' => ['*'],
			'filter' => $filter,
			'order' => ['ID' => 'DESC'],
			'limit' => 1,
		]);

		return array_shift($sessions);
	}

	private static function extractExternalLinkId(mixed $context): ?int
	{
		if (!is_string($context) || $context === '')
		{
			return null;
		}

		try
		{
			return DocumentSessionContext::buildFromJson($context)?->getExternalLinkId();
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function getExternalSessionContext(): ?DocumentSessionContext
	{
		try
		{
			$context = $this->getContext();
		}
		catch (\Throwable)
		{
			return null;
		}

		return $context?->getExternalLinkId() === null ? null : $context;
	}

	/**
	 * Set and store `view` type.
	 *
	 * @return bool
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 */
	public function transformToView(): bool
	{
		return $this->update([
			'TYPE' => self::TYPE_VIEW,
		]);
	}

	public function transformToEdit(): bool
	{
		if ($this->getServiceRaw() === DocumentService::Vibeoffice->value && !$this->isVersion())
		{
			$this->addSharedEditingAdmissionError();

			return false;
		}

		return $this->update(['TYPE' => self::TYPE_EDIT]);
	}

	public function canTransformToEdit(SecurityContext $securityContext, bool $readOnly = false): bool
	{
		if ($this->findEditingRefusal() !== null)
		{
			return false;
		}

		if (!$this->canEdit($securityContext))
		{
			return false;
		}

		if (!Configuration::isEnabledObjectLock())
		{
			return true;
		}

		$file = $this->getObject();
		$lock = $readOnly && $file ? ObjectLock::load(['OBJECT_ID' => $file->getRealObjectId()]) : $file?->getLock();
		if ($readOnly && $lock?->shouldProcessAutoUnlock())
		{
			return true;
		}

		return !$lock || !$lock->isExclusive() || $lock->canUnlock($securityContext->getUserId());
	}

	/**
	 * Why editing this document is closed, or null while it is open.
	 *
	 * Turning a view session into an editing one is a way into the editor rather than a save, so it
	 * is judged here in full: the format the portal restricts and the personal quota the employee
	 * has run over both close it. A session already editing is never asked - what it saves is its
	 * own business (AC-048).
	 *
	 * The page of an editor asks the verdict more than once - the config handed to the engine, the
	 * control the hint stands over, the session behind them - and a document reached through a link
	 * costs a lookup of the file it would be written into to answer. The answer is kept per reader
	 * rather than once: the words the refusal carries differ between the owner of the disk and
	 * everybody else, and a request can authorize somebody else halfway through
	 * ({@see \Bitrix\Disk\Document\DocumentEditorUser::login()}).
	 */
	public function findEditingRefusal(): ?Error
	{
		$readerId = (int)CurrentUser::get()->getId();
		if (!array_key_exists($readerId, $this->editingRefusals))
		{
			$this->editingRefusals[$readerId] = (new EditingRestrictionResolver())
				->findRefusal($this->getFilename(), $this->getFile())
			;
		}

		return $this->editingRefusals[$readerId];
	}

	/**
	 * Tells whether the format policy leaves this document to viewing only.
	 *
	 * The name alone decides: an already stored document is never read through to answer whether
	 * it may be opened for editing. Viewing and downloading are not touched by the verdict.
	 */
	public function isEditRestrictedByFormat(): bool
	{
		return (new FormatEditingRestriction())->isRestricted($this->getFilename());
	}

	public function canEdit(SecurityContext $securityContext): bool
	{
		$context = $this->getContext();
		if (!$context)
		{
			return $securityContext->canUpdate($this->getObjectId());
		}

		$attachedObject = $context->getAttachedObject();
		if ($attachedObject
			&& $this->isSelectedContentCoveredByAttachedObject($attachedObject)
			&& $attachedObject->canUpdate($securityContext->getUserId())
		)
		{
			return true;
		}

		if ($context->getExternalLink() && $context->getExternalLink()->allowEdit())
		{
			return true;
		}

		return $securityContext->canUpdate($this->getObjectId());
	}

	public function canUserEdit(CurrentUser $user): bool
	{
		$securityContext = $this->getSecurityContext($user);
		if (!$securityContext)
		{
			return false;
		}

		return $this->canEdit($securityContext);
	}

	public function canTransformUserToEdit(CurrentUser $user, bool $readOnly = false): bool
	{
		$securityContext = $this->getSecurityContext($user);
		if (!$securityContext)
		{
			return false;
		}

		return $this->canTransformToEdit($securityContext, $readOnly);
	}

	public function canRename(SecurityContext $securityContext): bool
	{
		return $securityContext->canRename($this->getObjectId());
	}

	public function canUserRename(CurrentUser $user): bool
	{
		$securityContext = $this->getSecurityContext($user);
		if (!$securityContext)
		{
			return false;
		}

		return $this->canRename($securityContext);
	}

	/**
	 * Returns null when a security context cannot be resolved and no permission was checked.
	 */
	public function checkUserModeAccess(CurrentUser $user, ?bool &$hasFile = null): ?bool
	{
		$securityContext = $this->getSecurityContext($user, $hasFile);
		if (!$securityContext)
		{
			return null;
		}

		return $this->isEdit() ? $this->canEdit($securityContext) : $this->canRead($securityContext);
	}

	protected function getSecurityContext(CurrentUser $user, ?bool &$hasFile = null): ?SecurityContext
	{
		$file = $this->getObject();
		$hasFile = $file !== null;
		if (!$file)
		{
			return null;
		}

		$storage = $file->getStorage();
		if (!$storage)
		{
			return null;
		}

		return $storage->getSecurityContext($user);
	}

	public function canUserShare(CurrentUser $user): bool
	{
		$securityContext = $this->getSecurityContext($user);
		if (!$securityContext)
		{
			return false;
		}

		return $this->canShare($securityContext);
	}

	public function canShare(SecurityContext $securityContext): bool
	{
		if ($securityContext->canShare($this->getObjectId()))
		{
			return true;
		}

		return false;
	}

	public function canUserChangeRights(CurrentUser $user): bool
	{
		$securityContext = $this->getSecurityContext($user);
		if (!$securityContext)
		{
			return false;
		}

		return $this->canChangeRights($securityContext);
	}

	public function canChangeRights(SecurityContext $securityContext): bool
	{
		if ($securityContext->canChangeRights($this->getObjectId()))
		{
			return true;
		}

		return false;
	}

	public function canUserRead(CurrentUser $user): bool
	{
		$securityContext = $this->getSecurityContext($user);
		if (!$securityContext)
		{
			return false;
		}

		return $this->canRead($securityContext);
	}

	public function canRead(SecurityContext $securityContext): bool
	{
		$context = $this->getContext();
		if (!$context)
		{
			return $securityContext->canRead($this->getObjectId());
		}

		$attachedObject = $context->getAttachedObject();
		if ($attachedObject
			&& $this->isSelectedContentCoveredByAttachedObject($attachedObject)
			&& $attachedObject->canRead($securityContext->getUserId())
		)
		{
			return true;
		}

		return $securityContext->canRead($this->getObjectId());
	}

	public function canDownload(SecurityContext $securityContext): bool
	{
		$context = $this->getContext();

		if ($context)
		{
			$attachedObject = $context->getAttachedObject();

			if ($attachedObject
				&& $this->isSelectedContentCoveredByAttachedObject($attachedObject)
				&& $attachedObject->canDownload($securityContext->getUserId())
			)
			{
				return true;
			}
		}

		$file = $this->getFile();

		return $file instanceof File && $file->canDownload($securityContext);
	}

	private function isSelectedContentCoveredByAttachedObject(AttachedObject $attachedObject): bool
	{
		$attachedFile = $attachedObject->getFile();
		$sessionFile = $this->getFile();
		if (!$attachedFile || !$sessionFile
			|| (int)$attachedFile->getRealObjectId() !== (int)$sessionFile->getRealObjectId()
		)
		{
			return false;
		}

		if ($attachedObject->isSpecificVersion())
		{
			return $this->isVersion()
				&& (int)$attachedObject->getVersionId() === (int)$this->getVersionId();
		}

		return !$this->isVersion();
	}

	protected function isSingleUsageOfExternalHash(): bool
	{
		return DocumentSessionTable::getCount([
			'=EXTERNAL_HASH' => $this->getExternalHash(),
			'=OBJECT_ID' => $this->getObjectId(),
		]) <= 1;
	}

	public function delete(): bool
	{
		return $this->deleteInternal();
	}

	public function countActiveSessions(): int
	{
		$countActiveSessions = DocumentSessionTable::getCount([
			'=EXTERNAL_HASH' => $this->getExternalHash(),
			'=STATUS' => DocumentSessionTable::STATUS_ACTIVE,
		]);

		return $countActiveSessions;
	}

	public static function getMapAttributes()
	{
		return [
			'ID' => 'id',
			'OBJECT_ID' => 'objectId',
			'VERSION_ID' => 'versionId',
			'USER_ID' => 'userId',
			'OWNER_ID' => 'ownerId',
			'IS_EXCLUSIVE' => 'isExclusive',
			'EXTERNAL_HASH' => 'externalHash',
			'CREATE_TIME' => 'createTime',
			'TYPE' => 'type',
			'STATUS' => 'status',
			'EXTERNAL_LINK_ID' => 'externalLinkId',
			'CONTEXT' => 'context',
			'SERVICE' => 'service',
			'DROP_ATTEMPT_TIME' => 'dropAttemptTime',
			'GUESTS_TO_KICK' => 'guestsToKick',
		];
	}

	/**
	 * Returns the list attributes which is connected with another models.
	 *
	 * @return array
	 */
	public static function getMapReferenceAttributes()
	{
		$fields = User::getFieldsForSelect();

		return [
			self::REF_USER => [
				'class' => User::class,
				'select' => $fields,
				'load' => function(self $documentSession){
					return User::loadById($documentSession->getUserId());
				},
			],
			self::REF_OWNER => [
				'class' => User::class,
				'select' => $fields,
				'load' => function(self $documentSession){
					return User::loadById($documentSession->getOwnerId());
				},
			],
			self::REF_OBJECT => [
				'class' => File::class,
				'load' => function(self $documentSession){
					return File::loadById($documentSession->getObjectId());
				},
			],
			self::REF_VERSION => [
				'class' => Version::class,
				'load' => function(self $documentSession){
					return Version::loadById($documentSession->getVersionId());
				},
			],
			self::REF_INFO => [
				'class' => DocumentInfo::class,
				'load' => function(self $documentSession){
					return DocumentInfo::loadById($documentSession->getExternalHash());
				},
			],
		];
	}
}
