<?php

namespace Bitrix\Catalog\Internal\Integration\Bizproc;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Catalog\ProductTable;
use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;

if (!Loader::includeModule('bizproc'))
{
	return;
}

Loc::loadMessages(__FILE__);

class VariationDocument implements \IBPWorkflowDocument
{
	/** @inheritDoc */
	public static function getDocument(mixed $documentId, mixed $documentType = null, array $select = []): array
	{
		$context = self::getDocumentContext($documentId, $documentType);
		$id = $context['ID'];
		$iblockId = $context['IBLOCK_ID'];
		$propertyId = $context['SKU_PROPERTY_ID'];
		$values = \CIBlockElement::GetPropertyValues(
			$iblockId,
			['ID' => $id, 'SHOW_NEW' => 'Y', 'SHOW_HISTORY' => 'Y'],
			false,
			['ID' => $propertyId],
		)->Fetch();
		if (!$values)
		{
			throw new \CBPArgumentNullException('documentId');
		}
		$parentId = self::getParentId($values[$propertyId] ?? null);
		$document = \CIBlockDocument::GetDocument($id);
		if (!is_array($document) || self::toPositiveInt($document['ID'] ?? null) !== $id)
		{
			throw new \CBPArgumentNullException('documentId');
		}
		$current = self::getDocumentContext($id, 'iblock_' . $iblockId);
		if (
			self::toPositiveInt($document['IBLOCK_ID'] ?? null) !== $iblockId
			|| $current['SKU_PROPERTY_ID'] !== $propertyId
		)
		{
			throw new \CBPArgumentOutOfRangeException('documentType', null);
		}
		$document['ID'] = $id;
		$document['PARENT_ID'] = $parentId;

		return $document;
	}

	/** @inheritDoc */
	public static function getDocumentFields(mixed $documentType, mixed $importExportMode = false): array
	{
		self::getTypeContext($documentType);
		$fields = \CIBlockDocument::GetDocumentFields($documentType);
		foreach ($fields as &$field)
		{
			$field['Editable'] = false;
		}
		unset($field);
		$fields['ID']['Type'] = 'int';
		$fields['ID']['BaseType'] = 'int';
		$fields['ID']['Multiple'] = false;
		$fields['PARENT_ID'] = [
			'Name' => Loc::getMessage('CATALOG_BIZPROC_VARIATION_PARENT_ID'),
			'Type' => 'int',
			'BaseType' => 'int',
			'Multiple' => false,
			'Editable' => false,
			'Required' => false,
			'Filterable' => false,
			'Complex' => false,
		];

		return $fields;
	}

	/**
	 * Returns the variation's local document type.
	 * @param mixed $documentId
	 * @return string
	 */
	public static function getDocumentType(mixed $documentId): string
	{
		return 'iblock_' . self::getDocumentContext($documentId)['IBLOCK_ID'];
	}

	/**
	 * Returns the localized name of a valid variation document type.
	 * @param mixed $documentType
	 * @return string
	 */
	public static function getDocumentTypeName(mixed $documentType): string
	{
		self::getTypeContext($documentType);

		return Loc::getMessage('CATALOG_BIZPROC_VARIATION_DOCUMENT_NAME');
	}

	/**
	 * Returns the native iblock field types, including supported user types.
	 * @param mixed $documentType
	 * @return array
	 */
	public static function getDocumentFieldTypes(mixed $documentType): array
	{
		self::getTypeContext($documentType);

		return \CIBlockDocument::GetDocumentFieldTypes($documentType);
	}

	/**
	 * Checks existence and scope without requiring a populated parent link.
	 * @param mixed $documentId
	 * @return bool
	 */
	public static function isDocumentExists(mixed $documentId): bool
	{
		try
		{
			self::getDocumentContext($documentId);
		}
		catch (\CBPArgumentNullException|\CBPArgumentTypeException|\CBPArgumentOutOfRangeException)
		{
			return false;
		}

		return true;
	}

	/** @inheritDoc */
	public static function canUserOperateDocument(
		mixed $operation,
		mixed $userId,
		mixed $documentId,
		mixed $arParameters = [],
	): bool
	{
		$userId = self::toPositiveInt($userId);
		if ($userId === null || !self::isReadOperation($operation))
		{
			return false;
		}
		try
		{
			$context = self::getDocumentContext($documentId);
		}
		catch (\CBPArgumentNullException|\CBPArgumentTypeException|\CBPArgumentOutOfRangeException)
		{
			return false;
		}

		return self::canRead($userId, $context['IBLOCK_ID'], $context['ID']);
	}

