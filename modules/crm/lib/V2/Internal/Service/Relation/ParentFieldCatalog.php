<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Relation;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\Relation\ParentField;
use Bitrix\Main\Localization\Loc;
use CCrmOwnerType;

final class ParentFieldCatalog
{
	private const EXCLUDED_FIELDS = [
		Item::FIELD_NAME_ID,
		Item::FIELD_NAME_TITLE,
		Item::FIELD_NAME_XML_ID,
		Item::FIELD_NAME_PREVIOUS_STAGE_ID,
		Item::FIELD_NAME_PRODUCTS,
	];

	/**
	 * Client bindings of the parent are not displayed in its card as separate fields, but are shown as columns.
	 */
	private const CLIENT_FIELDS = [
		Item::FIELD_NAME_COMPANY_ID,
		Item::FIELD_NAME_CONTACT_ID,
	];

	private const PRODUCT_ROW_FIELD_TYPE = 'crm_product_row';

	private readonly ParentRelationAvailability $availability;

	public function __construct(?ParentRelationAvailability $availability = null)
	{
		$this->availability = $availability ?? new ParentRelationAvailability();
	}

	/**
	 * @return array<string, ParentField> by column id, in the order of the field collection of the parent
	 */
	public function getFields(int $childEntityTypeId, int $parentEntityTypeId, ?int $userId = null): array
	{
		$userId ??= Container::getInstance()->getContext()->getUserId();

		$availableParents = $this->availability->getAvailableParentEntityTypeIds($childEntityTypeId, $userId);
		if (!in_array($parentEntityTypeId, $availableParents, true))
		{
			return [];
		}

		$factory = Container::getInstance()->getFactory($parentEntityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$visibleUserFieldNames = $this->getVisibleUserFieldNames($factory, $userId);
		$relationTitle = (string)CCrmOwnerType::GetDescription($parentEntityTypeId);

		$result = [];
		foreach ($factory->getFieldsCollection() as $field)
		{
			if ($field->isUserField())
			{
				if (!isset($visibleUserFieldNames[$field->getName()]))
				{
					continue;
				}
			}
			elseif (!$this->isDisplayableBaseField($field))
			{
				continue;
			}

			$parentField = $this->makeParentField($factory, $field, $relationTitle);
			$result[$parentField->columnId] = $parentField;
		}

		return $result;
	}

	public function getFieldByColumnId(int $childEntityTypeId, string $columnId, ?int $userId = null): ?ParentField
	{
		$parsed = ParentField::parseColumnId($columnId);
		if ($parsed === null)
		{
			return null;
		}

		return $this->getFields($childEntityTypeId, $parsed['parentEntityTypeId'], $userId)[$columnId] ?? null;
	}

	private function isDisplayableBaseField(Field $field): bool
	{
		$fieldName = $field->getName();

		if (
			in_array($fieldName, self::EXCLUDED_FIELDS, true)
			|| ParentFieldManager::isParentFieldName($fieldName)
			|| $field->getType() === self::PRODUCT_ROW_FIELD_TYPE
			|| $field->isHidden()
		)
		{
			return false;
		}

		return $field->isDisplayed() || in_array($fieldName, self::CLIENT_FIELDS, true);
	}

	/**
	 * @return array<string, true>
	 */
	private function getVisibleUserFieldNames(Factory $factory, int $userId): array
	{
		$userFields = [];
		foreach ($factory->getFieldsCollection() as $field)
		{
			if ($field->isUserField())
			{
				$userFields[$field->getName()] = $field->getUserField();
			}
		}

		if (empty($userFields))
		{
			return [];
		}

		return array_fill_keys(array_keys(VisibilityManager::getVisibleUserFields($userFields, $userId)), true);
	}

	private function makeParentField(Factory $factory, Field $field, string $relationTitle): ParentField
	{
		$fieldName = $field->getName();
		$shortTitle = $field->getTitle();

		return new ParentField(
			parentEntityTypeId: $factory->getEntityTypeId(),
			fieldName: $fieldName,
			shortTitle: $shortTitle,
			fullTitle: (string)Loc::getMessage('CRM_RELATION_PARENT_FIELD_FULL_TITLE', [
				'#FIELD#' => $shortTitle,
				'#RELATION#' => $relationTitle,
			]),
			isUserField: $field->isUserField(),
			fieldInfo: $field->isUserField() ? $field->getUserField() : $field->toArray(),
		);
	}
}
