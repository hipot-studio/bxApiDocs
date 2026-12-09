<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Service;

use Bitrix\Main\Error;
use Bitrix\Main\ORM\Data\Result as OrmResult;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Sale\DeliveryStatus;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\StatusMapper;
use Bitrix\Sale\Infrastructure\Rest\Dto\StatusDto;
use Bitrix\Sale\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Sale\Infrastructure\Rest\Support\FilterStructureSupport;
use Bitrix\Sale\Infrastructure\Rest\Support\LegacyQueryConverter;
use Bitrix\Sale\Infrastructure\Rest\Support\PaginationSupport;
use Bitrix\Sale\Internals\OrderTable;
use Bitrix\Sale\Internals\ShipmentTable;
use Bitrix\Sale\Internals\StatusTable;
use Bitrix\Sale\OrderStatus;

/**
 * Statuses of orders and shipments: sale.status.*.
 *
 * The checks and the defaults are those of the V1 controller (`Bitrix\Sale\Controller\Status`),
 * and the rows are written by the same table, past `CSaleStatus`: the languages of a status, the
 * rights of the groups on it and its mail template are neither made nor taken away, so a write
 * leaves the state V1 leaves. Unlike V1, every refusal of a call is given out, not the first one.
 *
 * A key is compared as stored: MySQL finds `n` by `N`, and V1, comparing the key it was given,
 * deleted the initial status of the order under it.
 */
final class StatusService
{
	private const MAX_ID_LENGTH = 2;

	/** The column of the key of a row: the order of a list always ends with it. */
	private const KEY_COLUMN = 'ID';

	/** Columns that hold no empty value: a change cannot clear them. */
	private const NOT_NULL_PROPERTIES = ['sort', 'notify'];

	public function __construct(
		private readonly AccessSupport $accessSupport,
	)
	{
	}

	public function get(string $id): Result
	{
		$access = $this->accessSupport->ensureModuleRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$row = $this->findRow($id);
		if ($row === null)
		{
			return ServiceResult::notFoundByKey($id);
		}

		return ServiceResult::ok(['item' => $row]);
	}

	public function list(
		?FilterStructure $filter = null,
		?OrderStructure $order = null,
		?PaginationStructure $pagination = null,
	): Result
	{
		$access = $this->accessSupport->ensureModuleRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		if (!PaginationSupport::isLimitAcceptable($pagination))
		{
			return ServiceResult::validation(new Error('The pagination limit must be a positive number'));
		}

		$unsupported = FilterStructureSupport::findUnsupportedSemantics($filter);
		if ($unsupported !== null)
		{
			return ServiceResult::validation($unsupported);
		}

		// The filter is one conjunction, so an empty `in` list leaves it unsatisfiable.
		if (FilterStructureSupport::hasEmptyInCondition($filter))
		{
			return ServiceResult::ok(['items' => []]);
		}

		$legacyOrder = LegacyQueryConverter::orderToLegacy($order, StatusMapper::COLUMN_MAP);
		if (!isset($legacyOrder[self::KEY_COLUMN]))
		{
			$legacyOrder[self::KEY_COLUMN] = 'ASC';
		}

		$rows = StatusTable::getList([
			'select' => array_values(StatusMapper::COLUMN_MAP),
			'filter' => LegacyQueryConverter::convertBoolFilterValuesToYn(
				LegacyQueryConverter::filterToLegacy($filter, StatusMapper::COLUMN_MAP),
				StatusMapper::BOOLEAN_COLUMNS,
			),
			'order' => $legacyOrder,
			'limit' => PaginationSupport::getLimit($pagination),
			'offset' => PaginationSupport::getOffset($pagination),
		]);

		return ServiceResult::ok(['items' => $rows->fetchAll()]);
	}

	/**
	 * V1 `addAction()`, `prepareFields()` and `validate()`: the key and the type are checked, a taken
	 * key is refused, and what is not given takes the defaults of V1 rather than those of the table.
	 */
	public function add(StatusDto $dto): Result
	{
		$access = $this->accessSupport->ensureModuleModify();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$values = DtoFieldsConverter::getInitializedValues($dto);
		$id = $values['id'] ?? null;

		$errors = [];
		$type = $values['type'] ?? null;
		if (!$this->isKnownType($type))
		{
			$errors[] = new Error('Unknown status type');
		}

		$isIdReadable = false;
		if (!is_string($id) || trim($id) === '')
		{
			$errors[] = new Error('Status ID is not specified');
		}
		elseif (mb_strlen($id) > self::MAX_ID_LENGTH)
		{
			$errors[] = new Error('Status ID string is too long ( >2)');
		}
		else
		{
			$isIdReadable = true;
		}

		if ($isIdReadable && $this->findRow($id) !== null)
		{
			$errors[] = new Error('Duplicate entry for key [id]');
		}

		if ($errors !== [])
		{
			return ServiceResult::validation($errors);
		}

		$fields = DtoFieldsConverter::toDomainFields($dto, StatusMapper::COLUMN_MAP);
		$fields['XML_ID'] ??= StatusTable::generateXmlId();
		$fields['COLOR'] ??= '';
		$fields['NOTIFY'] = ($fields['NOTIFY'] ?? null) === 'Y' ? 'Y' : 'N';
		$fields['SORT'] ??= 0;

		$added = StatusTable::add($fields);
		if (!$added->isSuccess())
		{
			return $this->ormRefusal($added);
		}

		return ServiceResult::ok(['item' => $this->findRow($id)]);
	}

