<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyFeatureDto;
use Bitrix\Catalog\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\OrmQueryStructureConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\PropertyCatalogBoundary;
use Bitrix\Catalog\Product\PropertyCatalogFeature;
use Bitrix\Iblock\PropertyFeatureTable;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Features of product properties for catalog.product.property.feature.*.
 *
 * Reading goes through PropertyFeatureTable with the catalog boundary added as a separate nested
 * group over the owning property; writing goes through the iblock domain API. Engine treated
 * `update` as an upsert over the (property, module, feature) triple and ignored the addressed row;
 * here the row is updated by its own id and the triple is fixed at creation.
 */
final class ProductPropertyFeatureService
{
	private const IBLOCK_ID = 'IBLOCK_ID';

	private const IS_ENABLED = 'IS_ENABLED';

	private const DUPLICATE_MESSAGE = 'The feature is already assigned to the property';

	/**
	 * The triple identifying a row: required on `add`, immutable afterwards.
	 *
	 * DTO field => ORM column.
	 */
	private const IDENTITY_COLUMNS = [
		'propertyId' => 'PROPERTY_ID',
		'moduleId' => 'MODULE_ID',
		'featureId' => 'FEATURE_ID',
	];

	private readonly OrmQueryStructureConverter $queryConverter;

	public function __construct(
		private readonly AccessSupport $accessSupport,
	)
	{
		// The primary is always read: the collection is built by it.
		$this->queryConverter = new OrmQueryStructureConverter(
			ProductPropertyFeatureDto::class,
			['ID'],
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

	public function get(int $id, ?SelectStructure $select = null): Result
	{
		$read = $this->read(
			$select,
			(new FilterStructure())->where('id', $id),
			null,
			PaginationStructure::create(['limit' => 1]),
		);
		if (!$read->isSuccess())
		{
			return $read;
		}

		foreach ($read->getData()['items'] as $item)
		{
			return ServiceResult::success(['item' => $item]);
		}

		return ServiceResult::notFound($id);
	}

	public function add(ProductPropertyFeatureDto $dto): Result
	{
		// The read gate comes first: without it the answers below tell a caller with no catalog
		// rights whether a property exists and whether it belongs to a catalog.
		$read = $this->accessSupport->ensurePropertyRead();
		if (!$read->isSuccess())
		{
			return $read;
		}

		$fields = DtoFieldsConverter::toOrmFields($dto);

		$missing = $this->findMissingRequired($fields);
		if ($missing !== [])
		{
			return ServiceResult::validation([
				new Error('Required fields: ' . implode(', ', $missing)),
			]);
		}

		$flag = $this->validateFlag($fields);
		if ($flag !== null)
		{
			return ServiceResult::validation($flag);
		}

		$propertyId = (int)$fields['PROPERTY_ID'];
		$property = $this->loadProperty($propertyId);
		if ($property === null)
		{
			return ServiceResult::validation([
				new Error('Property ' . $propertyId . ' does not exist'),
			]);
		}

		$iblockId = (int)$property[self::IBLOCK_ID];
		if (!$this->accessSupport->isCatalogIblock($iblockId))
		{
			return ServiceResult::validation([
				new Error('The specified property does not belong to a product catalog'),
			]);
		}

		$access = $this->accessSupport->ensurePropertyModify($iblockId);
		if (!$access->isSuccess())
		{
			return $access;
		}

		// The domain add is documented as not looking into the database, and the triple is unique
		// there: without this check the client would get a raw duplicate key error.
		$moduleId = trim((string)$fields['MODULE_ID']);
		$featureId = trim((string)$fields['FEATURE_ID']);
		if ($this->findByTriple($propertyId, $moduleId, $featureId) !== null)
		{
			return ServiceResult::validation([new Error(self::DUPLICATE_MESSAGE)]);
		}

		try
		{
			$addResult = PropertyCatalogFeature::addFeatures($propertyId, [[
				'MODULE_ID' => $moduleId,
				'FEATURE_ID' => $featureId,
				self::IS_ENABLED => $fields[self::IS_ENABLED] ? 'Y' : 'N',
			]]);
		}
		catch (DuplicateEntryException)
		{
			return ServiceResult::validation([new Error(self::DUPLICATE_MESSAGE)]);
		}

		if (!$addResult->isSuccess())
		{
			return ServiceResult::validation($addResult->getErrors());
		}

		$createdIds = $addResult->getData();
		$newId = (int)(reset($createdIds) ?: 0);

		PropertyCacheCleaner::clearByIblockId($iblockId);

		return $this->get($newId);
	}

	/**
	 * Honest update of the addressed row: only the state flag changes, the identifying triple does
	 * not. Engine upserted by the triple instead and returned the untouched row as a success.
	 */
	public function update(int $id, ProductPropertyFeatureDto $dto): Result
	{
		$access = $this->accessSupport->ensurePropertyRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$existing = $this->findExisting($id);
		if ($existing === null)
		{
			return ServiceResult::notFound($id);
		}

		$iblockId = (int)$existing[self::IBLOCK_ID];
		$modify = $this->accessSupport->ensurePropertyModify($iblockId);
		if (!$modify->isSuccess())
		{
			return $modify;
		}

		$fields = DtoFieldsConverter::toOrmFields($dto);

		$immutable = [];
		foreach (self::IDENTITY_COLUMNS as $name => $column)
		{
			if (array_key_exists($column, $fields))
			{
				$immutable[] = $name;
			}
		}
		if ($immutable !== [])
		{
			return ServiceResult::validation([
				new Error('Fields cannot be changed: ' . implode(', ', $immutable)),
			]);
		}

		if (!array_key_exists(self::IS_ENABLED, $fields))
		{
			return ServiceResult::validation([new Error('No fields to update')]);
		}

		$flag = $this->validateFlag($fields);
		if ($flag !== null)
		{
			return ServiceResult::validation($flag);
		}

		$updateResult = PropertyFeatureTable::update(
			$id,
			[self::IS_ENABLED => $fields[self::IS_ENABLED] ? 'Y' : 'N'],
		);
		// Engine tested the result object for truthiness, so a domain failure never reached the client.
		if (!$updateResult->isSuccess())
		{
			return ServiceResult::validation($updateResult->getErrors());
		}

		PropertyCacheCleaner::clearByIblockId($iblockId);

		return $this->get($id);
	}

	/**
	 * Features the property may be given: a domain reference book without row ids and without the
	 * current state, in the order the domain builds it (iblock features first).
	 */
	public function availableList(int $propertyId, ?PaginationStructure $pagination = null): Result
	{
		$access = $this->accessSupport->ensurePropertyRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$property = $this->loadProperty($propertyId);
		if (
			$property === null
			|| !$this->accessSupport->isCatalogIblock((int)$property[self::IBLOCK_ID])
		)
		{
			return ServiceResult::notFound($propertyId);
		}

		// The book is paged like every other list of the feature: a request without a pagination
		// block gets the same page size as one that asks for the default explicitly.
		$items = array_slice(
			PropertyCatalogFeature::getPropertyFeatureList($property),
			$pagination?->getOffset() ?? 0,
			$pagination?->getLimit() ?? PaginationStructure::DEFAULT_LIMIT,
		);

		return ServiceResult::success(['items' => $items]);
	}

	/**
	 * The catalog boundary is added as a separate nested group, so an OR
	 * in the client filter cannot reach features of a non-catalog iblock.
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

		$query = PropertyFeatureTable::query()
			->setSelect($this->queryConverter->toSelect($select))
			->setOrder($this->queryConverter->toOrder($order))
			->setLimit($pagination?->getLimit() ?? PaginationStructure::DEFAULT_LIMIT)
			->setOffset($pagination?->getOffset() ?? 0)
		;

		$clientFilter = $this->queryConverter->toFilter($filter);
		if ($clientFilter !== null)
		{
			$query->where($clientFilter);
		}

		$query->addFilter(
			null,
			PropertyCatalogBoundary::forPropertyChild($this->accessSupport->getCatalogIblockIds()),
		);

		return ServiceResult::success(['items' => $query->fetchCollection()->getAll()]);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return list<string>
	 */
	private function findMissingRequired(array $fields): array
	{
		$missing = [];
		foreach (self::IDENTITY_COLUMNS as $name => $column)
		{
			if (!array_key_exists($column, $fields))
			{
				$missing[] = $name;
			}
		}

		if (!array_key_exists(self::IS_ENABLED, $fields))
		{
			$missing[] = 'isEnabled';
		}

		return $missing;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function validateFlag(array $fields): ?Error
	{
		if (!is_bool($fields[self::IS_ENABLED] ?? null))
		{
			return new Error('Field `isEnabled` must be a boolean');
		}

		return null;
	}

	/**
	 * The row together with the iblock of its owning property, limited to the catalog.
	 *
	 * @return array<string, mixed>|null
	 */
	private function findExisting(int $id): ?array
	{
		$row = PropertyFeatureTable::getRow([
			'select' => ['ID', 'PROPERTY_ID', self::IBLOCK_ID => 'PROPERTY.IBLOCK_ID'],
			'filter' => ['=ID' => $id],
		]);
		if ($row === null)
		{
			return null;
		}

		if (!$this->accessSupport->isCatalogIblock((int)$row[self::IBLOCK_ID]))
		{
			return null;
		}

		return $row;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function findByTriple(int $propertyId, string $moduleId, string $featureId): ?array
	{
		return PropertyFeatureTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=PROPERTY_ID' => $propertyId,
				'=MODULE_ID' => $moduleId,
				'=FEATURE_ID' => $featureId,
			],
		]);
	}

	/**
	 * The whole property description: the domain reference book reads its type, user type and
	 * multiplicity from the raw row, exactly as Engine passed it.
	 *
	 * The sign is checked here and nowhere else: the reference book takes its property id from a
	 * filter operand, which no request validator constrains.
	 *
	 * @return array<string, mixed>|null
	 */
	private function loadProperty(int $propertyId): ?array
	{
		if ($propertyId <= 0)
		{
			return null;
		}

		return PropertyTable::getRow([
			'select' => ['*'],
			'filter' => ['=ID' => $propertyId],
		]);
	}
}
