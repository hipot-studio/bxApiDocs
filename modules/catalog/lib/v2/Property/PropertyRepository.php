<?php

namespace Bitrix\Catalog\v2\Property;

use Bitrix\Catalog\v2\BaseEntity;
use Bitrix\Catalog\v2\BaseIblockElementEntity;
use Bitrix\Catalog\v2\PropertyValue\PropertyValueFactory;
use Bitrix\Catalog\v2\Section\HasSectionCollection;
use Bitrix\Iblock\PropertyEnumerationTable;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Collection;

/**
 * Class PropertyRepository
 *
 * @package Bitrix\Catalog\v2\Property
 *
 * !!! This API is in alpha stage and is not stable. This is subject to change at any time without notice.
 * @internal
 */
class PropertyRepository implements PropertyRepositoryContract
{
	protected PropertyFactory $factory;
	private PropertyValueFactory $propertyValueFactory;

	private array $propertyWithoutLink = [];

	public function __construct(PropertyFactory $factory, PropertyValueFactory $propertyValueFactory)
	{
		$this->factory = $factory;
		$this->propertyValueFactory = $propertyValueFactory;
	}

	public function getEntityById(int $id): ?BaseEntity
	{
		if ($id <= 0)
		{
			throw new \OutOfRangeException($id);
		}

		$entities = $this->getEntitiesBy([
			'filter' => [
				'=ID' => $id,
			],
		]);

		return reset($entities) ?: null;
	}

	public function getEntitiesBy($params, array $propertySettings = []): array
	{
		$entities = [];

		$sortedSettings = [];
		foreach ($propertySettings as $setting)
		{
			if ((int)$setting['ID'] > 0)
			{
				$sortedSettings[(int)$setting['ID']] = $setting;
			}
		}

		foreach ($this->getList((array)$params) as $elementId => $properties)
		{
			if (!is_array($properties))
			{
				continue;
			}

			foreach ($properties as $propertyId => $item)
			{
				$settings = [];
				if (isset($sortedSettings[$propertyId]))
				{
					$settings = $sortedSettings[$propertyId];
					$settings['IBLOCK_ELEMENT_ID'] = $elementId;
				}
				$entities[] = $this->createEntity($item, $settings);
			}
		}

		return $entities;
	}

