<?php

namespace Bitrix\Crm\Controller\Action\Entity;

use Bitrix\Crm\EntityRequisite;
use Bitrix\Crm\Security\PermissionToken;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Engine\Response\Component;

class RenderImageInputAction extends \Bitrix\Main\Engine\Action
{
	protected $requisites = [];

	public function run(
		string $fieldName,
		string $entityTypeName,
		int $entityId = 0,
		string $fieldValue = '',
		array $context = [],
	): Component|array|null
	{
		$entityTypeId = \CCrmOwnerType::ResolveId($entityTypeName);
		$fileControlId = mb_strtolower($fieldName) . '_uploader';
		$isRequisiteEntity = ($entityTypeId === \CCrmOwnerType::Requisite);
		if ($fieldName === 'PHOTO' && \CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return $this->renderPersonPhotoInput($entityTypeId, $entityId, $context);
		}


		if ($isRequisiteEntity)
		{
			$hasAccess = $this->checkRequisiteAccess($entityId, $context);
		}
		else
		{
			$userPermissions = Container::getInstance()->getUserPermissions();
			$hasAccess =
				$entityId > 0
					? $userPermissions->item()->canUpdate($entityTypeId, $entityId)
					: $userPermissions->entityType()->canAddItems($entityTypeId);
		}

		if (!$hasAccess)
		{
			Container::getInstance()->getLocalization()->loadMessages();
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());
			return null;
		}

		$value = 0;

		if ($fieldValue !== '')
		{
			$allowedFileIds = \Bitrix\Main\UI\FileInputUtility::instance()->checkFiles($fileControlId, [$fieldValue]);
			if (in_array($fieldValue, $allowedFileIds, false))
			{
				$value = $fieldValue;
			}
		}
		if (!$value && $entityId > 0)
		{
			if ($isRequisiteEntity)
			{
				$value = $this->getRequisite($entityId)[$fieldName] ?? 0;
			}
			else
			{
				$factory = Container::getInstance()->getFactory($entityTypeId);
				if ($factory)
				{
					$item = $factory->getItem($entityId);
					if ($item && $item->hasField($fieldName))
					{
						$value = $item->get($fieldName);
					}
				}
			}
		}

		return new Component(
			'bitrix:main.file.input',
			'',
			[
				'MODULE_ID' => 'crm',
				'MAX_FILE_SIZE' => 3145728,
				'MULTIPLE' => 'N',
				'ALLOW_UPLOAD' => 'I',
				'SHOW_AVATAR_EDITOR' => 'Y',
				'CONTROL_ID' => $fileControlId,
				'INPUT_NAME' => $fieldName,
				'INPUT_VALUE' => (int)$value,
			]
		);
	}

	private function renderPersonPhotoInput(int $entityTypeId, int $entityId, array $context): ?array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$item = $entityId > 0 ? $factory?->getItem($entityId) : null;
		$categoryId = $item !== null ? (int)$item->getCategoryId()
			: (int)($context['categoryId'] ?? $factory?->getDefaultCategory()?->getId() ?? 0);
		$result = (new \Bitrix\Crm\Service\PersonPhotoUploadToken())->issue([
			'userId' => (int)\Bitrix\Main\Engine\CurrentUser::get()->getId(),
			'fieldName' => 'PHOTO', 'entityTypeId' => $entityTypeId, 'entityId' => $entityId,
			'categoryId' => $categoryId,
		]);
		if (!$result->isSuccess())
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return null;
		}
		$data = $result->getData();

		$context = [
			'cid' => $data['controlId'],
			'draftKey' => $data['context']['draftKey'],
		];

		return [
			'html' => '',
			'assets' => ['css' => [], 'js' => [], 'string' => []],
			'additionalParams' => [
				'uploadToken' => $data['uploadToken'],
				'context' => $context,
				'controller' => 'crm.service.personPhotoTemporaryUploaderController',
				'controllerOptions' => ['uploadToken' => $data['uploadToken'], 'context' => $context],
				'savedFile' => $this->getSavedPersonPhotoFile($entityTypeId, $item),
			],
		];
	}

	private function getSavedPersonPhotoFile(int $entityTypeId, ?\Bitrix\Crm\Item $item): ?array
	{
		$photoId = (int)$item?->get('PHOTO');
		if ($item === null || $photoId <= 0)
		{
			return null;
		}
		$preview = Container::getInstance()->getRouter()->getPersonPhotoUrl(
			(int)\Bitrix\Main\Engine\CurrentUser::get()->getId(),
			[
				'typeId' => $entityTypeId,
				'itemId' => $item->getId(),
				'categoryId' => (int)$item->getCategoryId(),
			],
			$photoId,
			'preview',
		);
		if (!$preview->isSuccess())
		{
			return null;
		}
		$file = \Bitrix\Disk\AttachedObject::loadById($photoId)?->getFile();
		$fileData = $file?->getFile();
		if (
			!is_array($fileData)
			|| (string)$file->getName() === ''
			|| !str_starts_with((string)($fileData['CONTENT_TYPE'] ?? ''), 'image/')
			|| (int)($fileData['FILE_SIZE'] ?? 0) <= 0
			|| (int)($fileData['WIDTH'] ?? 0) <= 0
			|| (int)($fileData['HEIGHT'] ?? 0) <= 0
		)
		{
			return null;
		}

		return [
			'serverFileId' => 'crm-person-photo:' . $photoId,
			'name' => $file->getName(),
			'type' => $fileData['CONTENT_TYPE'],
			'size' => (int)$fileData['FILE_SIZE'],
			'width' => (int)$fileData['WIDTH'],
			'height' => (int)$fileData['HEIGHT'],
			'serverPreviewUrl' => $preview->getData()['url'],
			'preload' => false,
		];
	}

	protected function checkRequisiteAccess(int $entityId, array $context = []): bool
	{
		if ($entityId > 0)
		{
			$requisite = $this->getRequisite($entityId);
			if (!$requisite)
			{
				return false;
			}

			$ownerEntityTypeId = (int)$requisite['ENTITY_TYPE_ID'];
			$ownerEntityId = (int)$requisite['ENTITY_ID'];

			return \Bitrix\Crm\EntityRequisite::checkReadPermissionOwnerEntity($ownerEntityTypeId, $ownerEntityId);
		}

		$ownerEntityTypeId = (int)($context['ownerEntityTypeId'] ?? 0);
		$ownerEntityId = (int)($context['ownerEntityId'] ?? 0);
		$ownerCategoryId = (int)($context['ownerEntityCategoryId'] ?? 0);

		$canReadOwnerEntity = \Bitrix\Crm\EntityRequisite::checkReadPermissionOwnerEntity($ownerEntityTypeId, $ownerEntityId, $ownerCategoryId);
		if ($canReadOwnerEntity)
		{
			return true;
		}

		return PermissionToken::canEditRequisites($context['permissionToken'] ?? '', $ownerEntityTypeId, $ownerEntityId);
	}

	protected function getRequisite(int $requisiteId): ?array
	{
		if (!array_key_exists($requisiteId, $this->requisites))
		{
			$this->requisites[$requisiteId] = EntityRequisite::getSingleInstance()->getById($requisiteId);
		}

		return $this->requisites[$requisiteId];
	}
}
