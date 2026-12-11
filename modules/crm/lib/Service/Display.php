<?php

namespace Bitrix\Crm\Service;

use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskPresentationProvider;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskValueParser;
use Bitrix\Crm\Service\Display\Field;
use Bitrix\Crm\Service\Display\Field\RichTextUserField;
use Bitrix\Crm\Service\Display\Options;

class Display
{
	/** @var $displayedFields Field[] */
	protected $displayedFields = [];
	/** @var $displayOptions Options */
	protected $displayOptions;
	protected $entityTypeId;
	private $skipEmptyFields = true;

	protected $items = [];

	public function __construct(int $entityTypeId, array $displayedFields, Options $displayOptions = null)
	{
		$this->entityTypeId = $entityTypeId;
		$this->displayedFields = $displayedFields;

		$this->displayOptions = $displayOptions ?? (new Options());
	}

	public function setDisplayOptions(Options $options): Display
	{
		$this->displayOptions = $options;

		return $this;
	}

	public function skipEmptyFields(bool $skipEmptyFields): Display
	{
		$this->skipEmptyFields = $skipEmptyFields;

		return $this;
	}

	public function addItem(int $itemId, array $itemFieldsValues): Display
	{
		$this->items[$itemId] = $itemFieldsValues;

		return $this;
	}

	public function setItems(array $items): Display
	{
		$this->items = $items;

		return $this;
	}

	public function getValue(int $itemId, string $fieldName)
	{
		$values = $this->getValues($itemId);

		return $values[$fieldName] ?? null;
	}

	public function getValues(int $itemId): ?array
	{
		$allValues = $this->getAllValues();

		return $allValues[$itemId] ?? null;
	}

	public function getAllValues(): array
	{
		return $this->processValues($this->items);
	}

	public function processValuesForFields(array $items, array $fieldIds): array
	{
		$display = clone $this;
		$display->displayedFields = array_intersect_key(
			$this->displayedFields,
			array_fill_keys($fieldIds, true),
		);

		return $display->processValues($items);
	}

	public function processValues(array $items): array
	{
		$linkedValuesIds = [];

		$result = [];
		/**
		 * @var $displayedField Field
		 */
		foreach ($this->displayedFields as $fieldId => $displayedField)
		{
			$displayedField->setEntityTypeId($this->entityTypeId);
			foreach ($items as $itemId => $item)
			{
				$fieldValue = $items[$itemId][$fieldId] ?? null;
				if ($displayedField->useLinkedEntities())
				{
					$displayedField->prepareLinkedEntities(
						$linkedValuesIds,
						$fieldValue,
						$itemId,
						$fieldId
					);
				}
			}
		}

		$linkedEntitiesValues = (!empty($linkedValuesIds) ? $this->loadLinkedEntitiesValues($linkedValuesIds) : []);
		try
		{
			$this->prepareRichTextPresentations($items);

			/**
			 * @var $displayedField Field
			 */
			foreach ($this->displayedFields as $fieldId => $displayedField)
			{
				$isExportContext = $displayedField->isExportContext();
				$restrictedValueReplacer = (
					$isExportContext
						? $this->displayOptions->getRestrictedValueTextReplacer()
						: $this->displayOptions->getRestrictedValueHtmlReplacer()
				);

				if ($displayedField->useLinkedEntities())
				{
					$displayedField->setLinkedEntitiesValues($linkedEntitiesValues[$displayedField->getType()] ?? null);
				}

				foreach ($items as $itemId => $item)
				{
					$fieldValue = $items[$itemId][$fieldId] ?? null;
					if ($displayedField->isValueEmpty($fieldValue))
					{
						if ($displayedField->isMultiple() && $displayedField->isUserField())
						{
							$result[$itemId][$fieldId] = ''; // multiple user fields should be converted from empty array to empty string
						}

						if ($this->skipEmptyFields)
						{
							continue;
						}
					}

					if (!isset($result[$itemId]) && $displayedField->isMultiple())
					{
						$result[$itemId] = [];
					}

					$result[$itemId][$fieldId] = ($displayedField->isMultiple() ? [] : '');

					if ($this->isRestrictedField($itemId, $fieldId))
					{
						$result[$itemId][$fieldId] = $restrictedValueReplacer;
						if (!empty($restrictedValueReplacer) && !$isExportContext)
						{
							$displayedField->setWasRenderedAsHtml(true);
						}
						continue;
					}

					$displayedField->prepareField();
					$displayedField->setItemContext($item);

					$result[$itemId][$fieldId] = $displayedField->getFormattedValue(
						$fieldValue,
						$itemId,
						$this->displayOptions
					);
				}

				$displayedField->clearItemContext();
			}

			return $result;
		}
		finally
		{
			foreach ($this->displayedFields as $field)
			{
				if ($field instanceof RichTextUserField)
				{
					$field->clearPresentations();
				}
				$field->clearItemContext();
			}
		}
	}

