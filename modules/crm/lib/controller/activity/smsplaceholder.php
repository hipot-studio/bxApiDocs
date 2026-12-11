<?php

namespace Bitrix\Crm\Controller\Activity;

use Bitrix\Crm\Activity\Provider\Sms\PlaceholderContext;
use Bitrix\Crm\Activity\Provider\Sms\PlaceholderManager;
use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Integration\DocumentGenerator\DataProvider\CrmEntityDataProvider;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use CCrmOwnerType;

class SmsPlaceholder extends Base
{
	protected function getDefaultPreFilters(): array
	{
		$filters = parent::getDefaultPreFilters();
		$filters[] = new ActionFilter\Scope(ActionFilter\Scope::NOT_REST);

		return $filters;
	}

	public function createOrUpdatePlaceholderAction(
		int $templateId,
		string $placeholderId,
		int $entityTypeId,
		?string $fieldName = null,
		?string $fieldValue = null,
		string $entityType = null,
		?int $entityCategoryId = null
	): Result
	{
		$result = new Result();

		if ($templateId <= 0)
		{
			$this->addError(new Error('TemplateId must be greater than zero'));
		}

		if ($placeholderId === '')
		{
			$this->addError(new Error('PlaceholderId must be not empty string'));
		}

		if ($fieldName === null && $fieldValue === null)
		{
			$this->addError(new Error('FieldName or fieldValue must be filled'));
		}

		if ($entityType === '' && $fieldValue === '')
		{
			$this->addError(new Error('EntityType must be not empty string'));
		}

		if (!empty($this->getErrors()))
		{
			return $result;
		}

		if (!CCrmOwnerType::isCorrectEntityTypeId($entityTypeId))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($entityTypeId));

			return $result;
		}

		if (!$this->checkPermissions($entityTypeId, $entityCategoryId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return $result;
		}

		$context = PlaceholderContext::createInstance($entityTypeId, $entityCategoryId);

		return (new PlaceholderManager())->createOrUpdate(
			$templateId,
			$placeholderId,
			$fieldName,
			$fieldValue,
			$entityType,
			$context
		);
	}

	public function deletePlaceholderAction(
		int $templateId,
		string $placeholderId,
		int $entityTypeId,
		?int $entityCategoryId = null
	): Result
	{
		$result = new Result();

		if (!CCrmOwnerType::isCorrectEntityTypeId($entityTypeId))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($entityTypeId));

			return $result;
		}

		if (!$this->checkPermissions($entityTypeId, $entityCategoryId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return $result;
		}

		$context = PlaceholderContext::createInstance($entityTypeId, $entityCategoryId);

		return (new PlaceholderManager())->delete($templateId, $placeholderId, $context);
	}

	public function previewAction(int $entityTypeId, int $entityId, string $message, ?int $entityCategoryId = null): ?array
	{
		$docGen = DocumentGeneratorManager::getInstance();

		if (!$docGen->isEnabled())
		{
			$this->addError(ErrorCode::getModuleNotInstalledError('documentgenerator'));

			return null;
		}

		if (!CCrmOwnerType::isCorrectEntityTypeId($entityTypeId))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($entityTypeId));

			return null;
		}

		$itemIdentifier = new ItemIdentifier($entityTypeId, $entityId, $entityCategoryId);
		if (!$this->getCurrentUserPermissions()->item()->canReadItemIdentifier($itemIdentifier))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		// The preview comes back to the one who composes the message: what is closed to him is not substituted.
		$readerId = $this->getCurrentUserPermissions()->getUserId();
		$build = static fn () => $docGen->replacePlaceholdersInText($entityTypeId, $entityId, $message, ' ');
		$htmlMessage = $readerId > 0 ? CrmEntityDataProvider::forReader($readerId, $build) : $build();

		return [
			'preview' => html_entity_decode(
				preg_replace('/<br\/?>/i', PHP_EOL, $htmlMessage)
			),
		];
	}

	private function getCurrentUserPermissions(): UserPermissions
	{
		$currentUserId = $this->getCurrentUser()?->getId();

		return Container::getInstance()->getUserPermissions($currentUserId);
	}

	private function checkPermissions(int $entityTypeId, ?int $entityCategoryId = null): bool
	{
		$userPermissions = $this->getCurrentUserPermissions();
		if (
			is_null($entityCategoryId)
			? $userPermissions->entityType()->canUpdateItems($entityTypeId)
			: $userPermissions->entityType()->canUpdateItemsInCategory($entityTypeId, $entityCategoryId)
		)
		{
			return true;
		}

		return false;
	}
}
