<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertySectionDto;
use Bitrix\Catalog\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\OrmQueryStructureConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\PropertyCatalogBoundary;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Iblock\SectionPropertyTable;
use Bitrix\Iblock\SectionTable;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use CIBlockSectionPropertyLink;

/**
 * Smart filter settings of a product property for catalog.product.property.section.*.
 *
 * The row has no own id: the primary key is (IBLOCK_ID, SECTION_ID, PROPERTY_ID), so a row is
 * addressed by the pair (propertyId, sectionId). Engine addressed it by propertyId alone and read
 * an arbitrary row when the property had several; here the section is part of the address, and the
 * same address is used for reading back the result of a write.
 */
final class ProductPropertySectionService
{
	private const IBLOCK_ID = 'IBLOCK_ID';

	/** Settings of the whole iblock, the only level Engine could address. */
	private const IBLOCK_LEVEL_SECTION = 0;

	/**
	 * The composite primary in full and in its own order, so the sort is covered by the key:
	 * a single column of it does not order rows of one property.
	 */
	private const DEFAULT_ORDER = [
		self::IBLOCK_ID => 'ASC',
		'SECTION_ID' => 'ASC',
		'PROPERTY_ID' => 'ASC',
	];

	/** DTO field => ORM column, written as Y/N. */
	private const BOOLEAN_COLUMNS = [
		'smartFilter' => 'SMART_FILTER',
		'displayExpanded' => 'DISPLAY_EXPANDED',
	];

	/**
	 * The switched off state of these flags is stored as NULL rather than as 'N':
	 * CIBlockSectionPropertyLink::Set() passes false for a flag being switched off and
	 * CDatabase::PrepareUpdate() writes false as NULL, while a row created without the flag never
	 * gets a value at all. The mapper reads NULL as false, so a filter by false must read it too.
	 */
	private const NULLABLE_FLAG_FIELDS = ['smartFilter', 'displayExpanded'];

	/** Written as is: the domain sanitizes FILTER_HINT and accepts any DISPLAY_TYPE. */
	private const STRING_COLUMNS = ['DISPLAY_TYPE', 'FILTER_HINT'];

	private readonly OrmQueryStructureConverter $queryConverter;

	public function __construct(
		private readonly AccessSupport $accessSupport,
	)
	{
		// The whole composite primary is always read: it addresses the row and orders the page.
		$this->queryConverter = new OrmQueryStructureConverter(
			ProductPropertySectionDto::class,
			array_keys(self::DEFAULT_ORDER),
			nullableFlagFields: self::NULLABLE_FLAG_FIELDS,
		);
	}

	public function list(
		?SelectStructure $select,
		?FilterStructure $filter,
		?OrderStructure $order,
		?PaginationStructure $pagination,
	): Result
	{
		return $this->read($select, $filter, $order, $pagination);
	}

	public function get(
		int $propertyId,
		int $sectionId = self::IBLOCK_LEVEL_SECTION,
		?SelectStructure $select = null,
	): Result
	{
		$address = (new FilterStructure())
			->where('propertyId', $propertyId)
			->where('sectionId', $sectionId)
		;

		$read = $this->read($select, $address, null, PaginationStructure::create(['limit' => 1]));
		if (!$read->isSuccess())
		{
			return $read;
		}

		foreach ($read->getData()['items'] as $item)
		{
			return ServiceResult::success(['item' => $item]);
		}

		return ServiceResult::notFound($propertyId);
	}

	/**
	 * Domain upsert: the client neither knows nor needs to know whether the row exists. Fields left
	 * out keep their current value, the iblock always comes from the property, and the write is
	 * confirmed by reading the addressed row back.
	 */
	public function set(int $propertyId, int $sectionId, ProductPropertySectionDto $dto): Result
	{
		// The read gate comes first: without it the answers below tell a caller with no catalog
		// rights whether a property exists and whether it belongs to a catalog.
		$read = $this->accessSupport->ensurePropertyRead();
		if (!$read->isSuccess())
		{
			return $read;
		}

		$property = $this->loadProperty($propertyId);
		if ($property === null)
		{
			return ServiceResult::notFound($propertyId);
		}

		$iblockId = (int)$property[self::IBLOCK_ID];
		if (!$this->accessSupport->isCatalogIblock($iblockId))
		{
			return ServiceResult::notFound($propertyId);
		}

		// Engine reused the read gate here, so smart filter settings of a whole iblock were
		// writable under catalog_read alone.
		$access = $this->accessSupport->ensurePropertyModify($iblockId);
		if (!$access->isSuccess())
		{
			return $access;
		}

		// The domain joins section and property without relating them, so a section of a foreign
		// iblock would silently produce a row belonging nowhere.
		if ($sectionId !== self::IBLOCK_LEVEL_SECTION && !$this->isSectionOfIblock($sectionId, $iblockId))
		{
			return ServiceResult::validation([
				new Error('Section ' . $sectionId . ' does not belong to the iblock of property ' . $propertyId),
			]);
		}

		$fields = DtoFieldsConverter::toOrmFields($dto);

		$flags = $this->findFlagErrors($fields);
		if ($flags !== [])
		{
			return ServiceResult::validation($flags);
		}

		$link = $this->toDomainFields($fields);
		$link[self::IBLOCK_ID] = $iblockId;

		CIBlockSectionPropertyLink::Set($sectionId, $propertyId, $link);

		// Straight after the write: the domain method reports nothing, so anything it did manage to
		// store must not stay behind a stale cache, including on the failure branch below.
		PropertyCacheCleaner::clearByIblockId($iblockId);

		// The domain method returns nothing and stays silent when it writes nothing, so the row
		// itself is the only evidence of the write.
		$written = $this->get($propertyId, $sectionId);
		if (!$written->isSuccess())
		{
			return ServiceResult::validation([
				new Error('Failed to save the section settings of property ' . $propertyId),
			]);
		}

		return $written;
	}