	public function save(BaseEntity ...$entities): Result
	{
		$result = new Result();

		/** @var \Bitrix\Catalog\v2\BaseIblockElementEntity $parentEntity */
		$parentEntity = null;
		$props = [];
		$fileIdsToDelete = [];
		$savedFileIds = $this->loadSavedFileIdsForEntities($entities);

		/** @var \Bitrix\Catalog\v2\Property\Property $property */
		foreach ($entities as $property)
		{
			if ($parentEntity && $parentEntity !== $property->getParent())
			{
				$result->addError(new Error('Saving should only be done with properties of a common parent.'));
			}

			if ($parentEntity === null)
			{
				$parentEntity = $property->getParent();
			}

			$valueCollection = $property->getPropertyValueCollection();

			$propertyId = $property->getId();
			$variationImages = $property->getVariationImageValuesForSave();
			if ($variationImages !== null)
			{
				$allowedFileIds = array_merge($savedFileIds[$propertyId] ?? [], $property->getTrustedFileIds());
				$preparedImages = self::prepareVariationImagesForSave($variationImages, $allowedFileIds);
				if ($preparedImages === null)
				{
					$result->addError(new Error('Invalid file value for variation gallery.'));
				}
				else
				{
					$props[$propertyId] = $preparedImages;
				}
				continue;
			}
			$props[$propertyId] = $valueCollection->toArray();

			if ($property->getPropertyType() === PropertyTable::TYPE_FILE)
			{
				$isComplexId = $property->isStorageSeparate() && !$property->isMultiple();
				$allowedFileIds = array_merge($savedFileIds[$propertyId] ?? [], $property->getTrustedFileIds());
				$isForeignValueDropped = false;
				foreach ($props[$propertyId] as $id => $prop)
				{
					$value = $prop['VALUE'] ?? null;
					if (is_array($value))
					{
						$value = self::prepareFileArrayValue($value, is_numeric($id));
						if ($value === null)
						{
							unset($props[$propertyId][$id]);
							$isForeignValueDropped = true;

							continue;
						}
						$prop['VALUE'] = $value;
						$props[$propertyId][$id] = $prop;
					}
					elseif (self::isForeignFileValue($value, $allowedFileIds))
					{
						unset($props[$propertyId][$id]);
						$isForeignValueDropped = true;

						continue;
					}

					if (is_numeric($id))
					{
						if ($isComplexId)
						{
							unset($props[$propertyId][$id]);
							$id = $id . ':' . $propertyId;
						}

						$props[$propertyId][$id] = \CIBlock::makeFilePropArray(
							$prop,
							$prop['VALUE'] === '',
							$prop['DESCRIPTION'],
							['allow_file_id' => true],
						);
						$fileId = self::getFileIdFromValue($prop['VALUE']);
						if ($fileId !== null)
						{
							$fileIdsToDelete[] = $fileId;
						}
					}
				}

				foreach ($valueCollection->getRemovedItems() as $removed)
				{
					if ($removed->isNew())
					{
						continue;
					}

					$fieldsToDelete = \CIBlock::makeFilePropArray($removed->getFields(), true);
					$props[$propertyId][$removed->getId()] = $fieldsToDelete;
				}

				if ($isForeignValueDropped && empty($props[$propertyId]))
				{
					unset($props[$propertyId]);
				}
			}
		}

		if (!$parentEntity)
		{
			$result->addError(new Error('Parent entity not found while saving properties.'));
		}

		if (!($parentEntity instanceof BaseIblockElementEntity))
		{
			$result->addError(new Error(sprintf(
				'Parent entity of property must be an instance of {%s}.',
				BaseIblockElementEntity::class
			)));
		}

		if (!empty($props) && $result->isSuccess())
		{
			$elementId = $parentEntity->getId();
			$element = new \CIBlockElement();
			$res = $element->update(
				$elementId,
				[
					'PROPERTY_VALUES' => $props,
				]
			);
			if (!$res)
			{
				$result->addError(new Error($element->getLastError()));
			}
			else
			{
				$ipropValues = new \Bitrix\Iblock\InheritedProperty\ElementValues(
					\CIBlockElement::GetIBlockByID($elementId),
					$elementId
				);
				$ipropValues->clearValues();
				unset($ipropValues);

				foreach ($fileIdsToDelete as $fileIdToDelete)
				{
					\CFile::Delete($fileIdToDelete);
				}
			}
		}

		return $result;
	}

	public function delete(BaseEntity ...$entities): Result
	{
		return new Result();
	}

	private static function prepareVariationImagesForSave(array $images, array $allowedFileIds): ?array
	{
		foreach ($images as $id => $image)
		{
			if (is_array($image))
			{
				if (!is_array($image['VALUE'] ?? null) || empty($image['VALUE']['tmp_name']))
				{
					return null;
				}
				$file = self::prepareFileArrayValue($image['VALUE'], false);
				if ($file === null)
				{
					return null;
				}
				$images[$id] = ['VALUE' => $file, 'DESCRIPTION' => $image['DESCRIPTION'] ?? null];
			}
			elseif (self::getFileIdFromValue($image) === null || self::isForeignFileValue($image, $allowedFileIds))
			{
				return null;
			}
		}

		return $images;
	}

	/**
	 * @param BaseEntity[] $entities
	 * @return array<int, int[]>
	 */
	private function loadSavedFileIdsForEntities(array $entities): array
	{
		$parent = null;
		$propertyIds = [];

		/** @var \Bitrix\Catalog\v2\Property\Property $property */
		foreach ($entities as $property)
		{
			if ($property->getPropertyType() !== PropertyTable::TYPE_FILE)
			{
				continue;
			}

			$parent ??= $property->getParent();
			foreach ($property->getPropertyValueCollection()->toArray() as $value)
			{
				if (self::getFileIdFromValue($value['VALUE'] ?? null) !== null)
				{
					$propertyIds[] = $property->getId();
					break;
				}
			}
		}

		if (empty($propertyIds) || !($parent instanceof BaseIblockElementEntity))
		{
			return [];
		}

		return $this->loadSavedFileIds($parent, $propertyIds);
	}

