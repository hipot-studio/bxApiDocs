<?php

namespace Bitrix\Sign\Service\Sign\Document\Template;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Access\Permission\SignPermissionDictionary;
use Bitrix\Sign\Access\Service\RolePermissionService;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item\Collection;
use Bitrix\Sign\Item\Document\TemplateCollection;
use Bitrix\Sign\Item\Document\TemplateFolderCollection;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Sign\Repository\Document\TemplateFolderRepository;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Template\EntityType;
use Bitrix\Sign\Access\Model\UserModel;

class AccessService
{
	private TemplateRepository $templateRepository;
	private TemplateFolderRepository $templateFolderRepository;
	private AccessController $accessController;

	private UserModel $currentUserAccessModel;

	/** @var array<int|string, string|null> */
	private array $currentUserPermissionValuesCache = [];

	public function __construct(
		?TemplateRepository $templateRepository = null,
		?TemplateFolderRepository $templateFolderRepository = null,
	)
	{
		$container = Container::instance();

		$userId = (int)$this->getCurrentUserAccessModel()?->getUserId();
		if ($userId <= 0)
		{
			return;
		}

		$this->accessController = new AccessController($userId);
		$this->templateRepository = $templateRepository ?? $container->getDocumentTemplateRepository();
		$this->templateFolderRepository = $templateFolderRepository ?? $container->getTemplateFolderRepository();
	}

	public function prepareQueryFilterByTemplatePermission(
		?ConditionTree $queryFilter = null,
		int $permissionId = SignPermissionDictionary::SIGN_B2E_TEMPLATE_READ,
	): ConditionTree
	{
		if ($queryFilter === null)
		{
			$queryFilter = Query::filter();
		}

		if ((!Storage::instance()->isB2eAvailable()))
		{
			return $queryFilter;
		}

		$user = $this->getCurrentUserAccessModel();
		if ($user === null)
		{
			return $queryFilter;
		}

		if ($user->isAdmin())
		{
			return $queryFilter;
		}

		$permissionValue = $this->getValueForPermissionFromCurrentUser($permissionId);

		return match ($permissionValue)
		{
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_ALL => $queryFilter,
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_SELF => $queryFilter->where('CREATED_BY_ID', $user->getUserId()),
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_DEPARTMENT => $this->whereCreatedByAnyOf(
				$queryFilter,
				$user->getUserDepartmentMembers(),
			),
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_SUBDEPARTMENT => $this->whereCreatedByAnyOf(
				$queryFilter,
				$user->getUserDepartmentMembers(true),
			),
			default => $queryFilter->where('CREATED_BY_ID', 0),
		};
	}

	/**
	 * The ORM drops an IN condition over an empty list instead of making it false: a user in no department
	 * would read everything.
	 *
	 * @param list<int> $userIds
	 */
	private function whereCreatedByAnyOf(ConditionTree $queryFilter, array $userIds): ConditionTree
	{
		return $userIds === []
			? $queryFilter->where('CREATED_BY_ID', 0)
			: $queryFilter->whereIn('CREATED_BY_ID', $userIds)
		;
	}

	public function hasCurrentUserAccessToPermissionByItemWithOwnerId(int $itemOwnerId, int|string $permissionId): bool
	{
		if ((!Storage::instance()->isB2eAvailable()))
		{
			return false;
		}

		$userAccessModel = $this->getCurrentUserAccessModel();
		if ($userAccessModel->isAdmin())
		{
			return true;
		}

		$permission = $this->getValueForPermissionFromCurrentUser($permissionId);

		return match ($permission)
		{
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_ALL => true,
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_SELF => $itemOwnerId === $userAccessModel->getUserId(),
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_DEPARTMENT => in_array($itemOwnerId, $userAccessModel->getUserDepartmentMembers(), true),
			\Bitrix\Crm\Service\UserPermissions::PERMISSION_SUBDEPARTMENT => in_array($itemOwnerId, $userAccessModel->getUserDepartmentMembers(true), true),
			default => false,
		};
	}

	public function getValueForPermissionFromCurrentUser(string|int $permissionId): ?string
	{
		$permissionService = new RolePermissionService();

		$this->currentUserPermissionValuesCache[$permissionId] ??= $permissionService->getValueForPermission(
			$this->getCurrentUserAccessModel()->getRoles(),
			$permissionId,
		);

		return $this->currentUserPermissionValuesCache[$permissionId];
	}

	public function getCurrentUserAccessModel(): ?UserModel
	{
		$currentUserId = (int)CurrentUser::get()->getId();
		if (!$currentUserId)
		{
			return null;
		}

		$this->currentUserAccessModel ??= UserModel::createFromId($currentUserId);

		return $this->currentUserAccessModel;
	}

