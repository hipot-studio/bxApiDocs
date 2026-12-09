<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service;

use Bitrix\Bizproc\Activity\Enum\ActivityType;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Access\AccessController;
use Bitrix\Bizproc\Internal\Access\Model\TemplateItem;
use Bitrix\Bizproc\Internal\Access\Model\UserModel;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Service\Container as ServiceContainer;
use Bitrix\Bizproc\Internal\Service\Document\DocumentsResolver;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\Tpl;

/**
 * Single public entry point for workflow-template ACL checks. Every channel (chart editor, template
 * service, classic designer, grid/REST, permissions page) asks this facade instead of the legacy
 * document-type gate.
 *
 * publish dominates edit per template (SDD invariant 1): a holder of "publish" on a template may also
 * edit that template, but not the other way around. The OR lives here and is evaluated per concrete
 * template — never as a global "has any publish" shortcut. The other rights are independent.
 *
 * A null $userId resolves the CURRENT user (never someone else's or an anonymous one). $documentType is
 * reserved for the document-type / owner scope the rule may consume later; the current flat-matrix rule
 * ignores it.
 */
class TemplateAccessService
{
	/** @var array<int, ?Tpl> */
	private array $nodeSettingsTemplates = [];
	/** @var array<string, ?bool> */
	private array $nodeSettingsRights = [];
	/** @var array<string, ?bool> */
	private array $nodesTemplateRights = [];

	public function canAccessTemplates(?int $userId = null): bool
	{
		$controller = $this->controller($userId);

		return $controller->check((string)PermissionDictionary::BIZPROC_TEMPLATE_CREATE)
			|| $controller->check((string)PermissionDictionary::BIZPROC_TEMPLATE_EDIT)
			|| $controller->check((string)PermissionDictionary::BIZPROC_TEMPLATE_PUBLISH);
	}

	/**
	 * Whether the user edits workflow templates at all - the capability, not a permission on a row: the
	 * rights are asked without a template item, so the rule answers "granted with any scope"
	 * {@see \Bitrix\Bizproc\Internal\Access\Rule\BaseRule::checkScope()}.
	 *
	 * The disjunction is the one canEdit() evaluates per template (publish dominates edit), and creation
	 * takes no part in it, which is what tells this capability from canAccessTemplates(). A caller that
	 * holds a concrete template asks canEdit() instead; this one exists for a template no scope can name -
	 * a system template of the catalogue, which has no author either.
	 */
	public function canEditTemplates(?int $userId = null): bool
	{
		$controller = $this->controller($userId);

		return $controller->check((string)PermissionDictionary::BIZPROC_TEMPLATE_EDIT)
			|| $controller->check((string)PermissionDictionary::BIZPROC_TEMPLATE_PUBLISH);
	}

	public function canCreate(?int $userId = null, array $documentType = []): bool
	{
		// CREATE is a scope-less toggler: no template item participates.
		return $this->controller($userId)->check((string)PermissionDictionary::BIZPROC_TEMPLATE_CREATE);
	}

	public function canEdit(int $templateId, ?int $userId = null, array $documentType = []): bool
	{
		return $this->check(PermissionDictionary::BIZPROC_TEMPLATE_EDIT, $templateId, $userId)
			|| $this->check(PermissionDictionary::BIZPROC_TEMPLATE_PUBLISH, $templateId, $userId);
	}

	/**
	 * A storage holding a data view answers to the template owning the view; any other storage stays open.
	 * The owner is not client input, so a since-deleted owner template does not lock its leftover view.
	 */
	public function canEditStorage(int $storageTypeId, ?int $userId = null): bool
	{
		if ($storageTypeId <= 0)
		{
			return true;
		}

		$view = Container::getDataViewRepository()?->getByStorageTypeId($storageTypeId);
		$ownerTemplateId = $view?->getOwnerTemplateId();

		return $ownerTemplateId === null
			|| $ownerTemplateId <= 0
			|| $this->canEdit($ownerTemplateId, $userId)
			|| !Container::getWorkflowTemplateRepository()?->exists($ownerTemplateId);
	}

