<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyEnumDto;
use Bitrix\Catalog\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\OrmQueryStructureConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\PropertyCatalogBoundary;
use Bitrix\Iblock\PropertyEnumerationTable;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Throwable;

/**
 * List values of product properties for catalog.product.property.enum.*.
 *
 * Reading goes through PropertyEnumerationTable with the catalog boundary added as a separate
 * nested group over the owning property; writing goes through the same ORM entity Engine used,
 * inside an explicit transaction.
 */
final class ProductPropertyEnumService
{
	private const IBLOCK_ID = 'IBLOCK_ID';

	private const PROPERTY_TYPE = 'PROPERTY_TYPE';

	private readonly OrmQueryStructureConverter $queryConverter;

	public function __construct(
		private readonly AccessSupport $accessSupport,
	)
	{
		// The composite primary is always read: the collection is built by it.
		$this->queryConverter = new OrmQueryStructureConverter(
			ProductPropertyEnumDto::class,
			['ID', 'PROPERTY_ID'],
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

	public function add(ProductPropertyEnumDto $dto): Result
	{
		// The read gate comes first: without it the answers below tell a caller with no catalog
		// rights whether a property exists and whether it belongs to a catalog.
		$read = $this->accessSupport->ensurePropertyRead();
		if (!$read->isSuccess())
		{
			return $read;
		}

		$fields = $this->toOrmFields($dto);

		$propertyId = (int)($fields['PROPERTY_ID'] ?? 0);
		if ($propertyId <= 0)
		{
			return ServiceResult::validation([new Error('Required fields: propertyId')]);
		}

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

		$listType = $this->ensureListProperty($property[self::PROPERTY_TYPE]);
		if (!$listType->isSuccess())
		{
			return $listType;
		}

		$newId = 0;
		$write = $this->writeInTransaction(
			static function () use ($fields, &$newId): Result
			{
				$result = PropertyEnumerationTable::add($fields);
				if ($result->isSuccess())
				{
					$newId = (int)$result->getId();
				}

				return $result;
			},
			'Internal error adding enumeration value. Try adding again.',
		);
		if (!$write->isSuccess())
		{
			return $write;
		}

		PropertyCacheCleaner::clearByIblockId($iblockId);

		return $this->get($newId);
	}

	public function update(int $id, ProductPropertyEnumDto $dto): Result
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

		// Engine took the right from the property passed in the request while writing to the
		// current one, so a right on a foreign iblock opened this row.
		$modify = $this->accessSupport->ensurePropertyModify((int)$existing[self::IBLOCK_ID]);
		if (!$modify->isSuccess())
		{
			return $modify;
		}

		$fields = $this->toOrmFields($dto);
		if (array_key_exists('PROPERTY_ID', $fields))
		{
			return ServiceResult::validation([
				new Error('Field `propertyId` cannot be changed'),
			]);
		}

		if ($fields === [])
		{
			return ServiceResult::validation([new Error('No fields to update')]);
		}

		$listType = $this->ensureListProperty($existing[self::PROPERTY_TYPE]);
		if (!$listType->isSuccess())
		{
			return $listType;
		}

		$primary = [
			'ID' => $id,
			'PROPERTY_ID' => (int)$existing['PROPERTY_ID'],
		];

		$write = $this->writeInTransaction(
			static fn (): Result => PropertyEnumerationTable::update($primary, $fields),
			'Internal error updating enumeration value. Try updating again.',
		);
		if (!$write->isSuccess())
		{
			return $write;
		}

		PropertyCacheCleaner::clearByIblockId((int)$existing[self::IBLOCK_ID]);

		return $this->get($id);
	}

	public function delete(int $id): Result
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

		// Engine checked no iblock right here at all.
		$modify = $this->accessSupport->ensurePropertyModify((int)$existing[self::IBLOCK_ID]);
		if (!$modify->isSuccess())
		{
			return $modify;
		}

		$primary = [
			'ID' => $id,
			'PROPERTY_ID' => (int)$existing['PROPERTY_ID'],
		];

		$write = $this->writeInTransaction(
			static fn (): Result => PropertyEnumerationTable::delete($primary),
			'Internal error deleting enumeration value. Try deleting again.',
		);
		if (!$write->isSuccess())
		{
			return $write;
		}

		PropertyCacheCleaner::clearByIblockId((int)$existing[self::IBLOCK_ID]);

		return ServiceResult::success(['result' => true]);
	}

	/**
	 * The catalog boundary is added as a separate nested group, so an OR
	 * in the client filter cannot reach values of a non-catalog iblock.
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

		$query = PropertyEnumerationTable::query()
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
	 * The row together with the iblock and type of its owning property, limited to the catalog.
	 *
	 * @return array<string, mixed>|null
	 */
	private function findExisting(int $id): ?array
	{
		$row = PropertyEnumerationTable::getRow([
			'select' => [
				'ID',
				'PROPERTY_ID',
				self::IBLOCK_ID => 'PROPERTY.IBLOCK_ID',
				self::PROPERTY_TYPE => 'PROPERTY.PROPERTY_TYPE',
			],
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
	private function loadProperty(int $propertyId): ?array
	{
		return PropertyTable::getRow([
			'select' => ['ID', self::IBLOCK_ID, self::PROPERTY_TYPE],
			'filter' => ['=ID' => $propertyId],
		]);
	}

	/**
	 * Engine checked the list type on add only, so update could bind a value to a string property.
	 */
	private function ensureListProperty(mixed $propertyType): Result
	{
		if ($propertyType !== PropertyTable::TYPE_LIST)
		{
			return ServiceResult::validation([new Error('Only list properties are supported')]);
		}

		return ServiceResult::success();
	}

	/**
	 * Engine left the transaction open on any exception other than the two it caught.
	 *
	 * @param callable(): Result $operation
	 */
	private function writeInTransaction(callable $operation, string $failureMessage): Result
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$result = $operation();
		}
		catch (DuplicateEntryException)
		{
			$connection->rollbackTransaction();

			return ServiceResult::validation([
				new Error('A value with the same xmlId already exists'),
			]);
		}
		catch (SqlQueryException)
		{
			$connection->rollbackTransaction();

			return ServiceResult::validation([new Error($failureMessage)]);
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		if (!$result->isSuccess())
		{
			$connection->rollbackTransaction();

			return ServiceResult::validation($result->getErrors());
		}

		$connection->commitTransaction();

		return ServiceResult::success();
	}

	/**
	 * Initialized DTO properties as ORM fields: the logical flag becomes Y/N.
	 *
	 * @return array<string, mixed>
	 */
	private function toOrmFields(ProductPropertyEnumDto $dto): array
	{
		$fields = DtoFieldsConverter::toOrmFields($dto);

		if (isset($fields['DEF']) && is_bool($fields['DEF']))
		{
			$fields['DEF'] = $fields['DEF'] ? 'Y' : 'N';
		}

		return $fields;
	}
}