	/**
	 * @param array<array{entityType: string, id: int}> $entities
	 * @return Result
	 */
	public function hasAccessToDeleteTemplateEntities(array $entities): Result
	{
		$result = new Result();
		$folderIds = $this->extractTemplateEntityIdsByType($entities, EntityType::FOLDER);
		$templateFolders = $this->templateFolderRepository->getByIds($folderIds);
		if (!$this->hasAccessToDeleteForCollection($templateFolders))
		{
			return $result->addError(new Error('No access rights to delete folder'));
		}

		$templateIds = $this->extractTemplateEntityIdsByType($entities, EntityType::TEMPLATE);
		$templates = $this->templateRepository->getByIds($templateIds);
		if (!$this->hasAccessToDeleteForCollection($templates))
		{
			return $result->addError(new Error('No access rights to delete templates'));
		}

		$templatesInFolders = Container::instance()->getTemplateFolderService()->getTemplatesInFolders($folderIds);
		if (!$this->hasAccessToDeleteForCollection($templatesInFolders))
		{
			return $result->addError(new Error('No access rights to delete templates in folder'));
		}

		return $result;
	}

	public function hasAccessToDeleteForCollection(Collection $templateEntities): bool
	{
		foreach ($templateEntities as $templateEntity)
		{
			if (!$this->hasAccessToDelete($templateEntity))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The verdict cache of an access controller is keyed by numeric id without the object type, so
	 * folders are checked on a controller of their own: otherwise the verdict on a template with id
	 * N is handed out for a folder with id N, and no order of the checks can prevent it - whichever
	 * set goes last is the one that reads the verdicts of the others. Templates still go first,
	 * which keeps a folder verdict away from a template as a second line of defence.
	 *
	 * Entities are already loaded by the caller and are checked as they are: reading them again here
	 * would let a template moved into a folder between the two reads reach the output unchecked.
	 */
	public function hasAccessToReadTemplateEntities(
		TemplateCollection $templates,
		TemplateCollection $templatesInFolders,
		TemplateFolderCollection $folders,
	): Result
	{
		$result = new Result();

		$userId = (int)$this->getCurrentUserAccessModel()?->getUserId();
		if ($userId <= 0)
		{
			return $result->addError(new Error('No current user to check the read access of'));
		}

		$templateAccessController = new AccessController($userId);
		if (!$this->hasAccessToReadForCollection($templates, $templateAccessController))
		{
			return $result->addError(new Error('No access rights to read templates'));
		}

		if (!$this->hasAccessToReadForCollection($templatesInFolders, $templateAccessController))
		{
			return $result->addError(new Error('No access rights to read templates in folder'));
		}

		if (!$this->hasAccessToReadForCollection($folders, new AccessController($userId)))
		{
			return $result->addError(new Error('No access rights to read folder'));
		}

		return $result;
	}

	public function hasAccessToReadForCollection(
		Collection $templateEntities,
		?AccessController $accessController = null,
	): bool
	{
		foreach ($templateEntities as $templateEntity)
		{
			if (!$this->hasAccessToRead($templateEntity, $accessController))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<array{entityType: string, id: int}> $entities
	 * @return Result
	 */
	public function hasAccessToEditTemplateEntities(array $entities): Result
	{
		$result = new Result();
		$folderIds = $this->extractTemplateEntityIdsByType($entities, EntityType::FOLDER);
		$templateFolders = $this->templateFolderRepository->getByIds($folderIds);
		if (!$this->hasAccessToEditForCollection($templateFolders, $this->accessController))
		{
			return $result->addError(new Error('No access rights to edit folder'));
		}

		$templateIds = $this->extractTemplateEntityIdsByType($entities, EntityType::TEMPLATE);
		$templates = $this->templateRepository->getByIds($templateIds);
		if (!$this->hasAccessToEditForCollection($templates, $this->accessController))
		{
			return $result->addError(new Error('No access rights to edit templates'));
		}

		return $result;
	}

	public function hasAccessToEditForCollection(Collection $templateEntities): bool
	{
		foreach ($templateEntities as $templateEntity)
		{
			if (!$this->hasAccessToEdit($templateEntity))
			{
				return false;
			}
		}

		return true;
	}


	/**
	 * @param array<array{entityType: string, id: int}> $entities
	 * @return int[]
	 */
	private function extractTemplateEntityIdsByType(array $entities, EntityType $entityType): array
	{
		$ids = [];

		foreach ($entities as $entity)
		{
			$entityTypeFromEntities = EntityType::tryFrom($entity['entityType'] ?? '');

			if ($entityTypeFromEntities === null)
			{
				continue;
			}

			if ($entityType === $entityTypeFromEntities)
			{
				$id = (int)($entity['id'] ?? null);
				if ($id < 1)
				{
					continue;
				}

				$ids[] = $id;
			}
		}

		return $ids;
	}

	public function hasAccessToEdit(Contract\Item $item): bool
	{
		return $this->accessController->checkByItem(
			ActionDictionary::ACTION_B2E_TEMPLATE_EDIT,
			$item,
		);
	}

	public function hasAccessToEditFolderById(int $folderId): bool
	{
		$folder = $this->templateFolderRepository->getById($folderId);
		if ($folder === null)
		{
			return false;
		}

		return $this->hasAccessToEdit($folder);
	}

	public function hasAccessToDelete(Contract\Item $item): bool
	{
		return $this->accessController->checkByItem(
			ActionDictionary::ACTION_B2E_TEMPLATE_DELETE,
			$item,
		);
	}

	public function hasAccessToRead(Contract\Item $item, ?AccessController $accessController = null): bool
	{
		return ($accessController ?? $this->accessController)->checkByItem(
			ActionDictionary::ACTION_B2E_TEMPLATE_READ,
			$item,
		);
	}

}