	/**
	 * V1 `updateAction()` and `validate()`: the type is named on every change, the initial and final
	 * statuses keep theirs, and a status orders or shipments stand in keeps its type. Only the named
	 * fields are written, under the key of the request: the platform refuses a key among the fields,
	 * where V1 dropped it.
	 */
	public function update(string $id, StatusDto $dto): Result
	{
		$access = $this->accessSupport->ensureModuleModify();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$values = DtoFieldsConverter::getInitializedValues($dto);

		$errors = [];
		$type = $values['type'] ?? null;
		if (!$this->isKnownType($type))
		{
			$errors[] = new Error('Unknown status type');
		}

		foreach (self::NOT_NULL_PROPERTIES as $property)
		{
			if (array_key_exists($property, $values) && $values[$property] === null)
			{
				$errors[] = new Error('The field ' . $property . ' cannot be empty');
			}
		}

		if ($errors !== [])
		{
			return ServiceResult::validation($errors);
		}

		$row = $this->findRow($id);
		if ($row === null)
		{
			return ServiceResult::notFoundByKey($id);
		}

		$storedId = (string)$row['ID'];
		$lockedType = $this->findLockedType($storedId);
		if ($lockedType !== null && $lockedType !== $type)
		{
			$errors[] = new Error('Error changing status. Type cannot be changed');
		}

		if ($row['TYPE'] !== $type)
		{
			$errors = [...$errors, ...$this->findUsesOfTheType($storedId, (string)$row['TYPE'])];
		}

		if ($errors !== [])
		{
			return ServiceResult::validation($errors);
		}

		$updated = StatusTable::update(
			$storedId,
			DtoFieldsConverter::toDomainFields($dto, StatusMapper::COLUMN_MAP, ['id']),
		);
		if (!$updated->isSuccess())
		{
			return $this->ormRefusal($updated);
		}

		return ServiceResult::ok(['item' => $this->findRow($storedId)]);
	}

	/**
	 * V1 `deleteAction()`: only the initial and final statuses are protected. A status orders or
	 * shipments stand in is deleted, and its languages and the rights of the groups on it stay.
	 */
	public function delete(string $id): Result
	{
		$access = $this->accessSupport->ensureModuleModify();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$row = $this->findRow($id);
		if ($row === null)
		{
			return ServiceResult::notFoundByKey($id);
		}

		$storedId = (string)$row['ID'];
		if ($this->findLockedType($storedId) !== null)
		{
			return ServiceResult::validation(new Error('The initial and final statuses cannot be deleted'));
		}

		$deleted = StatusTable::delete($storedId);
		if (!$deleted->isSuccess())
		{
			return $this->ormRefusal($deleted);
		}

		return ServiceResult::ok();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function findRow(string $id): ?array
	{
		$row = StatusTable::getList([
			'select' => array_values(StatusMapper::COLUMN_MAP),
			'filter' => ['=ID' => $id],
			'limit' => 1,
		])->fetch();

		return is_array($row) ? $row : null;
	}

	private function isKnownType(mixed $type): bool
	{
		return in_array($type, [OrderStatus::TYPE, DeliveryStatus::TYPE], true);
	}

	/**
	 * The type an initial or a final status is bound to, V1 `getLockedStatusType()`. The classes
	 * are named directly, as in V1: a substitution of the registry does not move these statuses.
	 */
	private function findLockedType(string $storedId): ?string
	{
		$locked = [
			OrderStatus::TYPE => [OrderStatus::getInitialStatus(), OrderStatus::getFinalStatus()],
			DeliveryStatus::TYPE => [DeliveryStatus::getInitialStatus(), DeliveryStatus::getFinalStatus()],
		];

		foreach ($locked as $type => $ids)
		{
			if (in_array($storedId, $ids, true))
			{
				return $type;
			}
		}

		return null;
	}

	/**
	 * Orders stand in a status of an order, shipments in a status of a shipment; the archive is not
	 * looked into, as in V1.
	 *
	 * @return list<Error>
	 */
	private function findUsesOfTheType(string $storedId, string $storedType): array
	{
		if ($storedType === OrderStatus::TYPE)
		{
			return $this->isReferenced(OrderTable::class, $storedId)
				? [new Error('Error changing status type. There are orders using this type')]
				: []
			;
		}

		return $this->isReferenced(ShipmentTable::class, $storedId)
			? [new Error('Error changing status type. There are shipments using this type')]
			: []
		;
	}

	/**
	 * @param class-string<OrderTable|ShipmentTable> $table
	 */
	private function isReferenced(string $table, string $storedId): bool
	{
		$row = $table::getList([
			'select' => ['ID'],
			'filter' => ['=STATUS_ID' => $storedId],
			'limit' => 1,
		])->fetch();

		return is_array($row);
	}

	private function ormRefusal(OrmResult $result): Result
	{
		$errors = [];
		foreach ($result->getErrorMessages() as $message)
		{
			$errors[] = new Error($message);
		}

		return ServiceResult::validation($errors);
	}
}
