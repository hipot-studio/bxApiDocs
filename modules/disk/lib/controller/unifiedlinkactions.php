<?php
declare(strict_types=1);

namespace Bitrix\Disk\Controller;

use Bitrix\Disk;
use Bitrix\Disk\Controller\DataProviders\ChildrenDataProvider;
use Bitrix\Disk\Controller\DataProviders\FolderInfoDataProvider;
use Bitrix\Disk\Controller\ActionFilter\RequiredParameter;
use Bitrix\Disk\Internal\Command\BaseObject\AddSubFolderCommand;
use Bitrix\Disk\Internal\Command\BaseObject\CreateByContentCommand;
use Bitrix\Disk\Internal\Service\HtmlViewerPolicy;
use Bitrix\Disk\Internal\Service\UnifiedLink\BaseObjectResolver;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkArchiveService;
use Bitrix\Disk\Internals\Engine\ActionFilter\CheckUnifiedArchiveSignature;
use Bitrix\Disk\Internals\Engine\ActionFilter\CheckReadPermission;
use Bitrix\Disk\Infrastructure\Controller\UnifiedLink\ActionFilter\DirectOnlyCollectionReadAccessChecker;
use Bitrix\Disk\Infrastructure\Controller\UnifiedLink\ActionFilter\UnifiedLinkAccessChecker;
use Bitrix\Disk\Infrastructure\Controller\UnifiedLink\ActionFilter\UnifiedLinkBulkAccessChecker;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;
use Bitrix\Disk\Internal\Service\Audit\AuditBulkOperation;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessResult;
use Bitrix\Disk\Public\Command\ExternalLink\ValidatePassword\ExternalLinkValidatePasswordCommand;
use Bitrix\Disk\Storage;
use Bitrix\Disk\Type\ObjectCollection;
use Bitrix\Disk\ZipNginx\Archive;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Command\Exception\CommandException;
use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\DI\Exception\CircularDependencyException;
use Bitrix\Main\DI\Exception\ServiceNotFoundException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\Request;
use Bitrix\Main\SystemException;
use Bitrix\Main\UI\PageNavigation;

class UnifiedLinkActions extends BaseObject
{
	private UnifiedLinkAccessService $unifiedLinkAccessService;
	private UnifiedLinkArchiveService $unifiedLinkArchiveService;
	private Disk\RightsManager $rightsManager;
	private RequiredParameter $requiredParameterFilter;
	private RequiredParameter $requiredParentFolderParameterFilter;
	private array $checkers = [];

	public function __construct(?Request $request = null)
	{
		$serviceLocator = ServiceLocator::getInstance();
		$this->unifiedLinkAccessService = $serviceLocator->get(UnifiedLinkAccessService::class);
		$this->unifiedLinkArchiveService = $serviceLocator->get(UnifiedLinkArchiveService::class);
		$this->rightsManager = new Disk\RightsManager();

		$this->requiredParentFolderParameterFilter = new RequiredParameter(
			argumentName: 'parentFolder',
			return404page: false,
		);

		parent::__construct($request);

		$this->requiredParameterFilter = new RequiredParameter('baseObject', false);
	}

	protected function getDefaultPreFilters(): array
	{
		$defaultPreFilters = parent::getDefaultPreFilters();

		$notCheckReadPermission = static fn($preFilter) => !$preFilter instanceof CheckReadPermission;

		$defaultPreFilters = array_filter($defaultPreFilters, $notCheckReadPermission);

		$defaultPreFilters[] = $this->requiredParameterFilter;

		return $defaultPreFilters;
	}

	protected function getDefaultPostFilters(): array
	{
		$defaultPostFilters = parent::getDefaultPostFilters();

		$defaultPostFilters[] = $this->requiredParameterFilter;

		return $defaultPostFilters;
	}

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();

		$readAccessChecker = new UnifiedLinkAccessChecker(
			targetAccessLevel: UnifiedLinkAccessLevel::Read,
			argumentName: 'baseObject',
			shouldReturn403: false,
		);

		$editAccessChecker = new UnifiedLinkAccessChecker(
			targetAccessLevel: UnifiedLinkAccessLevel::Edit,
			argumentName: 'baseObject',
		);

		// Trash, move, rename and add are not given by the level of the unified link by default.
		$structuralEditAccessChecker = new UnifiedLinkAccessChecker(
			targetAccessLevel: UnifiedLinkAccessLevel::Edit,
			argumentName: 'baseObject',
			structural: true,
		);

		$readCollectionAccessChecker = new UnifiedLinkAccessChecker(
			targetAccessLevel: UnifiedLinkAccessLevel::Read,
			argumentName: 'baseObject',
			shouldReturn403: false,
			shouldCheckAll: true,
		);

		$readBulkAccessChecker = new UnifiedLinkBulkAccessChecker(
			targetAccessLevel: UnifiedLinkAccessLevel::Read,
		);

		$readCollectionBulkAccessChecker = new UnifiedLinkBulkAccessChecker(
			targetAccessLevel: UnifiedLinkAccessLevel::Read,
		);

		$directOnlyCollectionReadAccessChecker = new DirectOnlyCollectionReadAccessChecker(
			bulkAccessChecker: $readCollectionBulkAccessChecker,
		);

		$allCheckers = [
			'single' => [
				UnifiedLinkAccessLevel::Read->value => $readAccessChecker,
				UnifiedLinkAccessLevel::Edit->value => $editAccessChecker,
			],
			'singleCheckAllSource' => [
				UnifiedLinkAccessLevel::Read->value => $readCollectionAccessChecker,
			],
			'bulk' => [
				UnifiedLinkAccessLevel::Read->value => $readBulkAccessChecker,
			],
			'bulkCheckAllSource' => [
				UnifiedLinkAccessLevel::Read->value => $readCollectionBulkAccessChecker,
			],
		];

