<?php

namespace Bitrix\Catalog\v2\Property;

use Bitrix\Catalog\v2\BaseEntity;
use Bitrix\Catalog\v2\Fields\FieldStorage;
use Bitrix\Catalog\v2\HasSettingsTrait;
use Bitrix\Catalog\v2\Image\MorePhotoImage;
use Bitrix\Catalog\v2\PropertyValue\HasPropertyValueCollection;
use Bitrix\Catalog\v2\PropertyValue\PropertyValueCollection;
use Bitrix\Catalog\v2\PropertyFeature\PropertyFeatureRepositoryContract;
use Bitrix\Catalog\v2\PropertyFeature\PropertyFeatureCollection;
use Bitrix\Catalog\v2\PropertyFeature\PropertyFeature;
use Bitrix\Catalog\v2\Sku\BaseSku;
use Bitrix\Iblock;
use Bitrix\Iblock\IblockTable;
use Bitrix\Main\Application;
use Bitrix\Main\NotSupportedException;
use Bitrix\Main\Result;

/**
 * Class Property
 *
 * @package Bitrix\Catalog\v2\Property
 *
 * !!! This API is in alpha stage and is not stable. This is subject to change at any time without notice.
 * @internal
 */
class Property extends BaseEntity implements HasPropertyValueCollection
{
	use HasSettingsTrait;

	/** @var \Bitrix\Catalog\v2\PropertyValue\PropertyValueCollection */
	protected $propertyValueCollection;
	/** @var PropertyFeatureRepositoryContract */
	protected $propertyFeatureRepository;
	/** @var PropertyFeatureCollection */
	protected $propertyFeatureCollection;
	private ?array $variationImageValuesForSave = null;
	/** @var int[] */
	private array $trustedFileIds = [];

	public function __construct(
		PropertyRepositoryContract $productRepository,
		PropertyFeatureRepositoryContract $propertyFeatureRepository
	)
	{
		parent::__construct($productRepository);
		$this->settings = new FieldStorage();
		$this->propertyFeatureRepository = $propertyFeatureRepository;
	}

	public function getPropertyValueCollection(): PropertyValueCollection
	{
		return $this->propertyValueCollection;
	}

	public function setPropertyValueCollection(PropertyValueCollection $propertyValueCollection): self
	{
		$propertyValueCollection->setParent($this);

		$this->propertyValueCollection = $propertyValueCollection;

		return $this;
	}

	/**
	 * @return PropertyFeatureCollection|PropertyFeature[]
	 */
	public function getPropertyFeatureCollection(): PropertyFeatureCollection
	{
		if ($this->propertyFeatureCollection === null)
		{
			// ToDo make lazy load like sku collection with iterator callback?
			$this->setPropertyFeatureCollection($this->loadPropertyFeatureCollection());
		}

		return $this->propertyFeatureCollection;
	}

	/**
	 * @return PropertyFeatureCollection|PropertyFeature[]
	 */
	protected function loadPropertyFeatureCollection(): PropertyFeatureCollection
	{
		return $this->propertyFeatureRepository->getCollectionByParent($this);
	}

	public function setPropertyFeatureCollection(PropertyFeatureCollection $propertyFeatureCollection): self
	{
		$propertyFeatureCollection->setParent($this);

		$this->propertyFeatureCollection = $propertyFeatureCollection;

		return $this;
	}

	public function getId(): ?int
	{
		return (int)$this->getSetting('ID') ?: null;
	}

	public function setId(int $id): BaseEntity
	{
		throw new NotSupportedException('Property ID can\'t be modified.');
	}

	public function getCode(): string
	{
		return (string)$this->getSetting('CODE');
	}

	public function getName()
	{
		return $this->getSetting('NAME');
	}

	public function getDefaultValue()
	{
		$defaultValue = $this->getSetting('DEFAULT_VALUE');

		if (
			!empty($defaultValue)
			&& $this->getPropertyType() === 'S'
			&& $this->getUserType() === 'HTML'
		)
		{
			$defaultValue = CheckSerializedData($defaultValue)
				? unserialize($defaultValue, ['allowed_classes' => false])
				: null;
		}

		return $defaultValue;
	}

	public function getPropertyType()
	{
		return $this->getSetting('PROPERTY_TYPE');
	}

	public function getUserType()
	{
		return $this->getSetting('USER_TYPE');
	}

	public function getListType()
	{
		return $this->getSetting('LIST_TYPE');
	}

	public function isRequired(): bool
	{
		return $this->getSetting('IS_REQUIRED') === 'Y';
	}

	public function isMultiple(): bool
	{
		return $this->getSetting('MULTIPLE') === 'Y';
	}

	public function isActive(): bool
	{
		return $this->getSetting('ACTIVE') === 'Y';
	}