	/** @inheritDoc */
	public static function canUserOperateDocumentType(
		mixed $operation,
		mixed $userId,
		mixed $documentType,
		mixed $arParameters = [],
	): bool
	{
		$userId = self::toPositiveInt($userId);
		if ($userId === null || !self::isReadOperation($operation))
		{
			return false;
		}
		try
		{
			$context = self::getTypeContext($documentType);
		}
		catch (\CBPArgumentNullException|\CBPArgumentTypeException|\CBPArgumentOutOfRangeException)
		{
			return false;
		}

		return self::canRead($userId, $context['IBLOCK_ID']);
	}

	/** @inheritDoc */
	public static function getDocumentAdminPage(mixed $documentId): ?string
	{
		$context = self::getDocumentContext($documentId);

		return \CIBlockDocument::GetDocumentAdminPage($context['ID']);
	}

	/** @inheritDoc */
	public static function createDocument(mixed $parentDocumentId, mixed $arFields): void
	{
		throw new \CBPNotSupportedException();
	}

	/** @inheritDoc */
	public static function updateDocument(mixed $documentId, mixed $arFields): void
	{
		throw new \CBPNotSupportedException();
	}

	/** @inheritDoc */
	public static function deleteDocument(mixed $documentId): void
	{
		throw new \CBPNotSupportedException();
	}

	/** @inheritDoc */
	public static function publishDocument(mixed $documentId): void
	{
		throw new \CBPNotSupportedException();
	}

	/** @inheritDoc */
	public static function unpublishDocument(mixed $documentId): void
	{
		throw new \CBPNotSupportedException();
	}

	/** @inheritDoc */
	public static function recoverDocumentFromHistory(mixed $documentId, mixed $arDocument): void
	{
		throw new \CBPNotSupportedException();
	}

	/** @inheritDoc */
	public static function lockDocument(mixed $documentId, mixed $workflowId): bool
	{
		return true;
	}

	/** @inheritDoc */
	public static function unlockDocument(mixed $documentId, mixed $workflowId): bool
	{
		return true;
	}

	/** @inheritDoc */
	public static function isDocumentLocked(mixed $documentId, mixed $workflowId): bool
	{
		return false;
	}

	/** @inheritDoc */
	public static function getDocumentForHistory(mixed $documentId, mixed $historyIndex): ?array
	{
		return null;
	}

	/** @inheritDoc */
	public static function getAllowableOperations(mixed $documentType): array
	{
		return [];
	}

	/** @inheritDoc */
	public static function getAllowableUserGroups(mixed $documentType, mixed $withExtended = false): array
	{
		return [];
	}

	/** @inheritDoc */
	public static function getUsersFromUserGroup(mixed $group, mixed $documentId): array
	{
		return [];
	}

	private static function getDocumentContext(mixed $documentId, mixed $documentType = null): array
	{
		if ($documentId === null || $documentId === '')
		{
			throw new \CBPArgumentNullException('documentId');
		}
		if (!is_int($documentId) && !is_string($documentId))
		{
			throw new \CBPArgumentTypeException('documentId', 'int');
		}
		$id = self::toPositiveInt($documentId);
		if ($id === null)
		{
			throw new \CBPArgumentOutOfRangeException('documentId', null);
		}
		$element = \CIBlockElement::GetList(
			[],
			['ID' => $id, 'SHOW_NEW' => 'Y', 'SHOW_HISTORY' => 'Y'],
			false,
			false,
			['ID', 'IBLOCK_ID'],
		)->Fetch();
		$product = ProductTable::getList([
			'select' => ['ID', 'TYPE'],
			'filter' => ['=ID' => $id],
		])->fetch();
		if (!$element || !$product || (int)$product['TYPE'] !== ProductTable::TYPE_OFFER)
		{
			throw new \CBPArgumentNullException('documentId');
		}
		$iblockId = self::toPositiveInt($element['IBLOCK_ID']);
		if ($documentType !== null && self::getIblockId($documentType) !== $iblockId)
		{
			throw new \CBPArgumentOutOfRangeException('documentType', null);
		}
		$context = self::getSkuContext($iblockId);
		$context['ID'] = $id;

		return $context;
	}

	private static function getTypeContext(mixed $documentType): array
	{
		return self::getSkuContext(self::getIblockId($documentType));
	}

	private static function getIblockId(mixed $documentType): int
	{
		if (!is_string($documentType))
		{
			throw new \CBPArgumentTypeException('documentType', 'string');
		}
		if (preg_match('/^iblock_([1-9][0-9]*)$/D', $documentType, $matches) !== 1)
		{
			throw new \CBPArgumentOutOfRangeException('documentType', null);
		}
		$id = self::toPositiveInt($matches[1]);
		if ($id === null)
		{
			throw new \CBPArgumentOutOfRangeException('documentType', null);
		}

		return $id;
	}