		$actionsToOperations = [
			'single' => [
				'addSubFolder' => Disk\RightsManager::OP_ADD,
				'createFileByContent' => Disk\RightsManager::OP_ADD,
				'getWithRights' => Disk\RightsManager::OP_READ,
				'markDeleted' => Disk\RightsManager::OP_DELETE,
				'copyTo' => Disk\RightsManager::OP_READ,
				'move' => Disk\RightsManager::OP_DELETE,
				'rename' => Disk\RightsManager::OP_EDIT,
				'restore' => Disk\RightsManager::OP_DELETE,
				'restoreFromVersion' => Disk\RightsManager::OP_EDIT,
				'deleteVersion' => Disk\RightsManager::OP_EDIT,
			],
			'singleCheckAllSource' => [
				'getChildren' => Disk\RightsManager::OP_READ,
				'getFolderInfo' => Disk\RightsManager::OP_READ,
			],
			'bulk' => [
				'moveCollection' => Disk\RightsManager::OP_READ,
				// Parent folder is only a list context here; delete permission is checked per object in the action.
				'markDeletedCollection' => Disk\RightsManager::OP_READ,
			],
			'bulkCheckAllSource' => [
				'checkFileLimit' => Disk\RightsManager::OP_READ,
				'getArchiveLink' => Disk\RightsManager::OP_READ,
				'getFolderArchiveLink' => Disk\RightsManager::OP_READ,
				'downloadArchive' => Disk\RightsManager::OP_READ,
				'copyCollection' => Disk\RightsManager::OP_READ,
			],
		];

		$this->checkers = [];

		foreach ($actionsToOperations as $type => $actions)
		{
			foreach ($actions as $action => $right)
			{
				$minLevel = $this->rightsManager->getMinUnifiedLinkAccessLevelByOperation($right);
				$this->checkers[$action] = $allCheckers[$type][$minLevel->value];
			}
		}

		$actionsWithStructuralCheck = [
			'addSubFolder',
			'createFileByContent',
			'markDeleted',
			'move',
			'rename',
			// The history of a file is not given by the level by default either.
			'restoreFromVersion',
			'deleteVersion',
		];

		foreach ($actionsWithStructuralCheck as $action)
		{
			if ($this->checkers[$action] === $editAccessChecker)
			{
				$this->checkers[$action] = $structuralEditAccessChecker;
			}
		}

		$configureActions['markDeleted'] = [
			'+prefilters' => [
				$this->checkers['markDeleted'],
			],
		];
		$configureActions['rename'] = [
			'+prefilters' => [
				$this->checkers['rename'],
			],
		];
		$configureActions['restoreFromVersion'] = [
			'+prefilters' => [
				$this->checkers['restoreFromVersion'],
			],
		];
		$configureActions['deleteVersion'] = [
			'+prefilters' => [
				$this->checkers['deleteVersion'],
			],
		];
		$configureActions['copyTo'] = [
			'+prefilters' => [
				$this->checkers['copyTo'],
			],
		];
		$configureActions['move'] = [
			'+prefilters' => [
				$this->checkers['move'],
			],
		];
		$configureActions['getExternalLink'] = [
			'+prefilters' => [
				$editAccessChecker,
			],
		];
		$configureActions['generateExternalLink'] = [
			'+prefilters' => [
				$editAccessChecker,
			],
		];
		$configureActions['disableExternalLink'] = [
			'+prefilters' => [
				$editAccessChecker,
			],
		];
		$configureActions['get'] = [
			'+prefilters' => [
				$readAccessChecker,
			],
		];
		$configureActions['getWithRights'] = [
			'+prefilters' => [
				$this->checkers['getWithRights'],
			],
		];
		$configureActions['getChildren'] = [
			'+prefilters' => [
				$this->checkers['getChildren'],
			],
		];
		$configureActions['getFolderInfo'] = [
			'+prefilters' => [
				$this->checkers['getFolderInfo'],
			],
		];
		$configureActions['addSubFolder'] = [
			'+prefilters' => [
				$this->checkers['addSubFolder'],
			],
		];
		$configureActions['createFileByContent'] = [
			'+prefilters' => [
				$this->checkers['createFileByContent'],
			],
		];
		$configureActions['checkFileLimit'] = [
			'-prefilters' => [
				RequiredParameter::class,
			],
			'+prefilters' => [
				$this->requiredParentFolderParameterFilter,
				$this->checkers['checkFileLimit'],
				$directOnlyCollectionReadAccessChecker,
			],
		];
		$configureActions['getArchiveLink'] = [
			'-prefilters' => [
				RequiredParameter::class,
			],
			'+prefilters' => [
				$this->requiredParentFolderParameterFilter,
				$this->checkers['getArchiveLink'],
			],
		];
		$configureActions['getFolderArchiveLink'] = [
			'-prefilters' => [
				RequiredParameter::class,
			],
			'+prefilters' => [
				$this->requiredParentFolderParameterFilter,
				$this->checkers['getFolderArchiveLink'],
			],
		];
		$configureActions['downloadArchive'] = [
			'-prefilters' => [
				RequiredParameter::class,
				ActionFilter\Csrf::class,
				ActionFilter\Authentication::class,
			],
			'+prefilters' => [
				new ActionFilter\Authentication(true),
				new Disk\Internals\Engine\ActionFilter\HumanReadableError(),
				$this->requiredParentFolderParameterFilter,
				$this->checkers['downloadArchive'],
				$directOnlyCollectionReadAccessChecker,
				new CheckUnifiedArchiveSignature(),
				new ActionFilter\CloseSession(),
			],
		];
		$configureActions['markDeletedCollection'] = [
			'-prefilters' => [
				RequiredParameter::class,
			],
			'+prefilters' => [
				$this->requiredParentFolderParameterFilter,
				$this->checkers['markDeletedCollection'],
			],
		];
		$configureActions['copyCollection'] = [
			'-prefilters' => [
				RequiredParameter::class,
			],
			'+prefilters' => [
				$this->requiredParentFolderParameterFilter,
				$this->checkers['copyCollection'],
				$directOnlyCollectionReadAccessChecker,
			],
		];
		$configureActions['moveCollection'] = [
			'-prefilters' => [
				RequiredParameter::class,
			],
			'+prefilters' => [
				$this->requiredParentFolderParameterFilter,
				$this->checkers['moveCollection'],
			],
		];
		$configureActions['restoreCollection'] = [
			'-prefilters' => [
				RequiredParameter::class,
			],
		];

