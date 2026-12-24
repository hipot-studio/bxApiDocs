<?php

namespace Bitrix\Bizproc\Workflow\Type;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

abstract class GlobalsManager
{
	protected static $allCache;
	protected static $allSortByVisibilityCache;
	protected static $fieldAccessDataCache;

	abstract protected static function getTableEntity(): string;

	abstract protected static function getCacheId(): string;

	abstract public static function getObjectNameForExpressions(): string;

	public static function getAll(?array $parameterDocumentType = []): array
	{
		// TODO: if the user is an admin then show all globals ?
		return static::getAllAvailable($parameterDocumentType ?? []);
	}

	protected static function getAllAvailable(array $parameterDocumentType = []): array
	{
		$cacheId = static::getCacheId();

		if (!isset(static::$allSortByVisibilityCache[$cacheId]))
		{
			$all = static::getAllRows();
			$allSortByVisibility = [];
			foreach ($all as $id => $property)
			{
				$visibility = $property['Visibility'];
				$allSortByVisibility[$visibility][$id] = $property;
			}

			static::$allSortByVisibilityCache[$cacheId] = $allSortByVisibility;
		}

		$global = static::$allSortByVisibilityCache[$cacheId]['GLOBAL'] ?? [];

		if (!$parameterDocumentType)
		{
			return $global;
		}

		try
		{
			[$moduleId, $entity, $documentType] = \CBPHelper::ParseDocumentId($parameterDocumentType);
		}
		catch (\CBPArgumentNullException $e)
		{
			return $global;
		}

		$module = static::$allSortByVisibilityCache[$cacheId][mb_strtoupper($moduleId)] ?? [];
		$document =
			static::$allSortByVisibilityCache[$cacheId][mb_strtoupper($moduleId) . '_' . mb_strtoupper($documentType)]
			?? []
		;

		return array_merge($global, $module, $document);
	}

	protected static function getAllRows(): array
	{
		$cacheId = static::getCacheId();

		if (!isset(static::$allCache[$cacheId]))
		{
			$all = [];
			$table = static::getTableEntity();
			if (method_exists($table, 'getList') && method_exists($table, 'convertToProperty'))
			{
				$rows = $table::getList();

				foreach ($rows as $row)
				{
					$all[$row['ID']] = $table::convertToProperty($row);
				}
			}

			static::$allCache[$cacheId] = $all;
		}

		return static::$allCache[$cacheId];
	}

	public static function upsert($id, $property, int $userId = null): bool
	{
		return static::upsertByProperty($id, $property, $userId)->isSuccess();
	}

	public static function upsertByProperty($id, $property, int $userId = null): Result
	{
		$table = static::getTableEntity();
		if (method_exists($table, 'upsertByProperty'))
		{
			$result = $table::upsertByProperty($id, $property, $userId);

			$cacheId = static::getCacheId();
			static::clearStaticCache($cacheId);

			return $result;
		}

		return (new Result())->addError(
			new Error(Loc::getMessage('BIZPROC_LIB_WF_TYPE_GLOBALS_MANAGER_CAN_NOT_UPSERT'))
		);
	}

	public static function updateByPropertyIfVisibility(
		string $id,
		array $property,
		string $expectedVisibility,
		?int $userId = null,
		?array $expectedField = null,
	): Result
	{
		$table = static::getTableEntity();
		$result = $table::updateByPropertyIfVisibility($id, $property, $expectedVisibility, $userId, $expectedField);
		static::clearStaticCache(static::getCacheId());

		if ($result->isSuccess() && $result->getAffectedRowsCount() !== 1)
		{
			$current = static::getFieldAccessDataById($id);
			if (
				($current['Visibility'] ?? null) !== $expectedVisibility
				|| ($expectedField !== null && !static::isSameFieldType($current ?? [], $expectedField))
			)
			{
				$result->addError(new Error(Loc::getMessage('BIZPROC_LIB_WF_TYPE_GLOBALS_MANAGER_CAN_NOT_UPSERT')));
			}
		}

		return $result;
	}

	/**
	 * NULL and '' of a column are one value for the conditional write filter, so they are one value here too.
	 */
	private static function isSameFieldType(array $current, array $expectedField): bool
	{
		return (string)($current['RawType'] ?? '') === (string)($expectedField['RawType'] ?? '')
			&& (string)($current['RawMultiple'] ?? '') === (string)($expectedField['RawMultiple'] ?? '')
		;
	}