	public function isPublic(): bool
	{
		$featureCollection = $this->getPropertyFeatureCollection();
		$detailFeature = $featureCollection->findByFeatureId(Iblock\Model\PropertyFeature::FEATURE_ID_DETAIL_PAGE_SHOW);
		if (!$detailFeature || !$detailFeature->isEnabled())
		{
			return false;
		}

		$listFeature = $featureCollection->findByFeatureId(Iblock\Model\PropertyFeature::FEATURE_ID_LIST_PAGE_SHOW);
		if (!$listFeature || !$listFeature->isEnabled())
		{
			return false;
		}

		return true;
	}

	public function isFileType(): bool
	{
		return (
			$this->getPropertyType() === 'F'
			|| $this->getUserType() === 'FileMan'
			|| $this->getUserType() === 'DiskFile'
		);
	}

	public function isStorageSeparate(): bool
	{
		return (int)$this->getSetting('VERSION') === IblockTable::PROPERTY_STORAGE_SEPARATE;
	}

	public function supportsVariationImageDescriptions(): bool
	{
		$parent = $this->getParent();

		return $parent instanceof BaseSku
			&& !$parent->isSimple()
			&& $this->getCode() === MorePhotoImage::CODE
			&& $this->isActive()
			&& $this->getPropertyType() === Iblock\PropertyTable::TYPE_FILE
			&& (string)$this->getUserType() === ''
			// Only separate single-value storage has an optional description column.
			&& (!$this->isStorageSeparate() || $this->isMultiple() || $this->getSetting('WITH_DESCRIPTION') === 'Y');
	}

	/** @return int[] */
	public function prepareVariationImageValuesForSave(array $images): array
	{
		$bindingsByFileId = [];
		foreach ($this->getPropertyValueCollection()->toArray() as $id => $fields)
		{
			if (is_numeric($id) && is_numeric($fields['VALUE']) && (int)$fields['VALUE'] > 0)
			{
				$bindingsByFileId[(int)$fields['VALUE']] = $id;
			}
		}

		$this->variationImageValuesForSave = [];
		$retainedFileIds = [];
		$newIndex = 0;
		foreach ($images as $image)
		{
			if (is_array($image))
			{
				$this->variationImageValuesForSave['n' . $newIndex++] = $image;
				continue;
			}

			if (!is_int($image) && (!is_string($image) || !preg_match('/^\d+$/D', $image)))
			{
				continue;
			}

			$fileId = (int)$image;
			if (isset($bindingsByFileId[$fileId]))
			{
				$bindingId = $bindingsByFileId[$fileId];
				if ($this->isStorageSeparate() && !$this->isMultiple())
				{
					$bindingId .= ':' . $this->getId();
				}
				$this->variationImageValuesForSave[$bindingId] = $fileId;
				$retainedFileIds[] = $fileId;
			}
		}

		return $retainedFileIds;
	}

	public function getVariationImageValuesForSave(): ?array
	{
		return $this->variationImageValuesForSave;
	}

	/** @return array<int, ?string> */
	public function getVariationImageDescriptions(): array
	{
		$variation = $this->getParent();
		if (!$this->supportsVariationImageDescriptions() || !$variation->getId())
		{
			return [];
		}

		$rows = \CIBlockElement::GetProperty(
			$variation->getIblockId(),
			$variation->getId(),
			'value_id',
			'asc',
			['ID' => $this->getId(), 'EMPTY' => 'N'],
		);
		$descriptions = [];
		while ($row = $rows->Fetch())
		{
			$descriptions[(int)$row['VALUE']] = $row['DESCRIPTION'];
		}

		return $descriptions;
	}

