<?php

namespace Bitrix\Crm\Security;

use Bitrix\Crm\Integration\Disk\DiskRepository;
use Bitrix\Crm\Integration\Disk\HiddenStorage;
use Bitrix\Crm\Integration\Disk\PersonPhotoConnector;
use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\Application;

class DiskSecurityContext extends SecurityContext
{
	private UserPermissions $userPermissions;
	private ?int $entityTypeId = null;
	private ?int $entityId = null;
	private ?int $categoryId = null;

	public function __construct($user)
	{
		parent::__construct($user);

		$userId = $this->getUserId();
		if ($userId === self::GUEST_USER)
		{
			$userId = 0;
		}

		$this->userPermissions = Container::getInstance()->getUserPermissions($userId);
	}

	public function setOptions(array $options): self
	{
		if (isset($options['entityTypeId']))
		{
			$this->entityTypeId = (int)$options['entityTypeId'];
		}

		if (isset($options['entityId']))
		{
			$this->entityId = (int)$options['entityId'];
		}

		if (isset($options['categoryId']))
		{
			$this->categoryId = (int)$options['categoryId'];
		}

		return $this;
	}

	final public function canAdd($targetId): bool
	{
		if (!isset($this->entityTypeId))
		{
			return false;
		}

		return
			is_null($this->categoryId)
			? $this->userPermissions->entityType()->canAddItems($this->entityTypeId)
			: $this->userPermissions->entityType()->canAddItemsInCategory($this->entityTypeId, $this->categoryId)
		;
	}

	final public function canChangeRights($objectId): bool
	{
		return false;
	}

	final public function canChangeSettings($objectId): bool
	{
		return false;
	}

	final public function canCreateWorkflow($objectId): bool
	{
		return false;
	}

	final public function canDelete($objectId): bool
	{
		if (!isset($this->entityTypeId))
		{
			return false;
		}

		return
			is_null($this->categoryId)
			? $this->userPermissions->entityType()->canDeleteItems($this->entityTypeId)
			: $this->userPermissions->entityType()->canDeleteItemsInCategory($this->entityTypeId, $this->categoryId)
		;
	}

	final public function canMarkDeleted($objectId): bool
	{
		return false;
	}

	final public function canMove($objectId, $targetId): bool
	{
		return false;
	}

	final public function canRead($objectId): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$file = DiskRepository::getInstance()->getFileById((int)$objectId);
			if ($file !== null && HiddenStorage::isPersonPhotoFile($file))
			{
				return $this->canReadPersonPhoto($file);
			}
		}
		catch (\Throwable)
		{
			return false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		if (!isset($this->entityTypeId, $this->entityId))
		{
			$file = DiskRepository::getInstance()->getFileById($objectId);
			if ($file?->getCreatedBy() == $this->getUserId()) // I always have access to my own files
			{
				return true;
			}

			return false;
		}

		return $this->userPermissions->item()->canReadItemIdentifier(new ItemIdentifier($this->entityTypeId, $this->entityId, $this->categoryId));
	}

	/** PHOTO never inherits creator access or the caller's cached category/options. */
	private function canReadPersonPhoto(File $file): bool
	{
		if ($this->getUserId() <= 0 || !SmartProcessPerson::isEnabled() || $file->getStorage()->getModuleId() !== 'crm')
		{
			return false;
		}
		$attachments = AttachedObject::getModelList([
			'filter' => ['=OBJECT_ID' => $file->getId()],
			'limit' => 2,
		]);
		if (count($attachments) !== 1 || $attachments[0]->getEntityType() !== PersonPhotoConnector::class)
		{
			return false;
		}
		$attached = $attachments[0];
		$parameters = $attached->getOwnerParameters();
		$typeId = $parameters['entityTypeId'] ?? null;
		if (!is_int($typeId) || !\CCrmOwnerType::isPossibleDynamicTypeId($typeId) || (int)$attached->getEntityId() <= 0)
		{
			return false;
		}
		$type = TypeTable::query()->setSelect(['ID', 'ENTITY_TYPE_ID', 'IS_PERSON_ENABLED'])
			->where('ENTITY_TYPE_ID', $typeId)->fetchObject()
		;
		$factory = Container::getInstance()->getFactory($typeId);
		if (!$type || !$type->getIsPersonEnabled() || !$factory instanceof Factory\Dynamic || !$factory->isPersonEnabled())
		{
			return false;
		}
		$owner = $factory->getItem((int)$attached->getEntityId(), ['ID', 'PHOTO', 'CATEGORY_ID']);
		if ($owner === null || (int)$owner->get('PHOTO') !== (int)$attached->getId())
		{
			return false;
		}
		$proof = (new PersonPhotoService())->managedFieldPhoto($owner, (int)$attached->getId());
		if (!$proof->isSuccess() || $proof->getData()['diskFileId'] !== (int)$file->getId()
			|| $proof->getData()['bFileId'] !== (int)$file->getFileId())
		{
			return false;
		}
		$current = $proof->getData()['owner'];

		return $this->userPermissions->item()->canReadItemIdentifier(new ItemIdentifier(
			$current['typeId'], $current['itemId'], $current['categoryId'],
		));
	}

	final public function canRename($objectId): bool
	{
		return false;
	}

	/** Photo bytes must use the CRM endpoint, never a native fast-download capability. */
	final public function canDownload($objectId): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$file = DiskRepository::getInstance()->getFileById((int)$objectId);
			if ($file !== null && HiddenStorage::isPersonPhotoFile($file))
			{
				return false;
			}
		}
		catch (\Throwable)
		{
			return false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return parent::canDownload($objectId);
	}

	final public function canRestore($objectId): bool
	{
		return false;
	}

	final public function canShare($objectId): bool
	{
		return false;
	}

	final public function canUpdate($objectId): bool
	{
		return false;
	}

	final public function canStartBizProc($objectId): bool
	{
		return false;
	}

	final public function getSqlExpressionForList($columnObjectId, $columnCreatedBy)
	{
		return '1 = 0';
	}
}