	/**
	 * @param BaseIblockElementEntity $parent
	 * @param int[] $propertyIds
	 * @return array<int, int[]>
	 */
	private function loadSavedFileIds(BaseIblockElementEntity $parent, array $propertyIds): array
	{
		$elementId = (int)$parent->getId();
		if ($elementId <= 0 || empty($propertyIds))
		{
			return [];
		}

		$elements = $this->getList([
			'filter' => [
				'IBLOCK_ID' => $parent->getIblockId(),
				'ID' => $elementId,
				'PROPERTY_ID' => $propertyIds,
			],
		]);

		$result = [];
		foreach ($elements[$elementId] ?? [] as $propertyId => $values)
		{
			foreach ($values as $value)
			{
				$fileId = (int)($value['VALUE'] ?? 0);
				if ($fileId > 0)
				{
					$result[(int)$propertyId][] = $fileId;
				}
			}
		}

		return $result;
	}

	/**
	 * Any non-empty scalar value is foreign unless it is the id of an allowed file: paths, urls
	 * and ids with a suffix are never passed to the legacy api.
	 */
	private static function isForeignFileValue(mixed $value, array $savedFileIds): bool
	{
		if ($value === null || $value === '')
		{
			return false;
		}

		$fileId = self::getFileIdFromValue($value);
		if ($fileId === null)
		{
			return true;
		}

		return !in_array($fileId, array_map('intval', $savedFileIds), true);
	}

	private static function getFileIdFromValue(mixed $value): ?int
	{
		if (is_int($value))
		{
			$fileId = $value;
		}
		elseif (is_string($value) && preg_match('/^\d+$/D', $value))
		{
			$fileId = (int)$value;
		}
		else
		{
			return null;
		}

		return $fileId > 0 ? $fileId : null;
	}

	/**
	 * Prepares a file array (an upload or a copy) for the legacy api. Returns null if the value must be dropped.
	 *
	 * The legacy api deletes the file from old_file and saves any local tmp_name of a new value,
	 * so a new value may not delete anything and may only take a file from the upload or temporary directories.
	 * An existing value is normalized by \CIBlock::makeFilePropArray later.
	 */
	private static function prepareFileArrayValue(array $value, bool $isExistingValue): ?array
	{
		unset($value['old_file']);
		if ($isExistingValue)
		{
			return $value;
		}

		if (isset($value['del']) && $value['del'] !== '')
		{
			return null;
		}

		$tmpName = $value['tmp_name'] ?? '';
		if (!is_string($tmpName))
		{
			return null;
		}
		if ($tmpName === '' || is_uploaded_file($tmpName) || self::isAllowedLocalFile($tmpName))
		{
			return $value;
		}

		return null;
	}

	private static function isAllowedLocalFile(string $path): bool
	{
		$realPath = realpath($path);
		if ($realPath === false)
		{
			return false;
		}

		$roots = [
			\CTempFile::GetAbsoluteRoot(),
			$_SERVER['DOCUMENT_ROOT'] . '/' . Option::get('main', 'upload_dir', 'upload'),
		];
		foreach ($roots as $root)
		{
			$realRoot = realpath($root);
			if ($realRoot !== false && str_starts_with($realPath, rtrim($realRoot, '/\\') . DIRECTORY_SEPARATOR))
			{
				return true;
			}
		}

		return false;
	}

	private function getPropertyIteratorForEntity(BaseIblockElementEntity $entity, array $params = []): \Generator
	{
		$disabledPropertyIds = $params['filter']['!PROPERTY_ID'] ?? [];
		unset($params['filter']['!PROPERTY_ID']);

		if ($entity->isNew())
		{
			$entityFields = [];
		}
		else
		{
			$params['filter']['IBLOCK_ID'] = $entity->getIblockId();
			$params['filter']['ID'] = $entity->getId();
			$result = $this->getList($params);
			$entityFields = $result[$entity->getId()] ?? [];
		}

		yield from $this->loadCollection($entityFields, $entity, $disabledPropertyIds);
	}

	public function getCollectionByParent(BaseIblockElementEntity $entity): PropertyCollection
	{
		$callback = function (array $params) use ($entity) {
			yield from $this->getPropertyIteratorForEntity($entity, $params);
		};

		return
			$this->factory
				->createCollection()
				->setIteratorCallback($callback)
		;
	}

