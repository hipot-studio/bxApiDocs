<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Closure;
use Throwable;

final class AccessResolver
{
	private const TRUSTED_ORIGINS = ['card', 'copy', 'conversion', 'recurring', 'internal'];

	private readonly Closure $permissionsResolver;
	private readonly Closure $visibilityResolver;

	public function __construct(?Closure $permissionsResolver = null, ?Closure $visibilityResolver = null)
	{
		$this->permissionsResolver = $permissionsResolver
			?? static fn(int $userId): object => Container::getInstance()->getUserPermissions($userId)->item();
		$this->visibilityResolver = $visibilityResolver
			?? static fn(array $fields, int $userId): array => VisibilityManager::getVisibleUserFields($fields, $userId);
	}

	private function isSupportedEntityType(int $entityTypeId): bool
	{
		if (in_array($entityTypeId, [
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Quote,
		], true))
		{
			return true;
		}

		if (!\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return false;
		}

		try
		{
			return Container::getInstance()->getFactory($entityTypeId) !== null;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public function resolve(array $context, array $userFields): Result
	{
		$result = new Result();
		$origin = (string)($context['origin'] ?? '');
		$userId = (int)($context['userId'] ?? 0);
		$entityTypeId = (int)($context['entityTypeId'] ?? 0);
		$entityId = (int)($context['entityId'] ?? 0);
		if (
			($context['moduleId'] ?? null) !== 'crm'
			|| !in_array($origin, self::TRUSTED_ORIGINS, true)
			|| $userId < 1
			|| !$this->isSupportedEntityType($entityTypeId)
		)
		{
			return $result->addError(new Error('Rich text files are unavailable in this context.', 'CRM_RTF_GUEST_CONTEXT'));
		}

		try
		{
			$permissions = ($this->permissionsResolver)($userId);
			$readOnly = false;
			if ($entityId > 0)
			{
				$identifier = new ItemIdentifier(
					$entityTypeId,
					$entityId,
					isset($context['categoryId']) ? (int)$context['categoryId'] : null,
				);
				if (!$permissions->canReadItemIdentifier($identifier))
				{
					return $result->addError(new Error('CRM item read access is denied.', 'CRM_RTF_READ_DENIED'));
				}
				$readOnly = !$permissions->canUpdateItemIdentifier($identifier);
			}
			else
			{
				$item = $context['item'] ?? null;
				if (!is_object($item) || (string)($context['formIdentity'] ?? '') === '')
				{
					return $result->addError(new Error('A complete new item context is required.', 'CRM_RTF_GUEST_CONTEXT'));
				}
				if (!$permissions->canAddItem($item))
				{
					return $result->addError(new Error('CRM item update access is denied.', 'CRM_RTF_UPDATE_DENIED'));
				}
			}

			$visibleFields = ($this->visibilityResolver)($userFields, $userId);
			if (!is_array($visibleFields))
			{
				throw new \UnexpectedValueException('Visible user fields must be an array.');
			}
		}
		catch (Throwable)
		{
			return $result->addError(new Error('CRM rich text access could not be resolved.', 'CRM_RTF_READ_DENIED'));
		}

		$fieldIdentity = ['entityTypeId' => $entityTypeId];
		$fieldIdentity[$entityId > 0 ? 'entityId' : 'formIdentity'] = $entityId > 0
			? $entityId
			: (string)$context['formIdentity'];
		if ($entityId <= 0)
		{
			$item = $context['item'];
			$fieldIdentity['categoryId'] = method_exists($item, 'getCategoryIdForPermissions')
				? $item->getCategoryIdForPermissions()
				: (isset($context['categoryId']) ? (int)$context['categoryId'] : null);
		}

		return $result->setData([
			'visibleUserFields' => $visibleFields,
			'fieldIdentity' => $fieldIdentity,
			'readOnly' => $readOnly,
		]);
	}
}
