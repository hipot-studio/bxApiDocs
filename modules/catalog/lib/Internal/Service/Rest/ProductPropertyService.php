<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Controller\Enum;
use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyDto;
use Bitrix\Catalog\Infrastructure\Rest\Support\ApplicationErrors;
use Bitrix\Catalog\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\OrmQueryStructureConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\PropertyCatalogBoundary;
use Bitrix\Catalog\RestView\Product as ProductView;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use CIBlockProperty;
use CIBlockPropertyEnum;
use Throwable;

/**
 * Product properties of catalog iblocks for catalog.product.property.*.
 *
 * Reading goes through PropertyTable with the catalog boundary added as a separate nested group,
 * writing goes through the iblock domain API, exactly as Engine did.
 */
final class ProductPropertyService
{
	use ApplicationErrors;

	private const ALLOWED_PROPERTY_TYPES = [
		PropertyTable::TYPE_STRING,
		PropertyTable::TYPE_NUMBER,
		PropertyTable::TYPE_LIST,
		PropertyTable::TYPE_FILE,
		PropertyTable::TYPE_ELEMENT,
		PropertyTable::TYPE_SECTION,
	];

	/** Sort of a property created without one, kept from the published Engine method. */
	private const DEFAULT_SORT = 100;

	private const BOOLEAN_COLUMNS = [
		'ACTIVE',
		'MULTIPLE',
		'WITH_DESCRIPTION',
		'SEARCHABLE',
		'FILTRABLE',
		'IS_REQUIRED',
	];

	/**
	 * The switched off state of these flags may be stored as NULL rather than as 'N': both columns
	 * are nullable without a default, and CIBlockProperty::Add() fills IS_REQUIRED only, leaving
	 * WITH_DESCRIPTION alone. The ORM reads NULL back as false, so a filter by false must read it too.
	 */
	private const NULLABLE_FLAG_FIELDS = ['withDescription', 'isRequired'];

	/** Columns the client cannot write: computed or maintained by the storage. */
	private const READ_ONLY_COLUMNS = [
		'CONTROL_ID',
		'TIMESTAMP_X',
	];

	/** Fields whose ORM column is not the UPPER_SNAKE of the field name. */
	private const COLUMN_ALIASES = [
		// Computed from the primary; the serialized settings live in an aliased ORM field.
		'controlId' => 'ID',
		'userTypeSettings' => 'USER_TYPE_SETTINGS_LIST',
	];

	private readonly OrmQueryStructureConverter $queryConverter;

	public function __construct(
		private readonly AccessSupport $accessSupport,
	)
	{
		// The primary is always read: the collection is built by it and controlId is derived from it.
		$this->queryConverter = new OrmQueryStructureConverter(
			ProductPropertyDto::class,
			['ID'],
			self::COLUMN_ALIASES,
			self::NULLABLE_FLAG_FIELDS,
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

	public function add(ProductPropertyDto $dto): Result
	{
		// The read gate comes first: without it the answers below tell a caller with no catalog
		// rights whether an iblock is a product catalog.
		$read = $this->accessSupport->ensurePropertyRead();
		if (!$read->isSuccess())
		{
			return $read;
		}

		$fields = $this->toDomainFields($dto);

		$iblockId = (int)($fields['IBLOCK_ID'] ?? 0);
		if ($iblockId <= 0)
		{
			return ServiceResult::validation([new Error('Required fields: iblockId')]);
		}

		if (!$this->accessSupport->isCatalogIblock($iblockId))
		{
			return ServiceResult::validation([
				new Error('The specified iblock is not a product catalog'),
			]);
		}

		$access = $this->accessSupport->ensurePropertyModify($iblockId);
		if (!$access->isSuccess())
		{
			return $access;
		}

		$prepared = $this->prepareFieldsForAdd($fields);
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}
		$data = $prepared->getData();
		$fields = $data['fields'];

		$property = new CIBlockProperty();
		$newId = (int)$property->Add($fields);
		if ($newId <= 0)
		{
			return ServiceResult::validation(
				$this->domainErrors($property->getLastError(), 'Error adding property'),
			);
		}

		// Unlike update and delete, a successful add needs no explicit cache cleanup:
		// CIBlockProperty::Add drops the property cache and the iblock tag cache itself, and
		// IBLOCK_ID is always present here. The compensation below does its own cleanup.
		$valueError = $data['checkbox'] ? $this->addCheckboxValue($newId, $iblockId) : null;

		if ($valueError !== null)
		{
			return ServiceResult::validation([$valueError]);
		}

		return $this->get($newId);
	}

	public function update(int $id, ProductPropertyDto $dto): Result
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

		$iblockId = (int)$existing['IBLOCK_ID'];
		$modify = $this->accessSupport->ensurePropertyModify($iblockId);
		if (!$modify->isSuccess())
		{
			return $modify;
		}

		$fields = $this->toDomainFields($dto);
		if (array_key_exists('IBLOCK_ID', $fields))
		{
			return ServiceResult::validation([
				new Error('Field `iblockId` cannot be changed'),
			]);
		}

		if ($fields === [])
		{
			return ServiceResult::validation([new Error('No fields to update')]);
		}

		$prepared = $this->prepareFieldsForUpdate($existing, $fields);
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}
		$fields = $prepared->getData()['fields'];

