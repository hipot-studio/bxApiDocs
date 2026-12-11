<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Relation;

use Bitrix\Crm\Field\Collection;
use Bitrix\Crm\Item;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display;
use Bitrix\Crm\Service\Display\Field;
use Bitrix\Crm\Service\Display\Options;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\ItemList\ItemPagePreloader;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Internal\Entity\Relation\ParentField;
use Bitrix\Crm\V2\Internal\Entity\Relation\ParentFieldValue;
use Bitrix\Main\ArgumentException;

final class ParentFieldValueLoader
{
	private const GRID_DELIMITER = '<br />';
	private const EXPORT_DELIMITER = ', ';

	/**
	 * Values of the fields of parent items, formatted in the context of the parent type.
	 * A parent the user cannot read, or that does not exist, gets no key. In the export context a parent
	 * the user cannot export gets no key either.
	 *
	 * @param int[] $parentIds
	 * @param ParentField[] $fields fields of the relation, as ParentFieldCatalog gives them
	 * @param string $context Field::GRID_CONTEXT or Field::EXPORT_CONTEXT
	 *
	 * @return array<int, array<string, ParentFieldValue>> by parent id, then by column id
	 */
	public function load(
		int $parentEntityTypeId,
		array $parentIds,
		array $fields,
		string $context,
		?int $userId = null,
	): array
	{
		if ($context !== Field::GRID_CONTEXT && $context !== Field::EXPORT_CONTEXT)
		{
			throw new ArgumentException('Only grid and export contexts are supported', 'context');
		}

		$parentIds = array_values(array_unique(array_filter(
			array_map('intval', $parentIds),
			static fn(int $id): bool => $id > 0,
		)));
		$factory = Container::getInstance()->getFactory($parentEntityTypeId);
		if (empty($parentIds) || $factory === null)
		{
			return [];
		}

		$fields = $this->filterExistingFields($parentEntityTypeId, $fields, $factory->getFieldsCollection());
		if (empty($fields))
		{
			return [];
		}

		$fieldNames = array_map(static fn(ParentField $field): string => $field->fieldName, $fields);
		$items = $factory->getItemsFilteredByPermissions(
			[
				'select' => array_values(array_unique([Item::FIELD_NAME_ID, ...$fieldNames])),
				'filter' => ['@' . Item::FIELD_NAME_ID => $parentIds],
			],
			$userId,
			$context === Field::EXPORT_CONTEXT ? UserPermissions::OPERATION_EXPORT : UserPermissions::OPERATION_READ,
		);
		if (empty($items))
		{
			return [];
		}

		(new ItemPagePreloader())->preload($factory, $items, $fieldNames, false);

		$encodedFields = array_filter($fields, $this->isDecodedByDisplay(...));
		$itemsData = [];
		$stageNames = [];
		foreach ($items as $item)
		{
			$itemsData[$item->getId()] = $this->getItemData(
				$item,
				$fields,
				$encodedFields,
				$factory->isCategoriesSupported(),
			);
			if (isset($fields[Item::FIELD_NAME_STAGE_ID]) && $factory->isCategoriesSupported())
			{
				$stageNames[$item->getId()] = $this->getStageName($factory, $item);
			}
		}

		return $this->format($parentEntityTypeId, $itemsData, $fields, $context, $stageNames);
	}

	/**
	 * @param ParentField[] $fields
	 *
	 * @return array<string, ParentField> by field name
	 */
	private function filterExistingFields(
		int $parentEntityTypeId,
		array $fields,
		Collection $collection,
	): array
	{
		$result = [];
		foreach ($fields as $field)
		{
			if (
				$field instanceof ParentField
				&& $field->parentEntityTypeId === $parentEntityTypeId
				&& $collection->hasField($field->fieldName)
			)
			{
				$result[$field->fieldName] = $field;
			}
		}

		return $result;
	}

