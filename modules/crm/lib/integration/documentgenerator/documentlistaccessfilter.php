<?php

namespace Bitrix\Crm\Integration\DocumentGenerator;

use Bitrix\Crm\Category\PermissionEntityTypeHelper;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\Invoice\Internals\InvoiceTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\DocumentGenerator\Model\DocumentTable;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Recyclebin\Internals\Models\RecyclebinTable;
use CCrmOwnerType;
use CCrmSaleHelper;

final class DocumentListAccessFilter
{
	public function __construct(private readonly UserPermissions $userPermissions)
	{
	}

	public function normalizeUserFilter(array $filter): Main\Result
	{
		$result = new Main\Result();
		foreach (['logic', 'LOGIC'] as $key)
		{
			$value = $filter[$key] ?? null;
			if ($value !== null && (!is_string($value) || strtoupper($value) !== 'AND'))
			{
				return $result->addError(new Main\Error(
					'Invalid filter: top-level logic should be AND',
					ErrorCode::INVALID_ARG_VALUE,
				));
			}
			unset($filter[$key]);
		}
		foreach ($filter as $value)
		{
			if (is_array($value) && $this->hasInvalidNestedKeys($value))
			{
				return $result->addError(new Main\Error(
					'Invalid filter: nested entityId, entityTypeId and logic are not allowed',
					ErrorCode::INVALID_ARG_VALUE,
				));
			}
		}

		return $result->setData(['filter' => $filter]);
	}

	private function hasInvalidNestedKeys(array $filter): bool
	{
		foreach ($filter as $key => $value)
		{
			if (
				$key === 'logic'
				|| str_ends_with((string)$key, 'entityId')
				|| str_ends_with((string)$key, 'entityTypeId')
				|| (is_array($value) && $this->hasInvalidNestedKeys($value))
			)
			{
				return true;
			}
		}

		return false;
	}

	public function buildForType(int $entityTypeId): array
	{
		$provider = DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvider($entityTypeId, false);
		if ($provider === DataProvider\Suspended::class)
		{
			return $this->userPermissions->isCrmAdmin()
				? $this->buildForSuspended(DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvidersMap(false))
				: ['=ID' => 0]
			;
		}
		if (in_array($entityTypeId, [CCrmOwnerType::OrderPayment, CCrmOwnerType::OrderShipment], true))
		{
			$ownerTypeId = CCrmSaleHelper::isWithOrdersMode() ? CCrmOwnerType::Order : CCrmOwnerType::Deal;

			return $provider !== null && $this->userPermissions->entityType()->canReadAllItemsOfType($ownerTypeId)
				? ['=PROVIDER' => mb_strtolower($provider)]
				: ['=ID' => 0]
			;
		}
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($provider === null || ($factory === null && $entityTypeId !== CCrmOwnerType::Invoice))
		{
			return ['=ID' => 0];
		}
		$provider = mb_strtolower($provider);

		if (
			$this->userPermissions->isAdmin()
			|| $this->userPermissions->entityType()->canReadAllItemsOfType($entityTypeId)
		)
		{
			return ['=PROVIDER' => $provider];
		}

		$helper = new PermissionEntityTypeHelper($entityTypeId);
		$permissionEntityTypes = [];
		$filter = [];
		if ($factory?->isCategoriesSupported())
		{
			$categoryIds = [];
			$categories = $factory->getCategories();
			foreach ($categories as $category)
			{
				if ($this->userPermissions->entityType()->canReadItemsInCategory($entityTypeId, $category->getId()))
				{
					$categoryIds[] = $category->getId();
					$permissionEntityTypes[] = $helper->getPermissionEntityTypeForCategory($category->getId());
				}
			}
			if ($categoryIds === [])
			{
				return ['=ID' => 0];
			}
			if (count($categoryIds) !== count($categories))
			{
				$filter['@CATEGORY_ID'] = $categoryIds;
			}
		}
		else
		{
			$permissionEntityTypes[] = $helper->getPermissionEntityTypeForCategory(0);
		}

		$filter = $this->userPermissions->itemsList()->applyAvailableItemsFilter($filter, $permissionEntityTypes);
		if (($filter['@ID'] ?? null) === [0])
		{
			return ['=ID' => 0];
		}

		$dataClass = $factory?->getDataClass() ?? InvoiceTable::class;
		$connection = Application::getConnection();
		if ($connection->getType() === 'mysql')
		{
			$readableIds = $dataClass::query()->setSelect(['ID'])->setFilter($filter);
			$readableDocuments = DocumentTable::query()
				->registerRuntimeField(new ExpressionField('ITEM_VALUE', 'CAST(%s AS UNSIGNED)', ['VALUE']))
				->setSelect(['ID'])
				->setFilter([
					'=PROVIDER' => $provider,
					'@ITEM_VALUE' => new SqlExpression($readableIds->getQuery()),
				])
				->whereExpr(
					"BINARY TRIM(LEADING '0' FROM %s) = BINARY "
						. $connection->getSqlHelper()->castToChar('CAST(%s AS UNSIGNED)'),
					['VALUE', 'VALUE'],
				)
			;

			return [
				'=PROVIDER' => $provider,
				'@ID' => new SqlExpression($readableDocuments->getQuery()),
			];
		}
		$idExpression = $connection->getSqlHelper()->castToChar('%s');
		$readableIds = $dataClass::query()
			->registerRuntimeField(new ExpressionField(
				'DOCUMENT_VALUE',
				$idExpression,
				['ID'],
			))
			->setSelect(['DOCUMENT_VALUE'])
			->setFilter($filter)
		;
		$readableValues = new SqlExpression($readableIds->getQuery());
		$leadingZeroDocuments = DocumentTable::query()
			->registerRuntimeField(new ExpressionField('ITEM_VALUE', "TRIM(LEADING '0' FROM %s)", ['VALUE']))
			->setSelect(['ID'])
			->setFilter([
				'=PROVIDER' => $provider,
				'%=VALUE' => '0%',
				'@ITEM_VALUE' => $readableValues,
			])
		;

		return [
			'=PROVIDER' => $provider,
			'!%=VALUE' => '% ',
			[
				'LOGIC' => 'OR',
				['@VALUE' => $readableValues],
				['@ID' => new SqlExpression($leadingZeroDocuments->getQuery())],
			],
		];
	}