		return $configureActions;
	}

	/**
	 * @throws BinderArgumentException
	 */
	protected function processBeforeAction(Action $action)
	{
		if (!$this->keepsShortLinkSource())
		{
			$this->addError(new Error('Access denied.', 'ACCESS_DENIED'));

			return false;
		}

		return parent::processBeforeAction($action);
	}

	/**
	 * A request of a short opening names its code, and the opening is resolved and checked again before the
	 * action: the object, the revision and the attachment of the request must be those of its source. The
	 * operation it names is a closed set, a mode transition belongs to an employee, and a continuation carries
	 * no mode of its own to raise. Nothing of the opening is kept between requests, so tabs stay apart.
	 */
	private function keepsShortLinkSource(): bool
	{
		$code = $this->request->get(ShortLink::PARAM_CODE);
		if ($code === null)
		{
			return true;
		}

		$uniqueCode = $this->request->get('uniqueCode');
		if (!is_string($uniqueCode) || $uniqueCode === '')
		{
			return false;
		}

		$opening = is_string($code) ? ShortLinkOpening::resolve($code) : null;
		if ($opening === null)
		{
			return false;
		}

		$operation = $this->request->get(ShortLink::PARAM_OPERATION);
		$requestedMode = $this->request->get(ShortLink::PARAM_REQUESTED_MODE);
		if (
			($operation !== null && !in_array($operation, [
				ShortLink::OPERATION_CONTINUE,
				ShortLink::OPERATION_MODE_TRANSITION,
			], true))
			|| (
				$requestedMode !== null
				&& !in_array($requestedMode, [ShortLink::MODE_VIEW, ShortLink::MODE_EDIT], true)
			)
			|| ($operation === ShortLink::OPERATION_MODE_TRANSITION && (int)$this->getCurrentUser()?->getId() <= 0)
		)
		{
			return false;
		}

		$baseObject = Disk\BaseObject::loadByUniqueCode($uniqueCode);

		return $baseObject instanceof Disk\BaseObject
			&& (int)$baseObject->getRealObjectId() === (int)$opening->getFile()->getRealObjectId()
			&& (int)$this->request->get('versionId') === (int)$opening->getVersion()?->getId()
			&& (int)$this->request->get('attachedObjectId') <= 0
		;
	}

	public function getAutoWiredParameters(): array
	{
		return [
			new ExactParameter(
				Disk\BaseObject::class,
				'baseObject',
				function ($className, string $uniqueCode): ?Disk\BaseObject {
					return $uniqueCode === '' ? null : Disk\BaseObject::loadByUniqueCode($uniqueCode);
				},
			),
			new ExactParameter(
				Disk\Folder::class,
				'parentFolder',
				function ($className, string $uniqueCode): ?Disk\Folder {
					return Disk\Folder::loadByUniqueCode($uniqueCode);
				},
			),
			new ExactParameter(
				Disk\Type\ObjectCollection::class,
				'unifiedObjectCollection',
				function ($className, array $uniqueCodes): Disk\Type\ObjectCollection {
					return $this->resolveUnifiedObjectCollection($uniqueCodes);
				},
			),
			new ExactParameter(
				Disk\Storage::class,
				'storage',
				function ($className, int $storageId): ?Disk\Storage {
					return Disk\Storage::loadById($storageId);
				},
			),
		];
	}

	/**
	 * @throws BinderArgumentException
	 */
	protected function resolveUnifiedObjectCollection(array $uniqueCodes): Disk\Type\ObjectCollection
	{
		$normalizedUniqueCodes = [];

		foreach ($uniqueCodes as $uniqueCode)
		{
			if (!is_string($uniqueCode) || $uniqueCode === '')
			{
				throw new BinderArgumentException(
					'Invalid unique code in unified object collection.',
					'unifiedObjectCollection',
					[
						new Error(
							'Invalid unique code in unified object collection.',
							'INVALID_UNIFIED_OBJECT_COLLECTION',
						),
					],
				);
			}

			$normalizedUniqueCodes[$uniqueCode] = $uniqueCode;
		}

		$unifiedObjectCollection = Disk\Type\ObjectCollection::createByUniqueCodes(...array_values($normalizedUniqueCodes));

		if (count($unifiedObjectCollection->toArray()) !== count($normalizedUniqueCodes))
		{
			throw new BinderArgumentException(
				'Could not resolve unified object collection.',
				'unifiedObjectCollection',
				[
					new Error(
						'Could not resolve unified object collection.',
						'COULD_NOT_RESOLVE_UNIFIED_OBJECT_COLLECTION',
					),
				],
			);
		}

		return $unifiedObjectCollection;
	}

	/**
	 * @param Disk\Folder|null $parentFolder need here for check permissions
	 * @param Disk\Type\ObjectCollection $unifiedObjectCollection
	 * @param CurrentUser $currentUser
	 * @return array|null
	 */
	public function checkFileLimitAction(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
		CurrentUser $currentUser,
	): ?array
	{
		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();

		if (!is_bool($shouldCheckUnifiedLink))
		{
			return null;
		}

		return [
			'isFileLimitExceeded' => $this->unifiedLinkArchiveService->isFileLimitExceeded(
				objectCollection: $unifiedObjectCollection,
				userId: (int)$currentUser->getId(),
				shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
			),
		];
	}

	/**
	 * @param Disk\Folder|null $parentFolder need here for check permissions
	 * @param Disk\Type\ObjectCollection $unifiedObjectCollection
	 * @return array
	 * @throws ArgumentTypeException
	 */
	public function getArchiveLinkAction(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
	): array
	{
		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();

		if (!is_bool($shouldCheckUnifiedLink))
		{
			return [];
		}

		$verdict = $this->canDownloadArchiveObjects(
			parentFolder: $parentFolder,
			unifiedObjectCollection: $unifiedObjectCollection,
			currentUser: CurrentUser::get(),
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
		);
		if (!$verdict?->allowed)
		{
			return [];
		}

		$uri = $this->getActionUri(
			actionName: 'downloadArchive',
			params: $this->unifiedLinkArchiveService->getSignedArchiveParameters(
				$parentFolder,
				$unifiedObjectCollection,
			),
		);

		return [
			'downloadArchiveUri' => $uri,
			'skippedCount' => $verdict->skippedFileCount,
		];
	}

	/**
	 * @param Disk\Folder|null $parentFolder need here for check permissions
	 * @param Disk\Type\ObjectCollection $unifiedObjectCollection
	 * @return array|null
	 * @throws ArgumentTypeException
	 */
	public function getFolderArchiveLinkAction(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
	): ?array
	{
		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();

		if (!is_bool($shouldCheckUnifiedLink))
		{
			return null;
		}

		$objects = $unifiedObjectCollection->toArray();
		$object = $objects[0] ?? null;

		if (count($objects) !== 1 || !$object instanceof Disk\Folder)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$verdict = $this->canDownloadArchiveObjects(
			parentFolder: $parentFolder,
			unifiedObjectCollection: $unifiedObjectCollection,
			currentUser: CurrentUser::get(),
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
		);
		if (!$verdict?->allowed)
		{
			return null;
		}

		$uri = $this->getActionUri(
			actionName: 'downloadArchive',
			params: $this->unifiedLinkArchiveService->getSignedArchiveParameters(
				parentFolder: $parentFolder,
				objectCollection: $unifiedObjectCollection,
				skipRootFolder: true,
			),
		);

		return [
			'downloadArchiveUri' => $uri,
			'skippedCount' => $verdict->skippedFileCount,
		];
	}

	/**
	 * @param Disk\Folder|null $parentFolder need here for check permissions
	 * @param Disk\Type\ObjectCollection $unifiedObjectCollection
	 * @param CurrentUser $currentUser
	 * @param bool $skipRootFolder
	 * @return Archive|null
	 */
	public function downloadArchiveAction(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
		CurrentUser $currentUser,
		bool $skipRootFolder = false,
	): ?Archive
	{
		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();

		if (!is_bool($shouldCheckUnifiedLink))
		{
			return null;
		}

		$securityContext = null;
		$verdict = $this->canDownloadArchiveObjects(
			parentFolder: $parentFolder,
			unifiedObjectCollection: $unifiedObjectCollection,
			currentUser: $currentUser,
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
			securityContext: $securityContext,
		);
		if (!$verdict?->allowed)
		{
			return null;
		}

		return $this->unifiedLinkArchiveService->createArchive(
			objectCollection: $unifiedObjectCollection,
			userId: (int)$currentUser->getId(),
			skipRootFolder: $skipRootFolder,
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
			securityContext: $securityContext,
		);
	}

	/**
	 * @param Disk\Folder|null $parentFolder need here for check permissions
	 * @param Disk\Type\ObjectCollection $unifiedObjectCollection
	 * @return array
	 */
	public function markDeletedCollectionAction(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
	): array
	{
		$currentUserId = (int)$this->getCurrentUser()->getId();
		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();

		if (!is_bool($shouldCheckUnifiedLink))
		{
			return [
				'markedDeletedObjectIds' => [],
			];
		}

		$securityContext = $this->preloadUnifiedLinkAccessForCollection(
			parentFolder: $parentFolder,
			unifiedObjectCollection: $unifiedObjectCollection,
			userId: $currentUserId,
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
		);

		if (!$securityContext)
		{
			return [
				'markedDeletedObjectIds' => [],
			];
		}

		return AuditBulkOperation::run(
			AuditEventCode::BulkMarkedDeleted,
			$currentUserId,
			function (AuditBulkOperation $audit) use (
				$parentFolder,
				$unifiedObjectCollection,
				$securityContext,
				$currentUserId,
			): array {
				$storage = $parentFolder?->getStorage();
				$markedDeletedObjectIds = [];
				foreach ($unifiedObjectCollection as $object)
				{
					if ($object->isDeleted())
					{
						continue;
					}

					if (!$object->canMarkDeleted($securityContext))
					{
						$this->addError(
							new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')),
						);

						continue;
					}

					if (!$object->markDeleted($currentUserId))
					{
						$this->errorCollection->add($object->getErrors());

						continue;
					}

					$markedDeletedObjectIds[] = $object->getId();
					$audit->addCompletedObjects(storage: $storage);
				}

				return ['markedDeletedObjectIds' => $markedDeletedObjectIds];
			},
		);
	}

	protected function preloadUnifiedLinkAccessForCollection(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
		int $userId,
		bool $shouldCheckUnifiedLink,
		bool $shouldPreloadDownloadAccess = false,
	): ?Disk\Security\SecurityContext
	{
		if (!$parentFolder)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$storage = $parentFolder->getStorage();

		if (!$storage)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$securityContext = $storage->getSecurityContext(
			user: $userId,
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
		);

		$parentFolder->preloadOperationsForSpecifiedObjects(
			ids: $unifiedObjectCollection->getIds(),
			securityContext: $securityContext,
			shouldPreloadDownloadAccess: $shouldPreloadDownloadAccess,
		);

		return $securityContext;
	}

	/**
	 * @param Disk\Folder|null $parentFolder need here for check permissions
	 * @param Disk\Type\ObjectCollection $unifiedObjectCollection
	 * @param int $targetFolderId
	 * @param CurrentUser $currentUser
	 * @return array|null
	 * @throws SystemException
	 */
	public function copyCollectionAction(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
		int $targetFolderId,
		CurrentUser $currentUser,
	): ?array
	{
		$targetFolder = $this->getTargetFolder($targetFolderId, $currentUser);

		if (!$targetFolder)
		{
			return null;
		}

		$userId = (int)$currentUser->getId();

		return AuditBulkOperation::run(
			AuditEventCode::BulkCopied,
			$userId,
			function (AuditBulkOperation $audit) use ($unifiedObjectCollection, $targetFolder, $userId): array {
				$copiedObjectIds = [];
				foreach ($unifiedObjectCollection as $object)
				{
					if (!$this->canCopyTo($object, $userId))
					{
						$this->addError(
							new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')),
						);

						continue;
					}

					$copiedObject = $this->copyObjectToFolder($object, $targetFolder, $userId);
					if ($copiedObject)
					{
						$copiedObjectIds[] = $copiedObject->getId();
						$audit->addCompletedObjects();
					}
				}

				return ['copiedObjectIds' => $copiedObjectIds];
			},
			(int)$targetFolder->getRealObjectId(),
		);
	}

	public function copyToAction(
		?Disk\BaseObject $baseObject,
		int $targetFolderId,
		CurrentUser $currentUser,
	): ?array
	{
		if (!$baseObject)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$userId = (int)$currentUser->getId();
		if (!$this->canCopyTo($baseObject, $userId))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$targetFolder = $this->getTargetFolder($targetFolderId, $currentUser);

		if (!$targetFolder)
		{
			return null;
		}

		$copiedObject = $this->copyObjectToFolder($baseObject, $targetFolder, $userId);

		if (!$copiedObject)
		{
			return null;
		}

		return $this->get($copiedObject);
	}

	private function canCopyTo(Disk\BaseObject $baseObject, int $userId): bool
	{
		$securityContext = $baseObject->getStorage()?->getSecurityContext(
			user: $userId,
			shouldCheckUnifiedLink: true,
		);

		return $securityContext instanceof Disk\Security\SecurityContext
			&& $baseObject->canDownload($securityContext);
	}

	/**
	 * @param Disk\Folder|null $parentFolder need here for check permissions
	 * @param Disk\Type\ObjectCollection $unifiedObjectCollection
	 * @param int $targetFolderId
	 * @param CurrentUser $currentUser
	 * @return array|null
	 */
	public function moveCollectionAction(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
		int $targetFolderId,
		CurrentUser $currentUser,
	): ?array
	{
		$targetFolder = $this->getTargetFolder(
			targetFolderId: $targetFolderId,
			currentUser: $currentUser,
			shouldCheckCommonStorage: true,
		);

		if (!$targetFolder)
		{
			return null;
		}

		$userId = (int)$currentUser->getId();
		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();

		if (!is_bool($shouldCheckUnifiedLink))
		{
			return null;
		}

		$securityContext = $this->preloadUnifiedLinkAccessForCollection(
			parentFolder: $parentFolder,
			unifiedObjectCollection: $unifiedObjectCollection,
			userId: $userId,
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
		);

		if (!$securityContext)
		{
			return null;
		}

		return AuditBulkOperation::run(
			AuditEventCode::BulkMoved,
			$userId,
			function (AuditBulkOperation $audit) use (
				$unifiedObjectCollection,
				$securityContext,
				$targetFolder,
				$userId,
			): array {
				$movedObjectIds = [];
				$skippedObjectIds = [];
				$delayedErrors = [];

				foreach ($unifiedObjectCollection as $object)
				{
					if (!$object->canMove($securityContext, $targetFolder))
					{
						$skippedObjectIds[] = $object->getId();
						$delayedErrors[] = new Error(
							Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED'),
						);

						continue;
					}

					$sourceParentId = (int)$object->getParentId();
					$movedObject = $object->moveTo($targetFolder, $userId, true);
					if (!$movedObject)
					{
						$skippedObjectIds[] = $object->getId();
						foreach ($object->getErrors() as $error)
						{
							$delayedErrors[] = $error;
						}

						continue;
					}

					$movedObjectIds[] = $movedObject->getId();
					if ($sourceParentId !== (int)$movedObject->getParentId())
					{
						$audit->addCompletedObjects();
					}
				}

				if (empty($movedObjectIds))
				{
					foreach ($delayedErrors as $error)
					{
						$this->addError($error);
					}
				}

				return [
					'movedObjectIds' => $movedObjectIds,
					'skippedObjectIds' => $skippedObjectIds,
				];
			},
			(int)$targetFolder->getRealObjectId(),
		);
	}

	public function moveAction(
		?Disk\BaseObject $baseObject,
		int $targetFolderId,
		CurrentUser $currentUser,
	): ?array
	{
		if (!$baseObject)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$targetFolder = $this->getTargetFolder(
			targetFolderId: $targetFolderId,
			currentUser: $currentUser,
			shouldCheckCommonStorage: true,
		);

		if (!$targetFolder)
		{
			return null;
		}

		$userId = (int)$currentUser->getId();

		$securityContext = $baseObject->getStorage()?->getSecurityContext(
			user: $userId,
			shouldCheckUnifiedLink: true,
		);

		if (!$securityContext || !$baseObject->canMove($securityContext, $targetFolder))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$movedObject = $baseObject->moveTo($targetFolder, $userId, true);

		if (!$movedObject)
		{
			$this->errorCollection->add($baseObject->getErrors());

			return null;
		}

		return $this->get($movedObject);
	}

	protected function getTargetFolder(
		int $targetFolderId,
		CurrentUser $currentUser,
		bool $shouldCheckCommonStorage = false,
	): ?Disk\Folder
	{
		$targetFolder = Disk\Folder::loadById($targetFolderId, ['STORAGE']);

		if (!$targetFolder)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$targetStorage = $targetFolder->getStorage();

		if (!$targetStorage)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		if ($shouldCheckCommonStorage && $this->shouldBeBlockMove($targetStorage))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$securityContext = $targetStorage->getSecurityContext((int)$currentUser->getId());

		if (!$targetFolder->canAdd($securityContext))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		return $targetFolder;
	}

	protected function shouldBeBlockMove(Disk\Storage $storage): bool
	{
		$proxyType = $storage->getProxyType();

		if (!($proxyType instanceof Disk\ProxyType\Common))
		{
			return false;
		}

		return !Disk\Integration\Bitrix24Manager::isFeatureEnabled('disk_common_storage');
	}

	/**
	 * What is under a folder is reached by the unified link only when the folder itself is: for the one
	 * who reads it by the rights, those rights keep closed what is closed inside it.
	 */
	private function copyByUnifiedLinkAccess(
		Disk\BaseObject $object,
		Disk\Folder $targetFolder,
		int $userId,
	): ?Disk\BaseObject
	{
		if ($object instanceof Disk\Folder)
		{
			$storage = $object->getStorage();
			$plainContext = $storage?->getSecurityContext($userId);
			$readContext = $plainContext && $object->canRead($plainContext)
				? $plainContext
				: $storage?->getSecurityContext($userId, true)
			;

			return $object->copyTo($targetFolder, $userId, true, $readContext);
		}

		return $object->copyTo($targetFolder, $userId, true);
	}

	protected function copyObjectToFolder(
		Disk\BaseObject $object,
		Disk\Folder $targetFolder,
		int $userId,
	): ?Disk\BaseObject
	{
		if ($object->isLink())
		{
			$newCopy = $this->copyByUnifiedLinkAccess($object->getRealObject(), $targetFolder, $userId);

			$newCopy?->rename($object->getName(), true);
		}
		else
		{
			$newCopy = $this->copyByUnifiedLinkAccess($object, $targetFolder, $userId);
		}

		if (!$newCopy)
		{
			$this->errorCollection->add($object->getErrors());

			return null;
		}

		return $newCopy;
	}

	/**
	 * @param Disk\BaseObject|null $baseObject
	 * @return void
	 */
	public function markDeletedAction(?Disk\BaseObject $baseObject): void
	{
		$this->markDeleted($baseObject, true);
	}

	public function getChildrenAction(
		?Disk\BaseObject $baseObject,
		CurrentUser $currentUser,
		string $search = null,
		string $searchScope = 'currentFolder',
		bool $showRights = true,
		array $context = [],
		array $order = [],
		PageNavigation $pageNavigation = null,
	): ?array
	{
		if (!$baseObject instanceof Disk\Folder)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();

		if (!is_bool($shouldCheckUnifiedLink))
		{
			return null;
		}

		$childrenDataProvider = new ChildrenDataProvider();

		$result = $childrenDataProvider->getChildren(
			folder: $baseObject,
			currentUser: $currentUser,
			search: $search,
			searchScope: $searchScope,
			showRights: $showRights,
			context: $context,
			order: $order,
			pageNavigation: $pageNavigation,
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
		);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result->getData();

		$response = [
			'folderId' => (int)$baseObject->getId(),
			'items' => $data['children'] ?? [],
			'total' => $data['total'] ?? 0,
		];

		if ($showRights)
		{
			$rights = $this->getCurrentFolderRights($baseObject, $currentUser, $shouldCheckUnifiedLink);

			if ($rights === null)
			{
				return null;
			}

			$response['currentFolderRights'] = $rights;
		}

		return $response;
	}

	public function getFolderInfoAction(?Disk\BaseObject $baseObject, CurrentUser $currentUser): ?array
	{
		if (!$baseObject instanceof Disk\Folder)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLinkForCurrentCollectionAction();
		if (!is_bool($shouldCheckUnifiedLink))
		{
			return null;
		}

		$result = $this->createFolderInfoDataProvider()->getInfo(
			folder: $baseObject,
			currentUser: $currentUser,
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result->getData();
		$directFilesSize = $data['directFilesSize'];

		return [
			'name' => $baseObject->getName(),
			'directFilesSize' => $directFilesSize,
			'directFilesSizeFormatted' => \CFile::formatSize($directFilesSize),
			'directFilesCount' => $data['directFilesCount'],
			'directFoldersCount' => $data['directFoldersCount'],
		];
	}

	protected function createFolderInfoDataProvider(): FolderInfoDataProvider
	{
		return new FolderInfoDataProvider();
	}

	protected function shouldCheckUnifiedLinkForCurrentCollectionAction(): ?bool
	{
		$checker = $this->checkers[$this->getCurrentAction()->getName()] ?? null;

		if (!$checker instanceof UnifiedLinkAccessChecker && !$checker instanceof UnifiedLinkBulkAccessChecker)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$accessResult = $checker->getAccessResult();

		if (!$accessResult instanceof UnifiedLinkAccessResult)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		return !$accessResult->isOnlyPermissionSystemAccess();
	}

	protected function canDownloadArchiveObjects(
		?Disk\Folder $parentFolder,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
		CurrentUser $currentUser,
		bool $shouldCheckUnifiedLink,
		bool $shouldCheckDescendants = true,
		?Disk\Security\SecurityContext &$securityContext = null,
	): ?Disk\Internal\Service\Archive\ArchiveDownloadVerdict
	{
		$securityContext = $this->preloadUnifiedLinkAccessForCollection(
			parentFolder: $parentFolder,
			unifiedObjectCollection: $unifiedObjectCollection,
			userId: (int)$currentUser->getId(),
			shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
			shouldPreloadDownloadAccess: true,
		);

		if (!$securityContext)
		{
			return null;
		}

		$resolvedSecurityContext = $securityContext;
		$verdict = $this->getArchiveDownloadAccessChecker()->inspectObjects(
			objects: $unifiedObjectCollection->toArray(),
			securityContextResolver: static fn(Disk\BaseObject $object) => $resolvedSecurityContext,
			shouldCheckDescendants: $shouldCheckDescendants,
			shouldUseRightsCheck: !$shouldCheckUnifiedLink,
			shouldFollowFolderLinks: !$shouldCheckUnifiedLink,
			shouldPreloadSelectedObjects: false,
		);

		if (!$verdict->allowed)
		{
			$this->addError(
				$verdict->getError()
				?? new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED'))
			);
		}

		return $verdict;
	}

	protected function getArchiveDownloadAccessChecker(): Disk\Internal\Service\Archive\ArchiveDownloadAccessChecker
	{
		return new Disk\Internal\Service\Archive\ArchiveDownloadAccessChecker();
	}

	public function addSubFolderAction(
		?Disk\BaseObject $baseObject,
		CurrentUser $currentUser,
		string $name,
		bool $generateUniqueName = false,
		bool $autoCorrect = false,
	): ?array
	{
		if (!$baseObject instanceof Disk\Folder)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$result = (new AddSubFolderCommand(
			folder: $baseObject,
			name: $name,
			createdBy: (int)$currentUser->getId(),
			generateUniqueName: $generateUniqueName,
			autoCorrect: $autoCorrect,
			shouldCheckUnifiedLink: true,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$subFolder = $result->getData()['folder'];

		return $this->get($subFolder);
	}

	public function getWithRightsAction(?Disk\BaseObject $baseObject, CurrentUser $currentUser): ?array
	{
		if (!$baseObject)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$storage = $baseObject->getStorage();

		if (!$storage)
		{
			$this->addError(new Error('Could not find storage for object.'));

			return null;
		}

		$securityContext = $storage->getSecurityContext(
			user: $currentUser->getId(),
			shouldCheckUnifiedLink: true,
		);

		$diskObject = $baseObject->jsonSerialize();
		$diskObject['rights'] = $this->rightsManager->getAvailableActions($baseObject, $securityContext);
		$diskObject['links']['external'] = $this->getExternalLink($baseObject);
		$diskObject = $this->addHtmlViewerLink($diskObject, $baseObject);

		return [
			'diskObject' => $diskObject,
		];
	}

	/**
	 * @param Disk\BaseObject|null $baseObject
	 * @param CurrentUser $currentUser
	 * @param string $filename
	 * @param Disk\Bitrix24Disk\TmpFile $content
	 * @param bool $generateUniqueName
	 * @return array|null
	 * @throws CommandException
	 * @throws CommandValidationException
	 */
	public function createFileByContentAction(
		?Disk\BaseObject $baseObject,
		CurrentUser $currentUser,
		string $filename,
		Disk\Bitrix24Disk\TmpFile $content,
		bool $generateUniqueName = false,
	): ?array
	{
		if (!$baseObject instanceof Disk\Folder)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$contentType = $this->request->getHeader('X-Upload-Content-Type')?: $content->getContentType();
		$previewFileData = $this->request->getFile('previewFile');

		$result = (new CreateByContentCommand(
			folder: $baseObject,
			filename: $filename,
			content: $content,
			createdBy: (int)$currentUser->getId(),
			contentType: $contentType,
			generateUniqueName: $generateUniqueName,
			shouldCheckUnifiedLink: true,
			previewFileData: is_array($previewFileData) ? $previewFileData : null,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$file = $result->getData()['file'];

		return (new File($this->request))->getAction($file);
	}

	private function getCurrentFolderRights(
		Disk\Folder $folder,
		CurrentUser $currentUser,
		bool $shouldCheckUnifiedLink = true,
	): ?array
	{
		$storage = $folder->getStorage();

		if (!$storage)
		{
			$this->addError(new Error('Could not find storage for folder.'));

			return null;
		}

		$securityContext = $storage->getSecurityContext($currentUser->getId(), $shouldCheckUnifiedLink);

		return Disk\Driver::getInstance()->getRightsManager()->getAvailableActions($folder, $securityContext);
	}

	/**
	 * @param Storage|null $storage
	 * @param string $trashUls
	 * @param ObjectCollection $unifiedObjectCollection
	 * @return array|null
	 * @throws CircularDependencyException
	 * @throws ServiceNotFoundException
	 * @throws ObjectNotFoundException
	 */
	public function restoreCollectionAction(
		?Disk\Storage $storage,
		string $trashUls,
		Disk\Type\ObjectCollection $unifiedObjectCollection,
	): ?array
	{
		/** @var array<int, Disk\BaseObject> $objects */
		$objects = $unifiedObjectCollection->toArray();

		if (!$storage || empty($objects))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		foreach ($objects as $object)
		{
			if ((int)$object->getStorageId() !== (int)$storage->getId() || !$object->isDeleted())
			{
				$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

				return null;
			}
		}

		if (!$this->unifiedLinkAccessService->validateTrashUlsForObjectId($storage->getRootObjectId(), $trashUls))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$securityContext = $storage->getCurrentUserSecurityContext(true);

		if ($securityContext instanceof Disk\Security\DiskSecurityContext)
		{
			$securityContext->preloadUnifiedLinkAccessLevelsForObjects($objects);
		}

		foreach ($objects as $object)
		{
			if (!$object->canRestore($securityContext))
			{
				$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

				return null;
			}
		}

		$currentUserId = (int)$this->getCurrentUser()->getId();

		return AuditBulkOperation::run(
			AuditEventCode::BulkRestored,
			$currentUserId,
			function (AuditBulkOperation $audit) use ($objects, $currentUserId, $storage): array {
				$restoredIds = [];
				foreach ($objects as $object)
				{
					$original = $object->getRealObject();
					$wasDeleted = $original?->isDeleted();
					if (!$object->restore($currentUserId))
					{
						$this->errorCollection->add($object->getErrors());

						continue;
					}
					$this->addErrorsOfRestoredObject($object);
					$restoredIds[] = $object->getRealObjectId();

					if ($wasDeleted && !$original->isDeleted())
					{
						$audit->addCompletedObjects(storage: $storage);
					}
				}

				return ['restoredObjectIds' => $restoredIds];
			},
		);
	}

	/**
	 * @param Disk\BaseObject|null $baseObject
	 * @param string $newName
	 * @param bool $autoCorrect
	 * @param bool $generateUniqueName
	 * @return array|null
	 */
	public function renameAction(
		?Disk\BaseObject $baseObject,
		string $newName,
		bool $autoCorrect = false,
		bool $generateUniqueName = false,
	): ?array
	{
		return $this->rename($baseObject, $newName, $autoCorrect, $generateUniqueName, true);
	}

	/**
	 * @param Disk\BaseObject|null $baseObject
	 * @return array|null
	 * @throws ArgumentTypeException
	 */
	public function restoreAction(?Disk\BaseObject $baseObject): ?array
	{
		$response = $this->restore($baseObject, true);
		$restoredObjectId = (int)($response['object']['id'] ?? 0);

		if ($restoredObjectId > 0)
		{
			$response['object']['uls'] = $this->unifiedLinkAccessService->getUlsForObjectId($restoredObjectId);
		}

		return $response;
	}

	/**
	 * @param Disk\BaseObject|null $baseObject
	 * @param Disk\Version|null $version
	 * @param string|null $expectedBaseVersion
	 * @return array|null
	 */
	public function restoreFromVersionAction(
		?Disk\BaseObject $baseObject,
		?Disk\Version $version,
		?string $expectedBaseVersion = null,
	): ?array
	{
		if (!$baseObject instanceof Disk\File || !$version instanceof Disk\Version)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$securityContext = $baseObject->getStorage()->getCurrentUserSecurityContext(true);
		if (!$baseObject->canManageVersions($securityContext))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return null;
		}

		if (!$baseObject->restoreFromVersion($version, $this->getCurrentUser()->getId(), $expectedBaseVersion))
		{
			$this->addErrors($baseObject->getErrors());

			return null;
		}

		return $this->get($baseObject);
	}

	public function deleteVersionAction(?Disk\BaseObject $baseObject, ?Disk\Version $version): void
	{
		if (
			!$baseObject instanceof Disk\File
			|| !$version instanceof Disk\Version
			|| BaseObjectResolver::resolveVersion($baseObject, $version) !== $version
		)
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return;
		}

		$securityContext = $baseObject->getStorage()->getCurrentUserSecurityContext(true);
		if (!$baseObject->canManageVersions($securityContext))
		{
			$this->addError(new Error(Loc::getMessage('DISK_CONTROLLER_UNIFIED_LINK_ACTIONS_ERROR_MESSAGE_DENIED')));

			return;
		}

		if (!$version->delete($this->getCurrentUser()->getId()))
		{
			$this->addErrors($version->getErrors());
		}
	}

	/**
	 * @param Disk\BaseObject|null $baseObject uniqueCode is passed as string and converted to BaseObject object via autowiring
	 * @return array|null
	 */
	public function getExternalLinkAction(?Disk\BaseObject $baseObject): ?array
	{
		/** @noinspection NullPointerExceptionInspection */
		return $this->getExternalLink($baseObject);
	}

	/**
	 * @param Disk\BaseObject|null $baseObject uniqueCode is passed as string and converted to BaseObject object via autowiring
	 * @return array|null
	 */
	public function generateExternalLinkAction(?Disk\BaseObject $baseObject): ?array
	{
		/** @noinspection NullPointerExceptionInspection */
		return $this->generateExternalLink($baseObject);
	}

	/**
	 * @param Disk\BaseObject|null $baseObject uniqueCode is passed as string and converted to BaseObject object via autowiring
	 * @return bool
	 */
	public function disableExternalLinkAction(?Disk\BaseObject $baseObject): bool
	{
		/** @noinspection NullPointerExceptionInspection */
		return $this->disableExternalLink($baseObject);
	}

	/**
	 * @param Disk\BaseObject|null $baseObject uniqueCode is passed as string and converted to BaseObject object via autowiring
	 * @param Disk\Version|null $version versionId is passed as int and converted to Version object via autowiring
	 * @return array|null
	 * @throws CommandException
	 * @throws CommandValidationException
	 */
	public function validatePasswordAction(?Disk\BaseObject $baseObject, ?Disk\Version $version = null): ?array
	{
		$resolvedObject = BaseObjectResolver::resolve($baseObject, $version);
		$password = $this->request->get('password');

		$validatePasswordCommand = new ExternalLinkValidatePasswordCommand(
			objectId: $resolvedObject->getId(),
			password: $password,
			sourceIp: trim((string)$this->request->getRemoteAddress()),
			captchaSid: $this->request->get('captchaSid'),
			captchaWord: $this->request->get('captchaWord'),
		);

		$validatePasswordResult = $validatePasswordCommand->run();
		$validatePasswordError = $validatePasswordResult->getError();

		if (!$validatePasswordResult->isSuccess() && $validatePasswordError instanceof Error)
		{
			$this->addError($validatePasswordError);

			return null;
		}

		return $this->get($resolvedObject);
	}

	/**
	 * @param Disk\BaseObject $baseObject uniqueCode is passed as string and converted to BaseObject object via autowiring
	 * @param Disk\Version|null $version versionId is passed as int and converted to Version object via autowiring
	 * @param Disk\AttachedObject|null $attachedObject attachedObjectId is passed as int and converted to AttachedObject
	 * object via autowiring, needed to check access to the base object, don't remove it
	 * @return array
	 */
	public function getAction(
		Disk\BaseObject $baseObject,
		?Disk\Version $version = null,
		?Disk\AttachedObject $attachedObject = null,
	): array
	{
		$resolvedObject = Disk\Internal\Service\UnifiedLink\BaseObjectResolver::resolve($baseObject, $version);

		return $this->get($resolvedObject);
	}

	protected function get(Disk\BaseObject $object): array
	{
		$response = parent::get($object);
		$response['object'] = $this->addHtmlViewerLink($response['object'], $object);

		return $response;
	}

	/**
	 * Both response shapes of this controller pass through here, so a file cannot carry the viewer address
	 * in one of them and lose it in the other. The revision and the attachment are read from the request
	 * because the shared description is not given them.
	 */
	private function addHtmlViewerLink(array $diskObject, Disk\BaseObject $object): array
	{
		if (
			$object instanceof Disk\File
			&& (int)$this->request->get('versionId') <= 0
			&& (int)$this->request->get('attachedObjectId') <= 0
			&& (int)$object->getSize() <= Disk\Configuration::getMaxSizeForHtmlViewer()
			&& HtmlViewerPolicy::isViewable($object)
		)
		{
			$urlManager = Disk\Driver::getInstance()->getUrlManager();
			$diskObject['links']['htmlViewer'] = $urlManager->getUnifiedLink($object);
		}

		return $diskObject;
	}
}
