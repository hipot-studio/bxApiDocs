<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionContext;
use Bitrix\Disk\Document\Models\GuestUser;
use Bitrix\Disk\Document\Vibeoffice\DocumentSessionManager;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\Document\Vibeoffice\HostDocumentKey;
use Bitrix\Disk\Document\Vibeoffice\OpeningBudget;
use Bitrix\Disk\Document\Vibeoffice\OpenRoutePolicy;
use Bitrix\Disk\Document\Vibeoffice\SessionRegistry;
use Bitrix\Disk\Document\Vibeoffice\SharedEditingAccess;
use Bitrix\Disk\Document\Vibeoffice\SharedEditTransition;
use Bitrix\Disk\Document\Vibeoffice\SharedSessionScope;
use Bitrix\Disk\Document\Vibeoffice\UnifiedLinkSourceRevision;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\Internal\Access\UnifiedLink\AccessCheckHandlerFactory;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessSource;
use Bitrix\Disk\Internal\Service\Restrictions\EditingRestrictionResolver;
use Bitrix\Disk\Internal\Service\UnifiedLink\BaseObjectResolver;
use Bitrix\Disk\Internal\Service\UnifiedLink\ExternalLinkContext;
use Bitrix\Disk\Internal\Repository\UnifiedLinkAccessRepository;
use Bitrix\Disk\File;
use Bitrix\Disk\ObjectLock;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkOpenPolicy;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkPasswordService;
use Bitrix\Disk\Internal\Service\UnifiedLink\Render\UnifiedLinkRenderer;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Public\Provider\ExternalLinkProvider;
use Bitrix\Disk\Version;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final readonly class EntryAdmission
{
	private function __construct(
		public File $file,
		public ?AttachedObject $attachment,
		public ?Version $version,
		public ?ExternalLink $link,
		public ?ShortLinkOpening $shortLink,
		public ?OpenReason $viewReason,
		public string $channel,
		private int $userId,
		private array $entry,
		public ?UnifiedLinkAccessLevel $unifiedObjectLevel = null,
	)
	{
	}

	/** The controller chooses the channel. Only the corresponding entry fields can select its source. */
	public static function resolve(string $channel, array $entry, ?CurrentUser $user, bool $readOnly = false): ?self
	{
		$userId = (int)$user?->getId();
		if ($channel !== 'external' && $userId <= 0)
		{
			return null;
		}
		if (isset($entry['code']) || isset($entry['hash']))
		{
			return self::resolveLink($channel, $entry, $userId, $readOnly);
		}
		if (!in_array($channel, ['unified', 'internal'], true))
		{
			return null;
		}
		$unified = $channel === 'unified';
		$allowed = $unified ? ['uniqueCode', 'attachedId', 'versionId', 'externalLinkContext'] : ['objectId', 'versionId', 'attachedObjectId'];
		if (array_diff(array_keys($entry), $allowed) !== [])
		{
			return null;
		}
		$attachedId = self::id($entry[$unified ? 'attachedId' : 'attachedObjectId'] ?? 0);
		$versionId = self::id($entry['versionId'] ?? 0);
		$objectId = self::id($entry['objectId'] ?? 0);
		if ($attachedId === null || $versionId === null || $objectId === null)
		{
			return null;
		}
		$attachment = $attachedId ? AttachedObject::loadById($attachedId) : null;
		$version = $versionId ? Version::loadById($versionId) : null;
		if (($attachedId && !$attachment) || ($versionId && !$version)
			|| ($versionId && $attachment?->isSpecificVersion() && (int)$attachment->getVersionId() !== $versionId))
		{
			return null;
		}
		if ($unified)
		{
			$code = $entry['uniqueCode'] ?? null;
			$file = is_string($code) && $code !== '' ? File::loadByUniqueCode($code) : null;
		}
		else
		{
			$file = $objectId ? File::loadById($objectId) : ($attachment?->getFile() ?? $version?->getObject());
		}
		if (!$file instanceof File || (!$unified && $file->isDeleted()))
		{
			return null;
		}
		$selection = OpenRoutePolicy::select($file, $version, $attachment);
		if ($selection === null)
		{
			return null;
		}
		$version = $selection['version'];
		$link = null;
		if ($unified)
		{
			if (array_key_exists('externalLinkContext', $entry))
			{
				if ($readOnly && !$file->getRealObject()?->getStoredUniqueCode())
				{
					return null;
				}
				$marker = $entry['externalLinkContext'];
				$link = is_string($marker) && $marker !== ''
					? ExternalLinkContext::resolve($marker, $file, $attachedId, $versionId)
					: null;
				if (!$link || !ServiceLocator::getInstance()->get(ExternalLinkOpenPolicy::class)->canOpenByPortalPolicy($link))
				{
					return null;
				}
			}
			$renderer = new UnifiedLinkRenderer($file, $attachment, $version, currentUser: $user, externalLink: $link);
			if ($attachment !== null && !$renderer->resolveAttachedObject())
			{
				return null;
			}
			$sourceId = (int)$renderer->resolveBaseObject()->getId();
			UnifiedLinkAccessRepository::forgetCachedLevel($sourceId);
			ServiceLocator::getInstance()->get(ExternalLinkProvider::class)->forgetUnifiedLinkAccessCheck($sourceId);
			$level = $renderer->getAccessLevel();
			$canRead = $level->canRead();
			$canEdit = $level->canEdit();
		}
		else
		{
			$security = $file->getStorage()?->getSecurityContext($userId);
			$coversVersion = $attachment?->isSpecificVersion()
				? (int)$attachment->getVersionId() === (int)$version?->getId() : $version === null;
			$canRead = ($attachment && $coversVersion && $attachment->canRead($userId))
				|| ($security && $file->canRead($security));
			$canEdit = $canRead && (($attachment && $coversVersion && $attachment->canUpdate($userId))
				|| ($security && $file->canUpdate($security)));
		}
		return $canRead ? new self(
			$file, $attachment, $version, $link, null,
			self::viewReason($file, $version, $selection['editable'], $canEdit, $userId, $readOnly), $channel, $userId, $entry, $level ?? null,
		) : null;
	}

	private static function resolveLink(string $channel, array $entry, int $userId, bool $readOnly): ?self
	{
		$folderChild = $channel === 'external' && isset($entry['hash'], $entry['objectId'])
			&& count($entry) === 2;
		if (!in_array($channel, ['external', 'unified'], true) || (!$folderChild && count($entry) !== 1))
		{
			return null;
		}
		$locator = ServiceLocator::getInstance();
		$short = null;
		if (isset($entry['code']) && is_string($entry['code']))
		{
			$short = ShortLinkOpening::resolve($entry['code']);
			$link = $short?->getExternalLink();
		}
		else
		{
			$hash = $entry['hash'] ?? null;
			$link = is_string($hash) && $hash !== ''
				? $locator->get(ExternalLinkProvider::class)->getForComponentByHash($hash) : null;
		}
		$file = $short?->getFile() ?? $link?->getObject();
		if ($folderChild)
		{
			$childId = self::id($entry['objectId']);
			$child = $childId ? File::loadById($childId) : null;
			if (!$file instanceof \Bitrix\Disk\Folder || $file->isDeleted() || !$child
				|| !DocumentStateRepository::externalLinkMatchesFile($link, $child, exactFolderChild: true))
			{
				return null;
			}
			$file = $child;
		}
		if (!$link || !$file instanceof File || $file->isRoot() || $file->isDeleted() || $link->isExpired()
			|| !$locator->get(ExternalLinkOpenPolicy::class)->canOpenByPortalPolicy($link))
		{
			return null;
		}
		$version = $short?->getVersion() ?? ($link->isSpecificVersion() ? Version::loadById((int)$link->getVersionId()) : null);
		if ($link->isSpecificVersion() && !$version)
		{
			return null;
		}
		$selection = OpenRoutePolicy::select($file, $version);
		if ($selection === null)
		{
			return null;
		}
		if ($channel === 'external')
		{
			if ($link->hasPassword() && !$locator->get(ExternalLinkPasswordService::class)->isConfirmed($link))
			{
				return null;
			}
			$canEdit = !$folderChild && $userId > 0 && $link->allowEdit();
		}
		else
		{
			$level = $short !== null ? $short->getEffectiveAccessLevel($userId)
				: $locator->get(UnifiedLinkAccessService::class)->check($file, userId: $userId, externalLink: $link, version: $version);
			if (!$level?->canRead())
			{
				return null;
			}
			$canEdit = $level->canEdit();
		}
		return new self(
			$file, null, $version, $link, $short, self::viewReason($file, $version, $selection['editable'], $canEdit, $userId, $readOnly),
			$channel, $userId, $entry,
		);
	}

	private static function id(mixed $value): ?int
	{
		if (!is_int($value) && !is_string($value))
		{
			return null;
		}
		$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		return $id === false ? null : $id;
	}

	private static function viewReason(File $file, ?Version $version, bool $editable, bool $canEdit, int $userId, bool $readOnly): ?OpenReason
	{
		if (!$canEdit || $version !== null)
		{
			return OpenReason::EditNotAllowed;
		}
		if (!$editable)
		{
			return OpenReason::FiletypeNotEditable;
		}
		$refusal = (new EditingRestrictionResolver())->findRefusal($file->getName(), $file, $userId);
		if ($refusal !== null)
		{
			return $refusal->getCode() === File::ERROR_FORMAT_RESTRICTED
				? OpenReason::FiletypeNotEditable : OpenReason::EditNotAllowed;
		}
		if (!Configuration::isEnabledObjectLock())
		{
			return null;
		}
		// File::getLock() may unlock an expired lock. Polling only observes it.
		$lock = $readOnly ? ObjectLock::load(['OBJECT_ID' => $file->getRealObjectId()]) : $file->getLock();
		if ($readOnly && $lock?->shouldProcessAutoUnlock())
		{
			return null;
		}
		return $lock && $lock->isExclusive() && !$lock->canUnlock($userId) ? OpenReason::ObjectLocked : null;
	}

	public function isUnifiedObjectView(): bool
	{
		return $this->channel === 'unified' && $this->link === null;
	}

	public function viewManager(): DocumentSessionManager
	{
		return $this->manager(DocumentSession::TYPE_VIEW);
	}

	private function manager(int $type): DocumentSessionManager
	{
		$context = new DocumentSessionContext(
			(int)$this->file->getRealObjectId(), $this->attachment ? (int)$this->attachment->getId() : null,
			$this->link ? (int)$this->link->getId() : null,
		);
		$manager = (new DocumentSessionManager())
			->setUserId($this->userId ?: GuestUser::GUEST_USER_ID)
			->setSessionType($type)
			->setSessionContext($context)
			->setFile($this->file)
			->setVersion($this->version)
			->setAttachedObject($this->attachment)
			->setShortLinkOpening($this->shortLink, $type === DocumentSession::TYPE_EDIT ? 'edit' : 'view');
		if ($this->channel === 'unified' && $this->shortLink === null)
		{
			$manager->setLegacyUnifiedLinkAccessService(ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class));
		}
		return $manager;
	}

	public function refresh(bool $readOnly = false): ?self
	{
		$user = CurrentUser::get();
		if ((int)$user->getId() !== $this->userId)
		{
			return null;
		}

		return self::resolve($this->channel, $this->entry, $user, $readOnly);
	}

	public function viewFingerprint(): ?string
	{
		$visitor = \Bitrix\Main\Application::getInstance()->getKernelSession()->getId();
		if ($this->userId === 0 && $visitor === '')
		{
			return null;
		}
		return hash('sha256', implode('|', [
			$this->channel, $this->shortLink !== null ? 'short' : 'direct', $this->userId, $visitor,
			$this->file->getId(), (int)$this->attachment?->getId(), (int)$this->link?->getId(),
			(int)$this->version?->getId(),
		]));
	}

	private static function hasCurrentStorageRead(File $file, int $userId): bool
	{
		$security = $file->getStorage()?->getProxyType()->getSecurityContextByUser($userId);
		return $security !== null && $file->canRead($security);
	}

	/** An empty set means that a source independent of the unified-link chain currently grants reading. */
	public static function unifiedViewConfirmation(File $source, ?AttachedObject $attachment, ?Version $version, int $userId): ?array
	{
		$file = BaseObjectResolver::resolve($source, $version);
		if (self::hasCurrentStorageRead($file, $userId) || (BaseObjectResolver::resolveAttachedObject($file, $attachment)
			&& (!$attachment->isSpecificVersion() || (int)$attachment->getVersionId() === (int)$version?->getId())
			&& $attachment->canRead($userId)))
		{
			return [];
		}
		$locator = ServiceLocator::getInstance();
		// A public source addressed through the object's unified URL remains independent too.
		$locator->get(ExternalLinkProvider::class)->forgetUnifiedLinkAccessCheck((int)$file->getId());
		$levels = $locator->get(AccessCheckHandlerFactory::class)->create(
			$attachment, $userId, version: $version,
		)->checkAll($file);
		if ($levels->getAccessLevel(UnifiedLinkAccessSource::ExternalLink)->canRead()
			|| $levels->getAccessLevel(UnifiedLinkAccessSource::ParentExternalLink)->canRead())
		{
			return [];
		}
		if (!$locator->get(UnifiedLinkAccessService::class)->checkFreshUnifiedLinkSource($file, $userId)->canRead())
		{
			return null;
		}

		$id = (int)$file->getId();
		return ['unifiedLink' => UnifiedLinkSourceRevision::fingerprintsByObjectIds(
			[$id], DocumentStateRepository::hasOpenTransaction(),
		)[$id]];
	}

	/** A rights-change event runs outside the browser that originally confirmed the source. */
	public static function canRetainView(DocumentSession $session, array $row): bool
	{
		$access = SharedSessionScope::access($row);
		$context = $access['context'] ?? [];
		$file = File::loadById((int)($context['sourceObjectId'] ?? 0));
		$unifiedObject = ($context['channel'] ?? null) === 'unified' && !$session->getExternalLinkId();
		$real = $file?->getRealObject();
		if (!$real instanceof File || (!$unifiedObject && ($file->isDeleted() || $real->isDeleted()))
			|| (int)$real->getId() !== (int)$session->getObjectId()
			|| (int)$row['ACCESS_REVOKE_STATE'] !== 0
			|| ($row['ACCESS_EXPIRES_AT'] !== null && $row['ACCESS_EXPIRES_AT']->getTimestamp() <= time()))
		{
			return false;
		}
		$id = (int)$session->getExternalLinkId();
		$link = $id ? ExternalLink::loadById($id) : null;
		$locator = ServiceLocator::getInstance();
		if ($id)
		{
			$revisions = \Bitrix\Disk\Document\Vibeoffice\AccessRevocation::sourceRevisions([$id]);
			if (!$link || $link->isExpired() || (int)$link->getVersionId() !== (int)$session->getVersionId()
				|| !$locator->get(ExternalLinkOpenPolicy::class)->canOpenByPortalPolicy($link)
				|| !DocumentStateRepository::externalLinkMatchesFile($link, $file, exactFolderChild: true)
				|| $link->getDeathTime()?->getTimestamp() !== $row['ACCESS_EXPIRES_AT']?->getTimestamp()
				|| !\Bitrix\Disk\Document\Vibeoffice\AccessRevocation::hasCurrentSourceRevision($row, $revisions[$id] ?? null))
			{
				return false;
			}
		}
		$userId = $session->getUserId();
		$attachment = $session->getContext()?->getAttachedObject();
		if ($unifiedObject)
		{
			$confirmed = self::unifiedViewConfirmation($file, $attachment, $session->getVersion(), $userId);
			if ($confirmed === null || $confirmed === [])
			{
				return $confirmed !== null;
			}
			// A pre-existing grant has no durable evidence of which revision admitted the viewer.
			return ($context['confirmationFingerprints']['unifiedLink'] ?? null) === $confirmed['unifiedLink'];
		}
		return match ($context['channel'] ?? null)
		{
			'external' => $link !== null,
			'unified' => $access['sourceType'] === 'unified'
				? (bool)ShortLinkOpening::resolve((string)$link?->getShortCode())?->getEffectiveAccessLevel($userId)?->canRead()
				: $locator->get(UnifiedLinkAccessService::class)->check(
					$file, $attachment, userId: $userId, externalLink: $link, version: $session->getVersion(),
				)->canRead(),
			'internal' => ($attachment && (int)$attachment->getFile()?->getRealObjectId() === (int)$file->getRealObjectId()
				&& (int)$attachment->getVersionId() === (int)$session->getVersionId() && $attachment->canRead($userId))
				|| self::hasCurrentStorageRead($file, $userId),
			default => false,
		};
	}

	private static function supportsOpenOperation(): bool
	{
		// These methods arrived with the new admission signatures. An update can replace each file separately.
		return method_exists(DocumentSessionManager::class, 'createViewCarrier')
			&& method_exists(DocumentStateRepository::class, 'admitView')
			&& method_exists(SharedEditTransition::class, 'prepareForView')
		;
	}

	/** @param array{sessionId: int, openId: string}|null $releasedEdit */
	public function admitViewing(
		string $key, OpeningBudget $budget, ?string $successorHash = null, bool $replaceUnusableSuccessor = false,
		?array $releasedEdit = null,
	): Result
	{
		if (!in_array($key, ['edit', 'overflow'], true) || ($this->version !== null && $key === 'overflow'))
		{
			return self::failure(OpenReason::AccessDenied);
		}
		if (!self::supportsOpenOperation())
		{
			return self::failure(OpenReason::RegistryBusy);
		}

		return (new DocumentStateRepository())
			->admitView($this, $key, $budget, $successorHash, $replaceUnusableSuccessor, $releasedEdit);
	}

	public function admitEditing(
		OpeningBudget $budget,
		?string $successorHash = null,
		bool $replaceUnusableSuccessor = false,
		?RecoverySuccessor $recovery = null,
	): Result
	{
		if ($this->viewReason !== null)
		{
			return self::failure($this->viewReason);
		}
		if (!self::supportsOpenOperation())
		{
			return self::failure(OpenReason::RegistryBusy);
		}

		$result = $this->manager(DocumentSession::TYPE_EDIT)->admitSharedEdit(
			$budget, successorHash: $successorHash, forOpenOperation: true,
			replaceUnusableSuccessor: $replaceUnusableSuccessor, recovery: $recovery,
		);
		if ($result->getErrorCollection()->getErrorByCode('vibeoffice_access_denied') !== null)
		{
			$fresh = self::resolve($this->channel, $this->entry, $this->userId ? CurrentUser::get() : null);
			return self::failure($fresh !== null ? OpenReason::EditNotAllowed : OpenReason::AccessDenied);
		}
		return $result;
	}

	public function currentSession(int $id, string $hash, bool $startEditing = false): Result
	{
		$session = $id > 0 ? DocumentSession::loadById($id) : null;
		if ($session !== null && ($session->getService() !== DocumentService::Vibeoffice
			|| !hash_equals($session->getExternalHash(), $hash)))
		{
			return self::failure(OpenReason::AccessDenied);
		}
		$matches = $session !== null && ($this->matches($session)
			|| ($startEditing && $this->matchesDisplayedView($session)));
		return (new Result())->setData(['session' => $matches ? $session : null]);
	}

	public function grantedViewer(int $id, string $hash): ?DocumentSession
	{
		$session = $id > 0 ? DocumentSession::loadById($id) : null;
		return $session !== null && hash_equals($session->getExternalHash(), $hash) && $this->matchesGrantedViewer($session)
			? $session : null;
	}

	public function matches(DocumentSession $session): bool
	{
		return $session->isActive() && $this->matchesSource($session)
			&& (new DocumentStateRepository())->isCurrentGeneration($session, $this->file->getRealObject())
			&& ($session->isEdit() ? $this->matchesEditingAccess($session) : $this->matchesViewAccess($session));
	}

	private function matchesGrantedViewer(DocumentSession $session): bool
	{
		return $session->isActive() && $this->matchesDisplayedView($session)
			&& (new DocumentStateRepository())->hasActiveViewGrant($session);
	}

	private function matchesDisplayedView(DocumentSession $session): bool
	{
		return $session->isView() && $this->matchesSource($session) && $this->matchesViewAccess($session);
	}

	/** Recheck the same opening grant after the response has released the PHP session. */
	public function matchesForSaveRecovery(DocumentSession $session, string $openId): bool
	{
		$currentUserId = (int)CurrentUser::get()->getId();
		if ($currentUserId > 0)
		{
			return $this->refresh()?->matches($session) === true;
		}

		$fresh = DocumentSession::loadById((int)$session->getId());
		if ($fresh === null || (int)$fresh->getUserId() <= 0 || (int)$fresh->getUserId() !== $this->userId
			|| !hash_equals($session->getExternalHash(), $fresh->getExternalHash())
			|| !$fresh->isActive() || !$fresh->isEdit() || !$this->matchesSource($fresh))
		{
			return false;
		}
		$file = $fresh->getFile()?->getRealObject();
		$binding = SessionRegistry::findMatchingBinding($fresh, $openId);
		$stored = $binding === null ? null : SharedSessionScope::access($binding);
		if (!$file instanceof File || $stored === null || (int)$binding['ACCESS_REVOKE_STATE'] !== 0
			|| !(new DocumentStateRepository())->isCurrentGeneration($fresh, $file))
		{
			return false;
		}

		$verified = (new SharedEditingAccess())->revalidate($file, $stored, (int)$fresh->getUserId());

		return $verified->isSuccess() && $verified->getData()['contextHash'] === $stored['contextHash'];
	}

	/** Authorize the address of an existing editor. Only matches() permits reusing its content generation. */
	public function matchesEditingEntry(DocumentSession $session, array $binding): bool
	{
		$closed = $binding['STATUS'] === PlatformSessionTable::STATUS_TERMINATED
			&& $session->getStatus() === DocumentSession::STATUS_NON_ACTIVE;
		return ($session->isActive() || $closed) && $session->isEdit() && $this->matchesSource($session)
			&& $this->matchesEditingAccess($session, $binding);
	}

	public function matchesReleasedEditingSource(DocumentSession $session): bool
	{
		return $session->isEdit() && $this->matchesSource($session);
	}

	/** The viewer was authenticated before EDIT. A link change can deactivate its stored grant mid-request. */
	public function canKeepDisplayedView(DocumentSession $displayed): bool
	{
		$session = DocumentSession::loadById((int)$displayed->getId());
		return $session !== null
			&& hash_equals($displayed->getExternalHash(), $session->getExternalHash())
			&& $this->matchesDisplayedView($session);
	}

	public function verifyEditAccess(): Result
	{
		return $this->manager(DocumentSession::TYPE_EDIT)->verifySharedEditAccess();
	}

	/** A saved refusal or retired generation authorizes only fresh admission for this signed predecessor. */
	public function editingStage(
		DocumentSession $session, string $expectedId, ?RecoverySuccessor $recovery = null,
	): DocumentSession|StageReadmission|OpenSignal|null
	{
		if (!$session->isEdit() || !$session->isActive() || !$this->matchesSource($session))
		{
			return null;
		}
		$row = SessionRegistry::findMatchingBinding($session, $expectedId);
		if (!$row && $recovery?->matchesRetry($session))
		{
			// With the binding gone, the signed predecessor must be checked under the admission locks.
			return StageReadmission::Replacement;
		}
		if (!$row || !$this->matchesEditingAccess($session, $row))
		{
			return null;
		}
		if ((int)$row['ACCESS_REVOKE_STATE'] !== 0)
		{
			return OpenSignal::host(OpenReason::AccessDenied);
		}
		if ($row['STATUS'] === PlatformSessionTable::STATUS_REFUSED && empty($row['API_SESSION_ID']))
		{
			return StageReadmission::Recovery;
		}
		if (!in_array($row['STATUS'], [PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE], true))
		{
			return null;
		}
		$states = new DocumentStateRepository();
		if ($states->isCurrentGeneration($session, $this->file->getRealObject()))
		{
			return $session;
		}
		$state = $states->getByKey(HostDocumentKey::resolve($session));
		return $state && (int)$state['EDIT_FENCE_STATE'] === 2 && $states->isInCurrentNamespace($state)
			? StageReadmission::Recovery : null;
	}

	private function matchesSource(DocumentSession $session): bool
	{
		$context = $session->getContext();
		$real = $this->file->getRealObject();
		return $real instanceof File && $session->getService() === DocumentService::Vibeoffice
			&& $session->belongsToUser($this->userId ?: GuestUser::GUEST_USER_ID)
			&& $context !== null && $context->getObjectId() === (int)$this->file->getRealObjectId()
			&& (int)$session->getObjectId() === $context->getObjectId()
			&& (int)$session->getVersionId() === (int)$this->version?->getId()
			&& (int)$context->getAttachedObjectId() === (int)$this->attachment?->getId()
			&& (int)$context->getExternalLinkId() === (int)$this->link?->getId()
			&& (int)$session->getExternalLinkId() === (int)$this->link?->getId();
	}

	private function matchesViewAccess(DocumentSession $session): bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);

		return !isset($vo['viewKey']) || (is_string($vo['viewEntry'] ?? null)
			&& $vo['viewEntry'] === $this->viewFingerprint());
	}

	private function matchesEditingAccess(DocumentSession $session, ?array $binding = null): bool
	{
		if ($this->viewReason !== null)
		{
			return false;
		}
		$binding ??= SessionRegistry::findMatchingBinding($session);
		$stored = $binding === null ? null : SharedSessionScope::access($binding);
		if ($stored === null)
		{
			return false;
		}
		$verified = $this->verifyEditAccess();
		return $verified->isSuccess() && $stored['actorUserId'] === $verified->getData()['actorUserId']
			&& $stored['contextHash'] === $verified->getData()['contextHash'];
	}

	private static function failure(OpenReason $reason): Result
	{
		return (new Result())->addError(new Error($reason->value, $reason->value));
	}
}