	/**
	 * Storages of views whose owner template the user may not edit; one right check per distinct owner.
	 *
	 * @return int[]
	 */
	public function getClosedStorageTypeIds(?int $userId = null): array
	{
		if ($this->controller($userId)->isAdmin())
		{
			return [];
		}

		$ownerByStorageTypeId = Container::getDataViewRepository()?->getOwnerTemplateIds() ?? [];

		$ownerIds = [];
		foreach ($ownerByStorageTypeId as $ownerTemplateId)
		{
			$ownerTemplateId = (int)$ownerTemplateId;
			if ($ownerTemplateId > 0)
			{
				$ownerIds[$ownerTemplateId] = $ownerTemplateId;
			}
		}

		if ($ownerIds === [])
		{
			return [];
		}

		$this->warmupAuthorshipForPermission(
			array_values($ownerIds),
			PermissionDictionary::BIZPROC_TEMPLATE_EDIT,
			$userId,
		);

		$lockingOwnerIds = [];
		foreach ($ownerIds as $ownerTemplateId)
		{
			if (!$this->canEdit($ownerTemplateId, $userId))
			{
				$lockingOwnerIds[] = $ownerTemplateId;
			}
		}
		$lockingOwnerIds = array_flip(
			Container::getWorkflowTemplateRepository()?->filterExisting($lockingOwnerIds) ?? [],
		);

		$closedIds = [];
		foreach ($ownerByStorageTypeId as $storageTypeId => $ownerTemplateId)
		{
			if (isset($lockingOwnerIds[(int)$ownerTemplateId]))
			{
				$closedIds[] = (int)$storageTypeId;
			}
		}

		return $closedIds;
	}

	/**
	 * The edit right of a whole set of users on one template - the question a caller holding the set already
	 * asks: the page of candidates of the mention hint, the addressees of one note message. The single entry
	 * point for such a caller, so that a set is answered by the very same canEdit() and never by a second
	 * reading of the matrix beside it.
	 *
	 * A user is answered once however many times the set names them, and an id of zero or below is dropped
	 * rather than resolved to the current user: a set is a set of concrete people. An empty set costs nothing.
	 *
	 * The set is what makes the checks cheap: the access codes of every user of it are read by one query before
	 * the first check instead of a query per user inside them. That prewarm is an optimization and not a gate -
	 * every answer stays the one canEdit() gives on its own, only more expensive - and it is dropped as soon as
	 * the set is answered, exceptions included {@see UserModel::preloadAccessCodes()}.
	 *
	 * @param int[] $userIds
	 * @return array<int, bool> user id => whether that user may edit the template, in the order of the input
	 */
	public function canEditBatch(int $templateId, array $userIds): array
	{
		return $this->checkBatch($templateId, $userIds, $this->canEdit(...));
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, bool>
	 */
	public function canPublishBatch(int $templateId, array $userIds): array
	{
		return $this->checkBatch($templateId, $userIds, $this->canPublish(...));
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, bool>
	 */
	private function checkBatch(int $templateId, array $userIds, callable $check): array
	{
		$askedIds = [];
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$askedIds[$userId] = $userId;
			}
		}

		if (!$askedIds)
		{
			return [];
		}

		$rights = [];
		$this->preloadAccessCodes($askedIds);

		try
		{
			foreach ($askedIds as $userId)
			{
				$rights[$userId] = $check($templateId, $userId);
			}
		}
		finally
		{
			UserModel::forgetPreloadedAccessCodes();
		}

		return $rights;
	}

	/**
	 * @param int[] $userIds
	 */
	private function preloadAccessCodes(array $userIds): void
	{
		$repository = Container::getAccessRepository();
		if ($repository === null)
		{
			return;
		}

		UserModel::preloadAccessCodes($repository->getUserAccessCodes($userIds));
	}

	/**
	 * The right to configure nodes of a Nodes template, a document type of any node included: null - no
	 * template, a system or not a Nodes one, the caller keeps its own check; false - the template is missing,
	 * the user may not edit it, or the foreign document type is not registered; true otherwise. A system
	 * template is no subject of the template rights, so they neither grant nor refuse it.
	 */
	public function canEditNodeSettings(int $templateId, array $documentType = [], ?int $userId = null): ?bool
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$userId ??= $this->currentUserId();
		$key = implode('|', [$templateId, $userId, self::documentTypeKey($documentType)]);

		if (!array_key_exists($key, $this->nodeSettingsRights))
		{
			$this->nodeSettingsRights[$key] = $this->decideNodeSettings($templateId, $documentType, $userId);
		}