	/**
	 * Call within the variation save transaction to hold the binding locks until commit.
	 *
	 * @param array<int, ?string> $descriptions
	 * @param array<int, ?string>|null $expectedDescriptions
	 * @param int[] $fileIdsToDetach
	 */
	public function saveVariationImageDescriptions(
		array $descriptions,
		?array $expectedDescriptions = null,
		array $fileIdsToDetach = [],
	): bool
	{
		$variation = $this->getParent();
		$connection = Application::getConnection();
		if (!$this->supportsVariationImageDescriptions() || !$variation->getId())
		{
			return false;
		}

		$elementId = $variation->getId();
		$element = $connection->query("SELECT ID FROM b_iblock_element WHERE ID = {$elementId} FOR UPDATE")->fetch();
		if (!$element)
		{
			return false;
		}

		$iblockId = $variation->getIblockId();
		$propertyId = $this->getId();
		$separate = $this->isStorageSeparate();
		$single = $separate && !$this->isMultiple();
		$singleTable = 'b_iblock_element_prop_s' . $iblockId;
		$table = $separate ? 'b_iblock_element_prop_m' . $iblockId : 'b_iblock_element_property';
		$scope = "IBLOCK_ELEMENT_ID = {$elementId}";
		if ($single)
		{
			$table = $singleTable;
			$valueColumn = "PROPERTY_{$propertyId}";
			$descriptionColumn = "DESCRIPTION_{$propertyId}";
			$columns = "{$valueColumn} AS FILE_ID, {$descriptionColumn} AS DESCRIPTION";
		}
		else
		{
			$scope .= " AND IBLOCK_PROPERTY_ID = {$propertyId}";
			$descriptionColumn = 'DESCRIPTION';
			$columns = 'ID, VALUE AS FILE_ID, DESCRIPTION';
		}

		$rows = $connection->query("SELECT {$columns} FROM {$table} WHERE {$scope} FOR UPDATE")->fetchAll();
		$bindings = array_filter(
			array_column($rows, null, 'FILE_ID'),
			static fn ($id) => (int)$id > 0,
			ARRAY_FILTER_USE_KEY,
		);
		if (array_diff_key($descriptions, $bindings) || array_diff($fileIdsToDetach, array_keys($bindings)))
		{
			return false;
		}
		if ($expectedDescriptions !== null && count($bindings) !== count($expectedDescriptions))
		{
			return false;
		}
		foreach ($expectedDescriptions ?? [] as $fileId => $expectedDescription)
		{
			if (!isset($bindings[$fileId]) || $bindings[$fileId]['DESCRIPTION'] !== $expectedDescription)
			{
				return false;
			}
		}

		$changed = !empty($fileIdsToDetach);
		// Detach the DB bindings now. The native writer must not delete files before the card commits.
		foreach ($fileIdsToDetach as $fileId)
		{
			if ($single)
			{
				$connection->queryExecute(
					"UPDATE {$table} SET {$valueColumn} = NULL, {$descriptionColumn} = NULL WHERE {$scope}",
				);
			}
			else
			{
				$id = (int)$bindings[$fileId]['ID'];
				$connection->queryExecute("DELETE FROM {$table} WHERE {$scope} AND ID = {$id}");
			}
		}

		$sqlHelper = $connection->getSqlHelper();
		foreach ($descriptions as $fileId => $description)
		{
			$binding = $bindings[$fileId];
			if ($binding['DESCRIPTION'] !== $description)
			{
				$value = $description === null ? 'NULL' : "'" . $sqlHelper->forSql($description, 255) . "'";
				$where = $single ? $scope : $scope . ' AND ID = ' . (int)$binding['ID'];
				$connection->queryExecute("UPDATE {$table} SET {$descriptionColumn} = {$value} WHERE {$where}");
				$changed = true;
			}
		}

		if ($changed && $separate && !$single)
		{
			// The single-value table also caches the multiple values of this property.
			$connection->queryExecute(
				"UPDATE {$singleTable} SET PROPERTY_{$propertyId} = NULL WHERE IBLOCK_ELEMENT_ID = {$elementId}",
			);
		}
		if ($changed)
		{
			$now = $sqlHelper->getCurrentDateTimeFunction();
			$connection->queryExecute("UPDATE b_iblock_element SET TIMESTAMP_X = {$now} WHERE ID = {$elementId}");
			\CIBlock::clearIblockTagCache($iblockId);
		}

		return true;
	}

	/** @param int[] $fileIds */
	public function deleteDetachedVariationImages(array $fileIds): void
	{
		$variation = $this->getParent();
		$iblockId = $variation->getIblockId();
		foreach ($fileIds as $fileId)
		{
			$reference = \CIBlockElement::GetList(
				[],
				['IBLOCK_ID' => $iblockId, '=PROPERTY_' . $this->getId() => $fileId, 'CHECK_PERMISSIONS' => 'N'],
				false,
				['nTopCount' => 1],
				['ID'],
			)->Fetch();
			if (!$reference)
			{
				\CIBlockElement::DeleteFile($fileId, false, 'PROPERTY', $variation->getId(), $iblockId);
			}
		}
	}

	/**
	 * Marks file IDs as allowed for this property, e.g. files verified or uploaded by the file control.
	 *
	 * @param array $fileIds
	 * @return $this
	 *
	 * @internal
	 */
	public function addTrustedFileIds(array $fileIds): self
	{
		foreach ($fileIds as $fileId)
		{
			if (!is_scalar($fileId) || !is_numeric($fileId))
			{
				continue;
			}

			$fileId = (int)$fileId;
			if ($fileId > 0)
			{
				$this->trustedFileIds[$fileId] = $fileId;
			}
		}

		return $this;
	}

	/**
	 * @return int[]
	 *
	 * @internal
	 */
	public function getTrustedFileIds(): array
	{
		return array_values($this->trustedFileIds);
	}

	public function saveInternal(): Result
	{
		return new Result();
	}

	public function deleteInternal(): Result
	{
		return new Result();
	}

	// ToDo rethink PropertyValueCollection saving and clearing
	public function clearChangedFields(): BaseEntity
	{
		parent::clearChangedFields();

		$this->getPropertyValueCollection()->clearChanged();

		return $this;
	}
}