	protected function getList(array $params): array
	{
		$result = [];

		$filter = $params['filter'] ?? [];
		$propertyFilter = [];

		if (isset($filter['PROPERTY_ID']))
		{
			$propertyFilter['ID'] = $filter['PROPERTY_ID'];
			unset($filter['PROPERTY_ID']);
		}
		if (isset($filter['PROPERTY_CODE']))
		{
			$propertyFilter['ID'] = $this->getPropertyIdByCode($filter['IBLOCK_ID'], $filter['PROPERTY_CODE']);
			if (!$propertyFilter['ID'])
			{
				return [];
			}
			unset($filter['PROPERTY_CODE']);
		}

		$propertyValuesIterator = \CIBlockElement::getPropertyValues($filter['IBLOCK_ID'], $filter, true, $propertyFilter);
		while ($propertyValues = $propertyValuesIterator->fetch())
		{
			$descriptions = $propertyValues['DESCRIPTION'] ?? [];
			$propertyValueIds = $propertyValues['PROPERTY_VALUE_ID'] ?? [];
			$elementId = $propertyValues['IBLOCK_ELEMENT_ID'];
			unset($propertyValues['IBLOCK_ELEMENT_ID'], $propertyValues['PROPERTY_VALUE_ID'], $propertyValues['DESCRIPTION']);

			$entityFields = [];
			// ToDo empty properties with false (?: '') or null?
			foreach ($propertyValues as $id => $value)
			{
				$entityFields[$id] = [];
				$description = $descriptions[$id] ?? null;

				if ($value !== false || $description !== null)
				{
					if (is_array($value))
					{
						foreach ($value as $key => $item)
						{
							$fields = [
								'VALUE' => $item ?? '',
								'DESCRIPTION' => empty($description[$key]) ? null : $description[$key],
							];

							if (isset($propertyValueIds[$id][$key]))
							{
								$fields['ID'] = $propertyValueIds[$id][$key];
							}

							$entityFields[$id][$key] = $fields;
						}
					}
					else
					{
						$fields = [
							'VALUE' => $value ?? '',
							'DESCRIPTION' => empty($descriptions[$id]) ? null : $descriptions[$id],
						];

						if (isset($propertyValueIds[$id]))
						{
							$fields['ID'] = $propertyValueIds[$id];
						}

						$entityFields[$id][] = $fields;
					}
				}
			}

			$result[$elementId] = $entityFields;
		}

		return $result;
	}