		$property = new CIBlockProperty();
		if (!$property->Update($id, $fields))
		{
			return ServiceResult::validation(
				$this->domainErrors($property->getLastError(), 'Error updating product property'),
			);
		}

		PropertyCacheCleaner::clearByIblockId($iblockId);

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

		$iblockId = (int)$existing['IBLOCK_ID'];
		$modify = $this->accessSupport->ensurePropertyModify($iblockId);
		if (!$modify->isSuccess())
		{
			return $modify;
		}

		global $APPLICATION;
		$APPLICATION->ResetException();

		if (!CIBlockProperty::Delete($id))
		{
			return ServiceResult::validation([
				$this->getLastApplicationError() ?? new Error('Error deleting product property'),
			]);
		}

		PropertyCacheCleaner::clearByIblockId($iblockId);

		return ServiceResult::success(['result' => true]);
	}

	/**
	 * The catalog boundary is added as a separate nested group over the client filter, so an
	 * OR in the client tree cannot reach beyond the catalog.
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

		$query = PropertyTable::query()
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
			PropertyCatalogBoundary::forProperty($this->accessSupport->getCatalogIblockIds()),
		);

		return ServiceResult::success(['items' => $query->fetchCollection()->getAll()]);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function findExisting(int $id): ?array
	{
		$row = PropertyTable::getRow([
			'select' => ['ID', 'IBLOCK_ID', 'PROPERTY_TYPE', 'USER_TYPE'],
			'filter' => ['=ID' => $id],
		]);
		if ($row === null)
		{
			return null;
		}

		if (!$this->accessSupport->isCatalogIblock((int)$row['IBLOCK_ID']))
		{
			return null;
		}

		return $row;
	}

	/**
	 * Initialized DTO properties as iblock domain fields: logical values become Y/N, computed and
	 * storage-maintained columns are dropped.
	 *
	 * @return array<string, mixed>
	 */
	private function toDomainFields(ProductPropertyDto $dto): array
	{
		$fields = DtoFieldsConverter::toOrmFields($dto);

		foreach (self::READ_ONLY_COLUMNS as $column)
		{
			unset($fields[$column]);
		}

		foreach (self::BOOLEAN_COLUMNS as $column)
		{
			if (isset($fields[$column]) && is_bool($fields[$column]))
			{
				$fields[$column] = $fields[$column] ? 'Y' : 'N';
			}
		}

		return $fields;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function prepareFieldsForAdd(array $fields): Result
	{
		// Defaults of the published Engine method: without them an omitted sort takes the column
		// default 500 instead of 100, and CIBlockProperty::Add binds the new property to the iblock
		// level on its own when the iblock has SECTION_PROPERTY enabled. That binding belongs to
		// catalog.product.property.section, which addresses it explicitly.
		$fields['SORT'] ??= self::DEFAULT_SORT;
		$fields['SECTION_PROPERTY'] = 'N';

		$typeResult = $this->resolvePropertyType(
			$fields['PROPERTY_TYPE'] ?? null,
			$fields['USER_TYPE'] ?? null,
		);
		if (!$typeResult->isSuccess())
		{
			return $typeResult;
		}

		$type = $typeResult->getData();
		$fields['PROPERTY_TYPE'] = $type['propertyType'];

		$settingsResult = $this->applyUserTypeSettings($fields, $type);
		if (!$settingsResult->isSuccess())
		{
			return $settingsResult;
		}
		$fields = $settingsResult->getData()['fields'];

		if ($type['checkbox'])
		{
			// Engine stores the pseudo type as a checkbox list, not as a real user type.
			$fields['LIST_TYPE'] = PropertyTable::CHECKBOX;
			unset($fields['USER_TYPE']);
		}

		return ServiceResult::success([
			'fields' => $fields,
			'checkbox' => $type['checkbox'],
		]);
	}

	/**
	 * @param array<string, mixed> $existing
	 * @param array<string, mixed> $fields
	 */
	private function prepareFieldsForUpdate(array $existing, array $fields): Result
	{
		$typeTouched =
			array_key_exists('PROPERTY_TYPE', $fields)
			|| array_key_exists('USER_TYPE', $fields)
			|| array_key_exists('USER_TYPE_SETTINGS', $fields)
		;

		// Engine changed the value column type when multiple was switched without a property type.
		if (!array_key_exists('PROPERTY_TYPE', $fields) && array_key_exists('MULTIPLE', $fields))
		{
			$fields['PROPERTY_TYPE'] = $existing['PROPERTY_TYPE'];
		}

		if (!$typeTouched)
		{
			return ServiceResult::success(['fields' => $fields]);
		}

		$typeResult = $this->resolvePropertyType(
			$fields['PROPERTY_TYPE'] ?? $existing['PROPERTY_TYPE'],
			array_key_exists('USER_TYPE', $fields) ? $fields['USER_TYPE'] : $existing['USER_TYPE'],
		);
		if (!$typeResult->isSuccess())
		{
			return $typeResult;
		}

		$type = $typeResult->getData();
		if ($type['checkbox'])
		{
			// Engine wrote the pseudo type into USER_TYPE as if it were a registered one.
			return ServiceResult::validation([
				new Error(
					'Property type `' . Enum::PROPERTY_USER_TYPE_BOOL_ENUM . '` is supported on add only',
				),
			]);
		}

		$fields['PROPERTY_TYPE'] = $type['propertyType'];

		$settingsResult = $this->applyUserTypeSettings($fields, $type);
		if (!$settingsResult->isSuccess())
		{
			return $settingsResult;
		}

		return ServiceResult::success(['fields' => $settingsResult->getData()['fields']]);
	}

	/**
	 * Resolves the pair of base and user property types the way Engine did: the base type must be
	 * known, a user type must be registered for that base type, and the checkbox pseudo type is
	 * accepted over a list property without being looked up.
	 */
	private function resolvePropertyType(mixed $propertyType, mixed $userType): Result
	{
		if (!is_string($propertyType) || !in_array($propertyType, self::ALLOWED_PROPERTY_TYPES, true))
		{
			return ServiceResult::validation([new Error('Invalid property type specified')]);
		}

		if ($userType === '' || $userType === false)
		{
			$userType = null;
		}

		if ($userType !== null && !is_string($userType))
		{
			return ServiceResult::validation([new Error('Invalid property type specified')]);
		}

		$checkbox =
			$propertyType === PropertyTable::TYPE_LIST
			&& $userType === Enum::PROPERTY_USER_TYPE_BOOL_ENUM
		;

		$hasSettings = false;
		if ($userType !== null && !$checkbox)
		{
			$registered = CIBlockProperty::GetUserType($userType);
			if (!$registered || $registered['PROPERTY_TYPE'] !== $propertyType)
			{
				return ServiceResult::validation([new Error('Invalid property type specified')]);
			}

			$hasSettings = true;
		}

		return ServiceResult::success([
			'propertyType' => $propertyType,
			'userType' => $userType,
			'checkbox' => $checkbox,
			'hasSettings' => $hasSettings,
		]);
	}

	/**
	 * Settings are stored only by a registered user type. Engine dropped them silently otherwise;
	 * here they are rejected so the client learns the settings were not saved.
	 *
	 * @param array<string, mixed> $fields
	 * @param array{userType: ?string, hasSettings: bool} $type
	 */
	private function applyUserTypeSettings(array $fields, array $type): Result
	{
		$settings = $fields['USER_TYPE_SETTINGS'] ?? null;
		$hasSettings = array_key_exists('USER_TYPE_SETTINGS', $fields) && !empty($settings);

		if (!$type['hasSettings'])
		{
			if ($hasSettings)
			{
				return ServiceResult::validation([
					new Error('Custom property type settings are not supported for this property type'),
				]);
			}

			// CIBlockProperty treats false as "store null".
			$fields['USER_TYPE'] = $type['userType'] ?? false;
			$fields['USER_TYPE_SETTINGS'] = false;

			return ServiceResult::success(['fields' => $fields]);
		}

		$fields['USER_TYPE'] = $type['userType'];

		if (!array_key_exists('USER_TYPE_SETTINGS', $fields))
		{
			return ServiceResult::success(['fields' => $fields]);
		}

		if (!$hasSettings)
		{
			$fields['USER_TYPE_SETTINGS'] = false;

			return ServiceResult::success(['fields' => $fields]);
		}

		if (!is_array($settings) || !$this->isValidUserTypeSettings($settings))
		{
			return ServiceResult::validation([
				new Error('Invalid custom property type settings specified'),
			]);
		}

		return ServiceResult::success(['fields' => $fields]);
	}

	/**
	 * @param array<mixed> $settings
	 */
	private function isValidUserTypeSettings(array $settings): bool
	{
		foreach ($settings as $value)
		{
			if (is_array($value))
			{
				if (!$this->isValidUserTypeSettings($value))
				{
					return false;
				}

				continue;
			}

			if ($value !== null && !is_scalar($value))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The single list value behind the checkbox pseudo type. Engine ignored the result, so a
	 * property without its value looked like a success.
	 *
	 * A transaction cannot hold both writes together: for a version 2 iblock CIBlockProperty::Add
	 * runs an ALTER TABLE of the property storage, and DDL commits the open transaction implicitly.
	 * So a failed value is compensated by deleting the property instead.
	 */
	private function addCheckboxValue(int $propertyId, int $iblockId): ?Error
	{
		// Same reset as in delete(): an exception left unread by the property add would otherwise be
		// reported here as the failure of the value.
		global $APPLICATION;
		$APPLICATION->ResetException();

		try
		{
			$valueId = CIBlockPropertyEnum::Add([
				'PROPERTY_ID' => $propertyId,
				'VALUE' => ProductView::BOOLEAN_VALUE_YES,
			]);
		}
		catch (Throwable $exception)
		{
			$this->dropIncompleteProperty($propertyId, $iblockId);

			throw $exception;
		}

		if ($valueId)
		{
			return null;
		}

		$error = $this->getLastApplicationError() ?? new Error('Error adding checkbox property value');
		$this->dropIncompleteProperty($propertyId, $iblockId);

		return $error;
	}

	/**
	 * A checkbox property without its value is unusable, and the client gets an error instead of the
	 * new id: repeating the request would create one more such property. So the half-written
	 * property is removed and the request leaves nothing behind.
	 */
	private function dropIncompleteProperty(int $propertyId, int $iblockId): void
	{
		global $APPLICATION;

		CIBlockProperty::Delete($propertyId);
		PropertyCacheCleaner::clearByIblockId($iblockId);

		// A failed delete leaves its own application exception behind. The error of the value is
		// already collected, so the stale one must not be read as the error of anything else.
		$APPLICATION->ResetException();
	}

	/**
	 * Engine returned the concatenated iblock error as a single HTML string; here every message
	 * becomes its own plain-text error.
	 *
	 * @return list<Error>
	 */
	private function domainErrors(string $lastError, string $fallback): array
	{
		$errors = [];

		// Entities are decoded first: otherwise an encoded line break does not split the message and
		// encoded markup survives strip_tags to reach the client as markup.
		$decoded = html_entity_decode($lastError, ENT_QUOTES);

		foreach (preg_split('#<br\s*/?>#i', $decoded) ?: [] as $message)
		{
			$text = trim(strip_tags($message));
			if ($text !== '')
			{
				$errors[] = new Error($text);
			}
		}

		if ($errors === [])
		{
			$errors[] = new Error($fallback);
		}

		return $errors;
	}
}
