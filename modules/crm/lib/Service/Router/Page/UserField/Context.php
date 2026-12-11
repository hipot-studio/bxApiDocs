<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\UserField;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use Bitrix\Main\UserField\UserFieldAccess;
use Bitrix\Main\UserFieldTable;

final readonly class Context
{
	private function __construct(
		public int $entityTypeId,
		public string $entityId,
		public int $fieldId,
		public ?int $categoryId,
	)
	{
	}

	public static function fromRequest(HttpRequest $request, int $entityTypeId, bool $withField = false): ?self
	{
		$entityId = self::resolveEntityId($entityTypeId);
		if ($entityId === null)
		{
			return null;
		}

		$fieldId = 0;
		if ($withField && $request->getQuery('fieldId') !== null)
		{
			$fieldId = self::positiveId($request->getQuery('fieldId'));
			if ($fieldId === 0)
			{
				return null;
			}

			$field = UserFieldTable::getById($fieldId)->fetch();
			if (!is_array($field) || $field['ENTITY_ID'] !== $entityId)
			{
				return null;
			}
		}

		$categoryId = null;
		$categoryParam = $request->getQuery('categoryId');
		if ($withField && $fieldId === 0 && $categoryParam !== null)
		{
			$categoryId = self::nonNegativeId($categoryParam);
			if ($categoryId === null)
			{
				return null;
			}

			if ($categoryId > 0 && !Container::getInstance()->getFactory($entityTypeId)?->isCategoryAvailable($categoryId))
			{
				return null;
			}
		}

		return new self($entityTypeId, $entityId, $fieldId, $categoryId);
	}

	public static function resolveEntityId(int $entityTypeId): ?string
	{
		if ($entityTypeId <= 0)
		{
			return null;
		}

		$isBase = in_array($entityTypeId, [
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Quote,
		], true);
		$isOrder = $entityTypeId === \CCrmOwnerType::Order
			&& Loader::includeModule('sale')
			&& \CCrmSaleHelper::isWithOrdersMode();
		$isDynamic = \CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId)
			&& !\CCrmOwnerType::isPossibleSuspendedDynamicTypeId($entityTypeId)
			&& !in_array($entityTypeId, [
				\CCrmOwnerType::SuspendedSmartInvoice,
				\CCrmOwnerType::SuspendedSmartDocument,
				\CCrmOwnerType::SuspendedSmartB2eDocument,
			], true);

		if ((!$isBase && !$isOrder && !$isDynamic) || Container::getInstance()->getFactory($entityTypeId) === null)
		{
			return null;
		}

		$entityId = \CCrmOwnerType::ResolveUserFieldEntityID($entityTypeId);

		return $entityId !== '' ? $entityId : null;
	}

	public static function canRead(string $entityId): bool
	{
		return UserFieldAccess::getInstance('crm')->canReadWithFilter(['ENTITY_ID' => $entityId]);
	}

	private static function positiveId(mixed $value): int
	{
		if ((!is_string($value) && !is_int($value)) || preg_match('/^[1-9][0-9]*$/D', (string)$value) !== 1)
		{
			return 0;
		}

		return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
	}

	private static function nonNegativeId(mixed $value): ?int
	{
		if ((!is_string($value) && !is_int($value)) || preg_match('/^(0|[1-9][0-9]*)$/D', (string)$value) !== 1)
		{
			return null;
		}

		$result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

		return $result === false ? null : $result;
	}
}