	private static function getSkuContext(?int $iblockId): array
	{
		$sku = $iblockId === null ? false : \CCatalogSku::GetInfoByOfferIBlock($iblockId);
		if (
			!$sku
			|| self::toPositiveInt($sku['IBLOCK_ID'] ?? null) !== $iblockId
			|| self::toPositiveInt($sku['PRODUCT_IBLOCK_ID'] ?? null) === null
			|| self::toPositiveInt($sku['SKU_PROPERTY_ID'] ?? null) === null
		)
		{
			throw new \CBPArgumentOutOfRangeException('documentType', null);
		}
		$propertyId = (int)$sku['SKU_PROPERTY_ID'];
		$property = \CIBlockProperty::GetList([], ['ID' => $propertyId, 'IBLOCK_ID' => $iblockId])->Fetch();
		if (
			!$property
			|| (int)$property['IBLOCK_ID'] !== $iblockId
			|| $property['MULTIPLE'] !== 'N'
			|| $property['PROPERTY_TYPE'] !== 'E'
			|| (int)$property['LINK_IBLOCK_ID'] !== (int)$sku['PRODUCT_IBLOCK_ID']
		)
		{
			throw new \CBPArgumentOutOfRangeException('documentType', null);
		}

		return [
			'IBLOCK_ID' => $iblockId,
			'SKU_PROPERTY_ID' => $propertyId,
		];
	}

	private static function toPositiveInt(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}
		if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1)
		{
			return null;
		}
		$maximum = (string)PHP_INT_MAX;
		if (strlen($value) > strlen($maximum) || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0))
		{
			return null;
		}

		return (int)$value;
	}

	private static function getParentId(mixed $value): ?int
	{
		if ($value === null || $value === false || $value === '')
		{
			return null;
		}
		$id = self::toPositiveInt($value);
		if ($id === null)
		{
			throw new \CBPArgumentOutOfRangeException('PARENT_ID', null);
		}

		return $id;
	}

	private static function isReadOperation(mixed $operation): bool
	{
		return in_array($operation, [
			\CBPCanUserOperateOperation::ReadDocument,
			\CBPCanUserOperateOperation::ViewWorkflow,
		], true);
	}

	private static function canRead(int $userId, int $iblockId, ?int $documentId = null): bool
	{
		$user = UserTable::query()
			->setSelect(['ID'])
			->where('ID', $userId)
			->setLimit(1)
			->fetch()
		;
		if (!$user)
		{
			return false;
		}
		$userGroups = array_map('intval', \CUser::GetUserGroup($userId));
		if (
			in_array(1, $userGroups, true)
			|| (Loader::includeModule('bitrix24') && \CBitrix24::IsPortalAdmin($userId))
		)
		{
			return true;
		}
		$controller = AccessController::getInstance($userId);
		if (!self::canReadCatalog($userId, $controller))
		{
			return false;
		}
		if (\CIBlock::GetArrayByID($iblockId, 'RIGHTS_MODE') !== 'E')
		{
			$permissions = \CIBlock::GetGroupPermissions($iblockId);
			foreach ($userGroups as $groupId)
			{
				if (($permissions[$groupId] ?? 'D') >= 'R')
				{
					return true;
				}
			}

			return false;
		}
		$rights = $documentId === null
			? new \CIBlockRights($iblockId)
			: new \CIBlockElementRights($iblockId, $documentId);
		$userCodes = array_fill_keys(\CAccess::GetUserCodesArray($userId), true);
		$userCodes['AU'] = true;
		$isCreator = null;
		foreach ($rights->GetRights(['operations' => ['element_read']]) as $right)
		{
			if ($right['GROUP_CODE'] === 'CR')
			{
				if ($documentId === null)
				{
					continue;
				}
				if ($isCreator === null)
				{
					$element = ElementTable::query()
						->setSelect(['CREATED_BY'])
						->where('ID', $documentId)
						->where('IBLOCK_ID', $iblockId)
						->setLimit(1)
						->fetch()
					;
					$isCreator = (int)($element['CREATED_BY'] ?? 0) === $userId;
				}
				if ($isCreator)
				{
					return true;
				}
			}
			elseif (isset($userCodes[$right['GROUP_CODE']]))
			{
				return true;
			}
		}

		return false;
	}

	private static function canReadCatalog(int $userId, AccessController $controller): bool
	{
		if ($controller->isLegacyAccessMode())
		{
			$user = new \CUser();

			return $user->CanDoOperation(ActionDictionary::ACTION_CATALOG_READ, $userId)
				|| $user->CanDoOperation(ActionDictionary::ACTION_PRICE_EDIT, $userId)
				|| $user->CanDoOperation(ActionDictionary::ACTION_CATALOG_VIEW, $userId);
		}

		return $controller->check(ActionDictionary::ACTION_CATALOG_READ)
			|| $controller->check(ActionDictionary::ACTION_PRICE_EDIT)
			|| $controller->check(ActionDictionary::ACTION_CATALOG_VIEW);
	}
}