	/**
	 * Write of a value under an identifier judged free: a row already standing under it refuses the write
	 * instead of taking it, so a request taking the same identifier at the same moment does not end up
	 * rewriting a value it never saw.
	 *
	 * @throws \Bitrix\Main\DB\DuplicateEntryException
	 */
	public static function insertByProperty($id, $property, int $userId = null): Result
	{
		$table = static::getTableEntity();
		$result = $table::insertByProperty($id, $property, $userId);

		static::clearStaticCache(static::getCacheId());

		return $result;
	}

	public static function delete($id): bool
	{
		$table = static::getTableEntity();
		if (method_exists($table, 'delete'))
		{
			$result = $table::delete($id);

			$cacheId = static::getCacheId();
			static::clearStaticCache($cacheId);

			return $result->isSuccess();
		}

		return false;
	}

	public static function deleteIfVisibility(string $id, string $expectedVisibility): bool
	{
		$table = static::getTableEntity();
		$deleted = $table::deleteIfVisibility($id, $expectedVisibility);
		static::clearStaticCache(static::getCacheId());

		return $deleted;
	}

	protected static function clearStaticCache($cacheId)
	{
		static::$allCache[$cacheId] = null;
		static::$allSortByVisibilityCache[$cacheId] = null;
		static::$fieldAccessDataCache[$cacheId] = null;
	}

	public static function getById($id)
	{
		$all = static::getAllRows();

		return $all[$id] ?? null;
	}

	public static function getVisibleById($id, $documentType)
	{
		$all = static::getAllAvailable($documentType);

		return $all[$id] ?? null;
	}

	public static function getValue($id)
	{
		$property = is_array($id) ? $id : static::getById($id);

		return $property ? $property['Default'] : null;
	}

	public static function canUserRead(array $documentType, int $userId): bool
	{
		$user = new \CBPWorkflowTemplateUser($userId);
		if ($user->isAdmin())
		{
			return true;
		}

		$canCreateAutomation = \CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::CreateAutomation,
			$user->getId(),
			$documentType
		);
		if ($canCreateAutomation)
		{
			return true;
		}