		return $this->nodeSettingsRights[$key];
	}

	/**
	 * The rule of canEditNodeSettings() asked about the settings of one activity: the template right answers only
	 * for an activity of the Nodes catalog (a node, a node action, a trigger). Any other activity, an unknown or
	 * an empty type included, is left to the check of the caller (null) wherever the rule would grant it, so the
	 * right on a template never opens the settings of an activity outside that catalog.
	 */
	public function canEditActivityNodeSettings(
		int $templateId,
		string $activityType,
		array $documentType = [],
		?int $userId = null,
	): ?bool
	{
		$right = $this->canEditNodeSettings($templateId, $documentType, $userId);
		if ($right === true && !$this->isNodesCatalogActivity($activityType))
		{
			return null;
		}

		return $right;
	}

	/**
	 * Answered by the description of the one activity: the catalog itself is not built.
	 */
	protected function isNodesCatalogActivity(string $activityType): bool
	{
		if ($activityType === '')
		{
			return false;
		}

		$description = ServiceContainer::instance()->getActivitySearcherService()->searchByCode($activityType);
		if ($description === null)
		{
			return false;
		}

		$types = array_map(static fn($type): string => mb_strtolower(trim((string)$type)), $description->getType());
		$catalogTypes = [ActivityType::NODE->value, ActivityType::NODE_ACTION->value, ActivityType::TRIGGER->value];

		return array_intersect($catalogTypes, $types) !== [];
	}

	/**
	 * The right on a Nodes template itself, no document type involved: null - no template, a missing, system
	 * or non-Nodes one; otherwise whether the user may edit or publish it.
	 */
	public function canEditNodesTemplate(int $templateId, ?int $userId = null): ?bool
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$userId ??= $this->currentUserId();
		$key = $templateId . '|' . $userId;

		if (!array_key_exists($key, $this->nodesTemplateRights))
		{
			$tpl = $this->nodeSettingsTemplate($templateId);
			$this->nodesTemplateRights[$key] =
				$tpl !== null
				&& !self::isSystemTemplate($tpl)
				&& $tpl->getType() === WorkflowTemplateType::Nodes->value
					? $this->canEdit($templateId, $userId, $tpl->getDocumentComplexType())
					: null
			;
		}

		return $this->nodesTemplateRights[$key];
	}

	/**
	 * Registration as a document: the resolver accepts an empty module id, a registered document always has one.
	 */
	protected function isRegisteredDocumentType(array $documentType): bool
	{
		try
		{
			$result = (new DocumentsResolver())->resolveFromPayload(['documentType' => $documentType]);
		}
		catch (\Throwable)
		{
			return false;
		}
		$document = $result->isSuccess() ? ($result->getDocuments()?->documents[0] ?? null) : null;

		return $document !== null && $document->complexDocumentType->moduleId !== '';
	}

	private function decideNodeSettings(int $templateId, array $documentType, int $userId): ?bool
	{
		$tpl = $this->nodeSettingsTemplate($templateId);
		if ($tpl === null)
		{
			return false;
		}

		if (self::isSystemTemplate($tpl) || $tpl->getType() !== WorkflowTemplateType::Nodes->value)
		{
			return null;
		}

		$templateType = $tpl->getDocumentComplexType();
		if (!$this->canEdit($templateId, $userId, $templateType))
		{
			return false;
		}

		return !$documentType
			|| self::documentTypeKey($documentType) === self::documentTypeKey($templateType)
			|| $this->isRegisteredDocumentType($documentType)
		;
	}

	private function nodeSettingsTemplate(int $templateId): ?Tpl
	{
		if (!array_key_exists($templateId, $this->nodeSettingsTemplates))
		{
			$this->nodeSettingsTemplates[$templateId] = WorkflowTemplateTable::query()
				->where('ID', $templateId)
				->setSelect(['ID', 'TYPE', 'SYSTEM_CODE', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
				->setLimit(1)
				->exec()
				->fetchObject()
			;
		}

		return $this->nodeSettingsTemplates[$templateId];
	}

	/**
	 * The ORM reads a NULL system code as an empty string, so an empty code is an ordinary template too.
	 */
	private static function isSystemTemplate(Tpl $tpl): bool
	{
		return (string)$tpl->getSystemCode() !== '';
	}

	private function currentUserId(): int
	{
		global $USER;

		return isset($USER) && $USER instanceof \CUser ? (int)$USER->GetID() : 0;
	}

	private static function documentTypeKey(array $documentType): string
	{
		return implode('|', array_map(strval(...), array_values($documentType)));
	}

	public function canPublish(int $templateId, ?int $userId = null, array $documentType = []): bool
	{
		return $this->check(PermissionDictionary::BIZPROC_TEMPLATE_PUBLISH, $templateId, $userId);
	}

	public function canDelete(int $templateId, ?int $userId = null, array $documentType = []): bool
	{
		return $this->check(PermissionDictionary::BIZPROC_TEMPLATE_DELETE, $templateId, $userId);
	}

	public function canManualStart(int $templateId, ?int $userId = null, array $documentType = []): bool
	{
		return $this->check(PermissionDictionary::BIZPROC_TEMPLATE_MANUAL_START, $templateId, $userId);
	}

	public function canLaunchAiAgent(int $templateId, ?int $userId = null): bool
	{
		return $this->check(PermissionDictionary::BIZPROC_TEMPLATE_AGENT_LAUNCH, $templateId, $userId);
	}

	/**
	 * @param list<int> $templateIds
	 * @return array<int, bool>
	 */
	public function canLaunchAiAgentBatch(array $templateIds, ?int $userId = null): array
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map(intval(...), $templateIds),
			static fn(int $templateId): bool => $templateId > 0,
		)));
		if (!$templateIds)
		{
			return [];
		}

		$controller = $this->controller($userId);
		if ($this->needsAuthorship($controller, PermissionDictionary::BIZPROC_TEMPLATE_AGENT_LAUNCH))
		{
			$controller->agentLaunchAuthorship()->warmup($templateIds);
		}

		$rights = [];
		foreach ($templateIds as $templateId)
		{
			$rights[$templateId] = $this->canLaunchAiAgent($templateId, $userId);
		}

		return $rights;
	}

	public function canDeleteBatch(array $templateIds, ?int $userId = null): array
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map(intval(...), $templateIds),
			static fn(int $templateId): bool => $templateId > 0,
		)));
		if (!$templateIds)
		{
			return [];
		}

		$controller = $this->controller($userId);
		if ($this->needsAuthorship($controller, PermissionDictionary::BIZPROC_TEMPLATE_DELETE))
		{
			$controller->authorship()->warmup($templateIds);
		}

		$rights = [];
		foreach ($templateIds as $templateId)
		{
			$rights[$templateId] = $this->canDelete($templateId, $userId);
		}

		return $rights;
	}

	public function hasAiAgentLaunchAllScope(?int $userId = null): bool
	{
		$controller = $this->controller($userId);
		if ($controller->isAdmin())
		{
			return true;
		}

		$scope = $controller->getUser()->getPermissionMulti(
			(string)PermissionDictionary::BIZPROC_TEMPLATE_AGENT_LAUNCH,
		) ?? [];

		return in_array(PermissionDictionary::VALUE_VARIATION_ALL, $scope, true);
	}

	/**
	 * Whether the user holds the manual start right on at least one template, with no template named: any
	 * scope counts ("all", selected templates, "own" even before the user authors one); "no access" does not.
	 * Answered off the roles alone, so no template row is read.
	 */
	public function canManualStartAny(?int $userId = null): bool
	{
		return $this->controller($userId)->check((string)PermissionDictionary::BIZPROC_TEMPLATE_MANUAL_START);
	}

	public function canManualStartBatch(array $templateIds, ?int $userId = null): array
	{
		$askedIds = [];
		foreach ($templateIds as $templateId)
		{
			$templateId = (int)$templateId;
			if ($templateId > 0)
			{
				$askedIds[$templateId] = $templateId;
			}
		}

		if (!$askedIds)
		{
			return [];
		}

		$this->warmupAuthorshipForPermission(
			$askedIds,
			PermissionDictionary::BIZPROC_TEMPLATE_MANUAL_START,
			$userId,
		);

		$rights = [];
		foreach ($askedIds as $templateId)
		{
			$rights[$templateId] = $this->canManualStart($templateId, $userId);
		}

		return $rights;
	}

	/**
	 * Batch warmup of the authorship predicate for a caller that already holds the whole list of ids (the
	 * bulk delete of the processes grid, a page of the AI-agents grid). A separate method rather than
	 * something inside the checks: the batch cannot be derived from a per-template call. It is an
	 * optimization, not a gate - every check stays correct without it, only more expensive.
	 *
	 * Warms the deletion right, the caller this batch was introduced for. A caller that is about to check
	 * another right asks {@see self::warmupAuthorshipForPermission()} instead: the signature published here
	 * stays as it is, because this facade is an extension point and a method an inheritor overrides cannot
	 * grow a parameter without breaking the load of that inheritor.
	 *
	 * @param array<int, int|string> $templateIds
	 */
	public function warmupAuthorship(array $templateIds, ?int $userId = null): void
	{
		$this->warmupAuthorshipForPermission(
			$templateIds,
			PermissionDictionary::BIZPROC_TEMPLATE_DELETE,
			$userId,
		);
	}

	/**
	 * The same batch for a caller that is about to check $permission rather than the deletion right: the
	 * warmup is skipped whenever the checks ahead cannot reach authorship at all, so a user who never asks
	 * the question pays no query for it {@see self::needsAuthorship()}.
	 *
	 * @param array<int, int|string> $templateIds
	 * @param int $permission One of the multivariables rights of {@see PermissionDictionary}.
	 */
	public function warmupAuthorshipForPermission(
		array $templateIds,
		int $permission,
		?int $userId = null,
	): void
	{
		$controller = $this->controller($userId);
		if (!$this->needsAuthorship($controller, $permission))
		{
			return;
		}

		if ($permission === PermissionDictionary::BIZPROC_TEMPLATE_AGENT_LAUNCH)
		{
			$controller->agentLaunchAuthorship()->warmup($templateIds);
		}
		else
		{
			$controller->authorship()->warmup($templateIds);
		}
	}

	/**
	 * Whether a check of $permission by this user can reach the authorship branch of the rule at all. Read
	 * off the scope the check itself consults ({@see \Bitrix\Bizproc\Internal\Access\Rule\BaseRule::checkScope()}),
	 * so no state of its own is introduced: a portal administrator never gets as far as the scope, an "all"
	 * scope and a scope without the "own" sentinel answer before the authorship branch, and an empty scope
	 * refuses outright. The portal switch needs no reading either - the sentinel is subtracted at the source
	 * of the scope while it is off.
	 *
	 * The edit right is an OR of two scopes here (publish dominates edit), so both are read for it - the same
	 * rule as in canEdit(), never a second copy of it.
	 */
	private function needsAuthorship(AccessController $controller, int $permission): bool
	{
		if ($controller->isAdmin())
		{
			return false;
		}

		/** @var UserModel $user */
		$user = $controller->getUser();

		foreach ($this->scopesOfCheck($permission) as $permissionId)
		{
			$scope = $user->getPermissionMulti((string)$permissionId) ?? [];

			// strictly, exactly as the rule compares: a scope value is an int by the contract of the layout
			if (
				in_array(PermissionDictionary::VALUE_VARIATION_OWN, $scope, true)
				&& !in_array(PermissionDictionary::VALUE_VARIATION_ALL, $scope, true)
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Rights a check of $permission consults, in the order it consults them: one right per check, except the
	 * edit one, which canEdit() answers as "edit OR publish".
	 *
	 * @return list<int>
	 */
	private function scopesOfCheck(int $permission): array
	{
		return $permission === PermissionDictionary::BIZPROC_TEMPLATE_EDIT
			? [PermissionDictionary::BIZPROC_TEMPLATE_EDIT, PermissionDictionary::BIZPROC_TEMPLATE_PUBLISH]
			: [$permission]
		;
	}

	public function canConfigureRights(?int $userId = null): bool
	{
		// CONFIGURE_RIGHTS is a scope-less toggler: holding it (or being an admin) grants full access to the
		// rights configuration (any right, every role, every template). No template item participates.
		return $this->controller($userId)->check((string)PermissionDictionary::BIZPROC_TEMPLATE_CONFIGURE_RIGHTS);
	}

	private function check(int $permission, int $templateId, ?int $userId): bool
	{
		return $this->controller($userId)->check((string)$permission, new TemplateItem($templateId));
	}

	protected function controller(?int $userId): AccessController
	{
		return $userId === null
			? AccessController::getCurrent()
			: AccessController::getInstance($userId);
	}
}