	public function buildForAllTypes(): array
	{
		$map = DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvidersMap(false);
		if ($this->userPermissions->isAdmin())
		{
			return $this->buildForAdmin($map);
		}

		$filter = [];
		foreach ($map as $entityTypeId => $provider)
		{
			if ($provider === DataProvider\Suspended::class)
			{
				continue;
			}
			if (in_array($entityTypeId, [CCrmOwnerType::OrderPayment, CCrmOwnerType::OrderShipment], true))
			{
				$ownerTypeId = CCrmSaleHelper::isWithOrdersMode() ? CCrmOwnerType::Order : CCrmOwnerType::Deal;
				if ($this->userPermissions->entityType()->canReadAllItemsOfType($ownerTypeId))
				{
					$filter[] = ['=PROVIDER' => mb_strtolower($provider)];
				}
			}
			elseif ($this->userPermissions->entityType()->canReadItems($entityTypeId))
			{
				$filter[] = $this->buildForType($entityTypeId);
			}
		}
		if ($this->userPermissions->isCrmAdmin())
		{
			$filter[] = $this->buildForSuspended($map);
		}

		return $filter === [] ? ['=ID' => 0] : ['LOGIC' => 'OR', ...$filter];
	}

	private function buildForAdmin(array $map): array
	{
		$dynamicPrefix = mb_strtolower(DataProvider\Dynamic::class);
		$dynamicProviders = [];
		foreach ($map as $entityTypeId => $provider)
		{
			if (CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
			{
				$dynamicProviders[] = mb_strtolower($provider);
			}
		}
		$slash = Application::getConnection()->getSqlHelper()->forSql('\\');
		$existingOwners = DocumentTable::query()
			->registerRuntimeField(new ExpressionField(
				'NORMALIZED_PROVIDER',
				"LOWER(TRIM(LEADING '" . $slash . "' FROM %s))",
				['PROVIDER'],
			))
			->registerRuntimeField(new ExpressionField(
				'PROVIDER_PREFIX',
				'SUBSTRING(%s, 1, ' . strlen($dynamicPrefix) . ')',
				['NORMALIZED_PROVIDER'],
			))
			->setSelect(['ID'])
			->setFilter([
				'LOGIC' => 'OR',
				['!=PROVIDER_PREFIX' => $dynamicPrefix],
				['@NORMALIZED_PROVIDER' => $dynamicProviders ?: ['']],
			])
		;

		return [
			'@ID' => new SqlExpression($existingOwners->getQuery()),
			[
				'LOGIC' => 'OR',
				['!@PROVIDER' => [
					mb_strtolower(DataProvider\Suspended::class),
					'\\' . mb_strtolower(DataProvider\Suspended::class),
				]],
				$this->buildForSuspended($map),
			],
		];
	}

	private function buildForSuspended(array $map): array
	{
		if (!Loader::includeModule('recyclebin'))
		{
			return ['=ID' => 0];
		}

		$existingTypes = [];
		foreach ($map as $entityTypeId => $provider)
		{
			if (CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
			{
				$existingTypes[] = 'crm_dynamic_' . $entityTypeId;
			}
		}
		$connection = Application::getConnection();
		$idExpression = $connection->getSqlHelper()->castToChar('%s');
		if ($connection->getType() === 'mysql')
		{
			$idExpression = 'BINARY ' . $idExpression;
		}
		$deletedOwners = RecyclebinTable::query()
			->registerRuntimeField(new ExpressionField('DOCUMENT_VALUE', $idExpression, ['ID']))
			->registerRuntimeField(new ExpressionField('TYPE_PREFIX', 'SUBSTRING(%s, 1, 12)', ['ENTITY_TYPE']))
			->setSelect(['DOCUMENT_VALUE'])
			->setFilter([
				'=MODULE_ID' => 'crm',
				'=TYPE_PREFIX' => 'crm_dynamic_',
				'!@ENTITY_TYPE' => $existingTypes ?: [''],
			])
		;
		$deletedValues = new SqlExpression($deletedOwners->getQuery());
		$provider = mb_strtolower(DataProvider\Suspended::class);
		$providers = [$provider, '\\' . $provider];
		$leadingZeroDocuments = DocumentTable::query()
			->registerRuntimeField(new ExpressionField('ITEM_VALUE', "TRIM(LEADING '0' FROM %s)", ['VALUE']))
			->setSelect(['ID'])
			->setFilter([
				'@PROVIDER' => $providers,
				'%=VALUE' => '0%',
				'@ITEM_VALUE' => $deletedValues,
			])
		;

		return [
			'@PROVIDER' => $providers,
			'!@VALUE' => $deletedValues,
			'!@ID' => new SqlExpression($leadingZeroDocuments->getQuery()),
		];
	}
}