		return \CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::CreateWorkflow,
			$user->getId(),
			$documentType
		);
	}

	public static function canUserUpsert(array $documentType, int $userId): bool
	{
		return static::canUserWriteByLegacyPermission($documentType, $userId)
			|| static::canUserRead($documentType, $userId)
		;
	}

	public static function canUserDelete(array $documentType, int $userId): bool
	{
		return static::canUserUpsert($documentType, $userId);
	}

	public static function getReadableById(string $fieldId, array $documentType, int $userId): ?array
	{
		if (!static::canUserRead($documentType, $userId))
		{
			return null;
		}

		return static::getVisibleById($fieldId, $documentType);
	}

	public static function canUserCreate(array $documentType, int $userId, ?string $visibility = null): bool
	{
		return static::canUserWriteVisibility($documentType, $userId, $visibility ?? 'GLOBAL');
	}

	public static function canUserUpdate(array $documentType, int $userId, string $fieldId): bool
	{
		$field = static::getFieldAccessDataById($fieldId);
		$visibility = $field['Visibility'] ?? null;

		return is_string($visibility)
			&& static::canUserUpdateByVisibility($documentType, $userId, $visibility)
		;
	}

	public static function canUserUpdateByVisibility(array $documentType, int $userId, string $visibility): bool
	{
		return static::canUserWriteVisibility($documentType, $userId, $visibility);
	}

	public static function canUserDeleteById(array $documentType, int $userId, string $fieldId): bool
	{
		return static::canUserUpdate($documentType, $userId, $fieldId);
	}

	public static function getFieldAccessDataById(string $fieldId): ?array
	{
		$cacheId = static::getCacheId();
		if (!array_key_exists($fieldId, static::$fieldAccessDataCache[$cacheId] ?? []))
		{
			$table = static::getTableEntity();
			$row = $table::query()
				->setSelect(['ID', 'VISIBILITY', 'PROPERTY_TYPE', 'IS_MULTIPLE', 'IS_REQUIRED', 'PROPERTY_VALUE'])
				->where('ID', $fieldId)
				->fetch()
			;
			static::$fieldAccessDataCache[$cacheId][$fieldId] = $row
				? [
					'Visibility' => $row['VISIBILITY'] ?? null,
					'Type' => $row['PROPERTY_TYPE'] ?? null,
					'Multiple' => \CBPHelper::getBool($row['IS_MULTIPLE'] ?? null),
					'Required' => \CBPHelper::getBool($row['IS_REQUIRED'] ?? null),
					'Default' => $row['PROPERTY_VALUE'] ?? null,
					'RawType' => $row['PROPERTY_TYPE'] ?? null,
					'RawMultiple' => $row['IS_MULTIPLE'] ?? null,
				]
				: null
			;
		}

		return static::$fieldAccessDataCache[$cacheId][$fieldId];
	}

	public static function getFieldAccessDataByIds(array $fieldIds): array
	{
		$fieldIds = array_values(array_unique(array_filter($fieldIds, 'is_string')));
		if (!$fieldIds)
		{
			return [];
		}

		$table = static::getTableEntity();
		$rows = $table::query()
			->setSelect(['ID', 'VISIBILITY'])
			->whereIn('ID', $fieldIds)
			->fetchAll()
		;
		$fields = [];
		foreach ($rows as $row)
		{
			$fields[$row['ID']] = ['Visibility' => $row['VISIBILITY'] ?? null];
		}

		return $fields;
	}

	private static function canUserWriteVisibility(array $documentType, int $userId, string $visibility): bool
	{
		if (!in_array($visibility, static::getAvailableVisibility($documentType), true))
		{
			return false;
		}

		if (static::canUserWriteByLegacyPermission($documentType, $userId))
		{
			return true;
		}

		[$moduleId, $entity, $type] = \CBPHelper::ParseDocumentId($documentType);
		if ($visibility !== mb_strtoupper($moduleId) . '_' . mb_strtoupper($type))
		{
			return false;
		}

		// For CRM, automation rights grant writing only to the document scope, not to the shared ones.
		if (
			self::isCrmModule($moduleId)
			&& \CBPDocument::CanUserOperateDocumentType(
				\CBPCanUserOperateOperation::CreateAutomation,
				$userId,
				$documentType,
			)
		)
		{
			return true;
		}

		return \CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::CreateWorkflow,
			$userId,
			$documentType,
		);
	}

	private static function canUserWriteByLegacyPermission(array $documentType, int $userId): bool
	{
		$user = new \CBPWorkflowTemplateUser($userId);
		if ($user->isAdmin())
		{
			return true;
		}

		[$moduleId] = \CBPHelper::ParseDocumentId($documentType);
		$isCrmModule = self::isCrmModule($moduleId);

		if (
			!$isCrmModule
			&& \CBPDocument::CanUserOperateDocumentType(
				\CBPCanUserOperateOperation::CreateAutomation,
				$user->getId(),
				$documentType,
			)
		)
		{
			return true;
		}

		return \CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::CreateWorkflow,
			$user->getId(),
			$documentType,
			$isCrmModule ? ['GlobalFieldAccess' => true] : [],
		);
	}

	private static function isCrmModule(string $moduleId): bool
	{
		return mb_strtolower($moduleId) === 'crm';
	}

	public static function getAvailableVisibility(array $parameterDocumentType): array
	{
		[$moduleId, $entity, $documentType] = \CBPHelper::ParseDocumentId($parameterDocumentType);
		if (in_array(mb_strtoupper($moduleId), ['CRM', 'RPA']))
		{
			return ['GLOBAL', mb_strtoupper($moduleId), mb_strtoupper($moduleId) . '_' . mb_strtoupper($documentType)];
		}

		return ['GLOBAL'];
	}

	public static function getVisibilityShortNames(array $parameterDocumentType): array
	{
		$runtime = \CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$documentService = $runtime->GetService("DocumentService");

		// TODO: if the user is an admin then return all visibility names ?
		[$moduleId, $entity, $documentType] = \CBPHelper::ParseDocumentId($parameterDocumentType);
		$documentCaption = $documentService->getDocumentTypeCaption($parameterDocumentType);

		$names = [];
		$names['GLOBAL'] = Loc::getMessage(
			'BIZPROC_LIB_WF_TYPE_GLOBAL_FIELD_VISIBILITY_SHORT_GLOBAL'
		);

		switch (mb_strtoupper($moduleId))
		{
			case 'CRM':
			case 'RPA':
				$moduleVisibility = mb_strtoupper($moduleId);
				$documentVisibility = $documentCaption;
				break;
			default:
				$moduleVisibility = '';
				$documentVisibility = '';
				break;
		}

		if (!$moduleVisibility)
		{
			return $names;
		}

		$names[mb_strtoupper($moduleId)] = $moduleVisibility;
		$names[mb_strtoupper($moduleId) . '_' . mb_strtoupper($documentType)] = $documentVisibility;

		return $names;
	}

	abstract public static function getVisibilityFullNames(array $parameterDocumentType): array;

	public static function loadLanguageFile(): void
	{
		Loc::loadLanguageFile(__FILE__);
	}
}