	private function getPropertyIdByCode(int $iblockId, string $code): ?int
	{
		$propertyData = \Bitrix\Iblock\PropertyTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=CODE' => $code,
				'=IBLOCK_ID' => $iblockId,
			],
			'cache' => [
				'ttl' => 86400,
			],
		]);

		return isset($propertyData['ID']) ? (int)$propertyData['ID'] : null;
	}

	public function createCollection(): PropertyCollection
	{
		return $this->factory->createCollection();
	}

	protected function loadCollection(array $entityFields, BaseIblockElementEntity $parent, array $disabledPropertyIds): \Generator
	{
		$propertySettings = [];

		if ($parent instanceof HasSectionCollection)
		{
			$linkedPropertyIds = $this->getLinkedPropertyIds($parent->getIblockId(), $parent);
			if (!empty($linkedPropertyIds))
			{
				$linkedPropertyIds = array_diff($linkedPropertyIds, $disabledPropertyIds);
				if (!empty($linkedPropertyIds))
				{
					$propertySettings = $this->getPropertiesSettingsByFilter([
						'@ID' => $linkedPropertyIds,
					]);
				}
			}
		}
		else
		{
			// variation properties don't use any section links right now
			$propertySettings = $this->getPropertiesSettingsByFilter([
				'=IBLOCK_ID' => $parent->getIblockId(),
				'!ID' => $disabledPropertyIds,
			]);
		}

		foreach ($propertySettings as $settings)
		{
			$fields = $entityFields[$settings['ID']] ?? [];
			$settings['IBLOCK_ELEMENT_ID'] = $parent->getId();

			yield $this->createEntity($fields, $settings);
		}
	}

	protected function getLinkedPropertyIds(int $iblockId, HasSectionCollection $parent): array
	{
		$linkedPropertyIds = [$this->loadPropertyIdsWithoutAnyLink($iblockId)];

		if ($parent->getSectionCollection()->isEmpty())
		{
			$linkedPropertyIds[] = array_keys(\CIBlockSectionPropertyLink::getArray($iblockId));
		}

		/** @var \Bitrix\Catalog\v2\Section\Section $section */
		foreach ($parent->getSectionCollection() as $section)
		{
			$linkedPropertyIds[] = array_keys(\CIBlockSectionPropertyLink::getArray($iblockId, $section->getValue()));
		}

		if (!empty($linkedPropertyIds))
		{
			$linkedPropertyIds = array_merge(...$linkedPropertyIds);
			Collection::normalizeArrayValuesByInt($linkedPropertyIds, false);
			$linkedPropertyIds = array_unique($linkedPropertyIds);
		}

		return $linkedPropertyIds;
	}

	private function loadPropertyIdsWithoutAnyLink(int $iblockId): array
	{
		if (!isset($this->propertyWithoutLink[$iblockId]))
		{
			$this->propertyWithoutLink[$iblockId] = [];
			$iterator = PropertyTable::getList([
				'select' => ['ID'],
				'filter' => [
					'=IBLOCK_ID' => $iblockId,
					'==SECTION_LINK.SECTION_ID' => null,
				],
				'runtime' => [
					new ReferenceField(
						'SECTION_LINK',
						'\Bitrix\Iblock\SectionPropertyTable',
						[
							'=this.ID' => 'ref.PROPERTY_ID',
							'=this.IBLOCK_ID' => 'ref.IBLOCK_ID',
						],
						['join_type' => 'LEFT']
					),
				],
			]);
			while ($row = $iterator->fetch())
			{
				$this->propertyWithoutLink[$iblockId][] = (int)$row['ID'];
			}
			unset($row, $iterator);
		}

		return $this->propertyWithoutLink[$iblockId];
	}

	public function getPropertiesSettingsByFilter(array $filter): array
	{
		$settings = PropertyTable::getList([
			'select' => ['*'],
			'filter' => $filter,
			'order' => [
				'SORT' => 'ASC',
				'ID' => 'ASC',
			],
		])
			->fetchAll()
			;

		return $this->loadEnumSettings($settings);
	}

	protected function prepareField(array $fields, array $settings): array
	{
		foreach ($fields as &$field)
		{
			if (!empty($settings['USER_TYPE']))
			{
				$userType = \CIBlockProperty::GetUserType($settings['USER_TYPE']);

				if (isset($userType['ConvertFromDB']))
				{
					$field = call_user_func($userType['ConvertFromDB'], $settings, $field);
				}
			}
		}

		return $fields;
	}

	protected function prepareSettings(array $settings): array
	{
		if (isset($settings['USER_TYPE_SETTINGS_LIST']))
		{
			$settings['USER_TYPE_SETTINGS'] = $settings['USER_TYPE_SETTINGS_LIST'];
			unset($settings['USER_TYPE_SETTINGS_LIST']);
		}

		return $settings;
	}

	public function createEntity(array $fields = [], array $settings = []): Property
	{
		$entity = $this->factory->createEntity();

		if ($settings)
		{
			$settings = $this->prepareSettings($settings);
			$fields = $this->prepareField($fields, $settings);
			$entity->setSettings($settings);
		}

		$propertyValueCollection = $this->propertyValueFactory->createCollection();
		$propertyValueCollection->initValues($fields);

		$entity->setPropertyValueCollection($propertyValueCollection);

		return $entity;
	}

	private function loadEnumSettings(array $settings): array
	{
		if (empty($settings))
		{
			return $settings;
		}

		$enumIds = [];
		foreach ($settings as $setting)
		{
			if ($setting['PROPERTY_TYPE'] === PropertyTable::TYPE_LIST)
			{
				$enumIds[] = $setting['ID'];
			}
		}
		if (empty($enumIds))
		{
			return $settings;
		}

		$enumSettings = PropertyEnumerationTable::getList([
			'select' => [
				'ID',
				'PROPERTY_ID',
			],
			'filter' => [
				'@PROPERTY_ID' => $enumIds,
				'=DEF' => 'Y',
			],
		])
			->fetchAll()
		;
		$enumSettings = array_column($enumSettings, 'ID', 'PROPERTY_ID');

		if (!empty($enumSettings))
		{
			foreach ($settings as &$setting)
			{
				if (isset($enumSettings[$setting['ID']]))
				{
					$setting['DEFAULT_VALUE'] = $enumSettings[$setting['ID']];
				}
			}
		}

		return $settings;
	}
}