	/**
	 * @param array<string, ParentField> $fields by field name
	 * @param array<string, ParentField> $encodedFields fields whose values Display decodes, by field name
	 */
	private function getItemData(Item $item, array $fields, array $encodedFields, bool $isCategoriesSupported): array
	{
		$data = [Item::FIELD_NAME_ID => $item->getId()];
		if ($isCategoriesSupported)
		{
			// stages are resolved by the category of the item
			$data[Item::FIELD_NAME_CATEGORY_ID] = $item->getCategoryId();
		}

		foreach (array_keys($fields) as $fieldName)
		{
			$value = $item->get($fieldName);
			$data[$fieldName] = isset($encodedFields[$fieldName]) ? $this->encodeUserFieldValue($value) : $value;
		}

		return $data;
	}

	/**
	 * Display decodes the values of user fields, it expects them encoded as GetNext() of the lists gives.
	 * Single values are decoded by Field::renderSingleValue(). Multiple values are decoded only where the
	 * grid formatting (the export follows it) of the Display field takes them through
	 * Field::getPreparedArrayValues() or renders them one by one; BaseSimpleField and NumberField pass them
	 * to the user field renderer as is, which encodes them itself.
	 */
	private function isDecodedByDisplay(ParentField $field): bool
	{
		if (!$field->isUserField)
		{
			return false;
		}

		$displayField = $field->createDisplayField();
		if (!$displayField->isMultiple())
		{
			return true;
		}

		$gridFormatter = (new \ReflectionMethod($displayField, 'getFormattedValueForGrid'))->getDeclaringClass();

		return in_array(
			$gridFormatter->getName(),
			[Field::class, Field\StringField::class, Field\RichTextUserField::class],
			true,
		);
	}

	private function encodeUserFieldValue(mixed $value): mixed
	{
		if (is_string($value))
		{
			return htmlspecialcharsbx($value);
		}

		if (is_array($value))
		{
			return array_map($this->encodeUserFieldValue(...), $value);
		}

		return $value;
	}

	/**
	 * Display resolves a stage among the stages of the default category only.
	 * Stages of a category are loaded by the factory once per hit.
	 */
	private function getStageName(Factory $factory, Item $item): ?string
	{
		$stageId = (string)$item->getStageId();
		if ($stageId === '')
		{
			return null;
		}

		return $factory->getStageFromCategory($item->getCategoryId(), $stageId)?->getName();
	}

	/**
	 * Values are formatted by Display of the parent type in the requested context. In the grid the value is
	 * the HTML of Display as is, in the export it is plain text.
	 * Options of the deal list (grid id, filter fields, file url template) are not passed on purpose:
	 * the employee widget would otherwise filter the list of deals by a field of the parent.
	 * Parents restricted by the tariff limit of web form results get the replacers of the restriction
	 * instead of the hidden fields, as in the list of the parent type.
	 *
	 * @param array<int, array<string, mixed>> $itemsData
	 * @param array<string, ParentField> $fields by field name
	 * @param array<int, string|null> $stageNames names of the stages of the items by item id
	 *
	 * @return array<int, array<string, ParentFieldValue>>
	 */
	private function format(
		int $parentEntityTypeId,
		array $itemsData,
		array $fields,
		string $context,
		array $stageNames,
	): array
	{
		$delimiter = $context === Field::EXPORT_CONTEXT ? self::EXPORT_DELIMITER : self::GRID_DELIMITER;
		$options = (new Options())->setMultipleFieldsDelimiter($delimiter);

		$restriction = RestrictionManager::getWebFormResultsRestriction();
		if (!$restriction->hasPermission())
		{
			$restriction->prepareDisplayOptions($parentEntityTypeId, array_keys($itemsData), $options);
		}

		$restrictedIds = array_flip(array_map('intval', $options->getRestrictedItemIds()));
		if (empty($restrictedIds))
		{
			return $this->formatItems($parentEntityTypeId, $itemsData, $fields, $context, $options, false, $stageNames);
		}

		// Display marks a field as rendered as HTML for every item once it puts the HTML replacer into one
		// of them, so the restricted parents are formatted apart from the others.
		$values = $this->formatItems(
			$parentEntityTypeId,
			array_diff_key($itemsData, $restrictedIds),
			$fields,
			$context,
			$options,
			false,
			$stageNames,
		);
		$values += $this->formatItems(
			$parentEntityTypeId,
			array_intersect_key($itemsData, $restrictedIds),
			$fields,
			$context,
			$options,
			true,
			$stageNames,
		);

		$result = [];
		foreach (array_keys($itemsData) as $parentId)
		{
			$result[$parentId] = $values[$parentId];
		}

		return $result;
	}