	/**
	 * The catalog boundary is added as a separate nested group, so an OR
	 * in the client filter cannot reach settings of a non-catalog iblock.
	 */
	private function read(
		?SelectStructure $select,
		?FilterStructure $filter,
		?OrderStructure $order,
		?PaginationStructure $pagination,
	): Result
	{
		$access = $this->accessSupport->ensurePropertyRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$unsupportedFilter = PropertyCatalogBoundary::findUnsupportedNegation($filter);
		if ($unsupportedFilter !== null)
		{
			return ServiceResult::validation($unsupportedFilter);
		}

		$query = SectionPropertyTable::query()
			->setSelect($this->queryConverter->toSelect($select))
			->setOrder($this->toOrderColumns($order))
			->setLimit($pagination?->getLimit() ?? PaginationStructure::DEFAULT_LIMIT)
			->setOffset($pagination?->getOffset() ?? 0)
		;

		$clientFilter = $this->queryConverter->toFilter($filter);
		if ($clientFilter !== null)
		{
			$query->where($clientFilter);
		}

		// The row carries its own IBLOCK_ID, but the domain does not keep it equal to the iblock of
		// the property: CIBlockSectionPropertyLink::CheckProperty() takes it from the section and
		// joins section and property without relating them, CIBlockProperty::Update() moves a
		// property to another iblock without touching the rows already written. So the boundary
		// goes through PROPERTY.IBLOCK_ID, as it did in Engine. The join is by the primary key of
		// b_iblock_property, so the default order still runs along the primary key of this table.
		$query->addFilter(
			null,
			PropertyCatalogBoundary::forPropertyChild($this->accessSupport->getCatalogIblockIds()),
		);

		return ServiceResult::success(['items' => $query->fetchCollection()->getAll()]);
	}

	/**
	 * @return array<string, string>
	 */
	private function toOrderColumns(?OrderStructure $order): array
	{
		if ($order === null || $order->getList() === [])
		{
			return self::DEFAULT_ORDER;
		}

		return $this->queryConverter->toOrder($order);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return list<Error>
	 */
	private function findFlagErrors(array $fields): array
	{
		$errors = [];
		foreach (self::BOOLEAN_COLUMNS as $name => $column)
		{
			if (array_key_exists($column, $fields) && !is_bool($fields[$column]))
			{
				$errors[] = new Error('Field `' . $name . '` must be a boolean');
			}
		}

		return $errors;
	}

	/**
	 * Only the fields the client sent: everything else keeps its stored value.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function toDomainFields(array $fields): array
	{
		$link = [];

		foreach (self::BOOLEAN_COLUMNS as $column)
		{
			if (array_key_exists($column, $fields))
			{
				$link[$column] = $fields[$column] ? 'Y' : 'N';
			}
		}

		foreach (self::STRING_COLUMNS as $column)
		{
			if (array_key_exists($column, $fields))
			{
				$link[$column] = $fields[$column];
			}
		}

		return $link;
	}

	private function isSectionOfIblock(int $sectionId, int $iblockId): bool
	{
		$row = SectionTable::getRow([
			'select' => ['ID'],
			'filter' => ['=ID' => $sectionId, '=IBLOCK_ID' => $iblockId],
		]);

		return $row !== null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function loadProperty(int $propertyId): ?array
	{
		return PropertyTable::getRow([
			'select' => ['ID', self::IBLOCK_ID],
			'filter' => ['=ID' => $propertyId],
		]);
	}
}