	private function prepareRichTextPresentations(array $items): void
	{
		$requests = [];
		$locations = [];
		$expectedEntityId = \CCrmOwnerType::ResolveUserFieldEntityID($this->entityTypeId);
		foreach ($this->displayedFields as $fieldId => $field)
		{
			if (!$field instanceof RichTextUserField)
			{
				continue;
			}
			$field->clearPresentations();
			if (
				!($field->isGridContext() || $field->isKanbanContext())
				|| $this->displayOptions->isShowOnlyText()
			)
			{
				continue;
			}

			$params = $field->getUserFieldParams();
			if (
				(int)($params['ID'] ?? 0) <= 0
				|| ($params['ENTITY_ID'] ?? null) !== $expectedEntityId
				|| ($params['FIELD_NAME'] ?? null) !== $fieldId
				|| ($params['USER_TYPE_ID'] ?? null) !== RichTextUserField::TYPE
			)
			{
				continue;
			}

			foreach ($items as $itemId => $item)
			{
				if (!is_int($itemId) || $itemId <= 0 || $this->isRestrictedField((string)$itemId, (string)$fieldId))
				{
					continue;
				}
				$values = $item[$fieldId] ?? null;
				$values = $field->isMultiple() && is_array($values) ? array_values($values) : [$values];
				foreach ($values as $valueIndex => $value)
				{
					if (!is_string($value) || $value === '')
					{
						continue;
					}
					if (stripos($value, '[disk') === false)
					{
						continue;
					}
					$parsed = DiskValueParser::parseCached($value);
					$field->setPresentation($itemId, $valueIndex, $parsed, []);
					if ($parsed->uniqueFileIds === [])
					{
						continue;
					}
					$key = count($requests);
					$requests[$key] = [
						'itemId' => $itemId,
						'ufId' => (int)$params['ID'],
						'fileIds' => $parsed->uniqueFileIds,
					];
					$locations[$key] = [$fieldId, $itemId, $valueIndex, $parsed];
				}
			}
		}

		if ($requests === [])
		{
			return;
		}
		$presentations = $this->createRichTextPresentationProvider()->presentMany($this->entityTypeId, $requests);
		foreach ($locations as $key => [$fieldId, $itemId, $valueIndex, $parsed])
		{
			$this->displayedFields[$fieldId]->setPresentation(
				$itemId,
				$valueIndex,
				$parsed,
				$presentations[$key] ?? [],
			);
		}
	}

	protected function createRichTextPresentationProvider(): DiskPresentationProvider
	{
		return new DiskPresentationProvider();
	}

	/**
	 * Load values for special fields
	 * @param array $linkedValuesIds
	 * @return array
	 */
	protected function loadLinkedEntitiesValues(array $linkedValuesIds): array
	{
		$linkedEntitiesValues = [];
		foreach ($linkedValuesIds as $fieldType => $linkedEntity)
		{
			$field = Field::createByType($fieldType);
			$field->setEntityTypeId($this->entityTypeId);

			// collect multi data
			$field->loadLinkedEntities($linkedEntitiesValues, $linkedEntity);
		}

		return $linkedEntitiesValues;
	}

	/**
	 * @param string $itemId
	 * @param string $fieldId
	 * @return bool
	 */
	protected function isRestrictedField(string $itemId, string $fieldId): bool
	{
		$restrictedItemIds = $this->displayOptions->getRestrictedItemIds();
		$restrictedFieldsToShow = $this->displayOptions->getRestrictedFieldsToShow();

		return (in_array($itemId, $restrictedItemIds) && !in_array($fieldId, $restrictedFieldsToShow));
	}
}