	/**
	 * @param array<int, array<string, mixed>> $itemsData
	 * @param array<string, ParentField> $fields by field name
	 * @param bool $isRestricted all the items are restricted by the options
	 * @param array<int, string|null> $stageNames names of the stages of the items by item id
	 *
	 * @return array<int, array<string, ParentFieldValue>>
	 */
	private function formatItems(
		int $parentEntityTypeId,
		array $itemsData,
		array $fields,
		string $context,
		Options $options,
		bool $isRestricted,
		array $stageNames,
	): array
	{
		if (empty($itemsData))
		{
			return [];
		}

		$isExport = $context === Field::EXPORT_CONTEXT;
		$delimiter = $options->getMultipleFieldsDelimiter();

		$displayFields = [];
		foreach ($fields as $fieldName => $field)
		{
			$displayField = $field->createDisplayField()->setContext($context);
			if ($isExport && $displayField->isUserField() && $displayField->getType() === 'money')
			{
				$displayField->setDisplayRawValue(true);
			}
			$displayFields[$fieldName] = $displayField;
		}

		$displayValues = (new Display($parentEntityTypeId, $displayFields, $options))
			->setItems($itemsData)
			->getAllValues()
		;

		$result = [];
		foreach (array_keys($itemsData) as $parentId)
		{
			foreach ($fields as $fieldName => $field)
			{
				$value = $displayValues[$parentId][$fieldName] ?? '';
				$value = is_array($value) ? implode($delimiter, $value) : (string)$value;
				$isMasked = $isRestricted && !in_array($fieldName, $options->getRestrictedFieldsToShow(), true);

				$stageName = $fieldName === Item::FIELD_NAME_STAGE_ID ? ($stageNames[$parentId] ?? null) : null;

				if ($isMasked)
				{
					// the replacer of the restriction: markup in the grid, plain text in the export
					$result[$parentId][$field->columnId] = new ParentFieldValue($value, !$isExport && $value !== '');
				}
				elseif ($stageName !== null)
				{
					// the stage of the category of the parent, encoded in the grid as Display encodes statuses
					$result[$parentId][$field->columnId] = new ParentFieldValue(
						$isExport ? $stageName : htmlspecialcharsbx($stageName),
						!$isExport && $stageName !== '',
					);
				}
				elseif ($isExport)
				{
					$displayField = $displayFields[$fieldName];
					$result[$parentId][$field->columnId] = new ParentFieldValue(
						$this->toExportText(
							$value,
							$displayField->wasRenderedAsHtml(),
							!($displayField instanceof Field\RichTextUserField),
						),
						false,
					);
				}
				else
				{
					$result[$parentId][$field->columnId] = new ParentFieldValue(
						$value,
						$value !== '' && $displayFields[$fieldName]->wasRenderedAsHtml(),
					);
				}
			}
		}

		return $result;
	}

	/**
	 * In the export context Display gives text already encoded for HTML output (user names, user fields,
	 * statuses); it is turned back into the source text, the consumer encodes it for its own output.
	 * The rich text is exported by Display as the source text already, it is not decoded again.
	 */
	private function toExportText(string $value, bool $wasRenderedAsHtml, bool $isEncoded): string
	{
		if ($wasRenderedAsHtml)
		{
			$value = strip_tags($value);
		}

		if ($isEncoded)
		{
			$value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		return trim($value);
	}
}
