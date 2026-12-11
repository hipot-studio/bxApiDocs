<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Binding;

use Bitrix\Crm\V2\Internal\Entity\Binding\Binding;
use Bitrix\Crm\V2\Internal\Entity\Binding\BindingObject;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Crm\V2\Internal\Model\Binding\BindingTable;
use Bitrix\Crm\V2\Internal\Model\Binding\ConnectionTable;
use Bitrix\Crm\V2\Internal\Model\Binding\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Entity\EntityInterface;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Repository\RepositoryInterface;
use Bitrix\Main\Result;

final class Repository implements RepositoryInterface
{
	public function __construct(private readonly Mapper $mapper = new Mapper())
	{
	}

	public function getById(mixed $id): ?Binding
	{
		$this->assertId($id);

		return $this->primary(fn (): ?Binding => $this->load($id));
	}

	/** @return list<Binding> */
	public function findByConnectedType(int $type): array
	{
		return $this->primary(function () use ($type): array {
			$rows = ConnectionTable::query()->setSelect(['BINDING_ID'])->where('ENTITY_TYPE_ID', $type)
				->setOrder(['BINDING_ID' => 'ASC'])->fetchAll()
			;
			$bindings = [];
			foreach (array_chunk(array_column($rows, 'BINDING_ID'), 300) as $ids)
			{
				$objects = [];
				foreach (ObjectTable::query()->setSelect(['*'])->whereIn('BINDING_ID', $ids)->fetchCollection() as $object)
				{
					$objects[(int)$object->get('BINDING_ID')][] = $this->mapper->objectFromOrm($object);
				}
				$connections = $this->loadConnections($ids);
				foreach (BindingTable::query()->setSelect(['*'])->whereIn('ID', $ids)
					->setOrder(['ID' => 'ASC'])->fetchCollection() as $model)
				{
					$id = (int)$model->get('ID');
					$bindings[] = $this->mapper->convertFromOrm($model, $objects[$id] ?? [], $connections[$id] ?? []);
				}
			}

			return $bindings;
		});
	}

	/** @return null|list<int> */
	public function findConnectedTypeIds(int $id): ?array
	{
		$this->assertId($id);

		return $this->primary(function () use ($id): ?array {
			if (!BindingTable::query()->setSelect(['ID'])->where('ID', $id)->fetch())
			{
				return null;
			}

			return $this->loadConnections([$id])[$id] ?? [];
		});
	}

	public function save(EntityInterface $entity): void
	{
		if (!$entity instanceof Binding)
		{
			throw new \TypeError('Expected a binding aggregate.');
		}
		if ($entity->id !== null)
		{
			$this->assertId($entity->id);
		}

		$working = clone $entity;
		$working->objects = array_map(static fn (BindingObject $object): BindingObject => clone $object, $entity->objects);
		$this->primary(function () use ($working): void {
			$oldObjects = $working->id === null ? [] : ObjectTable::query()->setSelect(['ID'])
				->where('BINDING_ID', $working->id)->fetchAll()
			;
			$oldIds = array_fill_keys(array_column($oldObjects, 'ID'), true);
			foreach ($working->objects as $object)
			{
				if ($object->id !== null && !isset($oldIds[$object->id]))
				{
					throw new RuleViolation('INVALID_OBJECT_ID');
				}
			}
			$model = $this->mapper->convertToOrm($working);
			$this->assertStored($model->save());
			$working->id = (int)$model->get('ID');

			$idsByCode = [];
			foreach ($working->objects as $object)
			{
				if ($object->id !== null)
				{
					$idsByCode[$object->code] = $object->id;
				}
			}
			$kept = [];
			foreach ($working->objects as $object)
			{
				if ($object->parentCode !== null)
				{
					if (!isset($idsByCode[$object->parentCode]))
					{
						throw new RuleViolation('INVALID_PARENT');
					}
					$object->parentId = $idsByCode[$object->parentCode];
				}
				$mapped = $this->mapper->objectToOrm($object, $working->id);
				$this->assertStored($mapped->save());
				$object->id = (int)$mapped->get('ID');
				$idsByCode[$object->code] = $object->id;
				$kept[$object->id] = true;
			}
			$this->deleteRows(ObjectTable::class, $working->id, array_keys(array_diff_key($oldIds, $kept)));

			$connections = ConnectionTable::query()->setSelect(['ID', 'ENTITY_TYPE_ID'])
				->where('BINDING_ID', $working->id)->fetchAll()
			;
			$types = array_fill_keys($working->connectedTypes, true);
			$remove = [];
			foreach ($connections as $connection)
			{
				if (isset($types[(int)$connection['ENTITY_TYPE_ID']]))
				{
					unset($types[(int)$connection['ENTITY_TYPE_ID']]);
				}
				else
				{
					$remove[] = (int)$connection['ID'];
				}
			}
			$this->deleteRows(ConnectionTable::class, $working->id, $remove);
			foreach (array_keys($types) as $type)
			{
				$model = ConnectionTable::createObject()->set('BINDING_ID', $working->id)->set('ENTITY_TYPE_ID', $type);
				$this->assertStored($model->save());
			}
		});
		$entity->id = $working->id;
		foreach ($entity->objects as $index => $object)
		{
			$object->id = $working->objects[$index]->id;
			$object->parentId = $working->objects[$index]->parentId;
		}
	}

	public function delete(mixed $id): void
	{
		$this->assertId($id);
		$this->primary(function () use ($id): void {
			$this->deleteRows(ConnectionTable::class, $id);
			$this->deleteRows(ObjectTable::class, $id);
			$this->assertStored(BindingTable::delete($id));
		});
	}

	public function findUsingEdge(int $parent, int $child): ?Binding
	{
		return $this->primary(function () use ($parent, $child): ?Binding {
			$row = ObjectTable::query()->setSelect(['BINDING_ID'])
				->registerRuntimeField(new Reference('PARENT', ObjectTable::class,
					Join::on('this.PARENT_ID', 'ref.ID')->whereColumn('this.BINDING_ID', 'ref.BINDING_ID'),
					['join_type' => 'INNER']))
				->where('ENTITY_TYPE_ID', $child)->where('PARENT.ENTITY_TYPE_ID', $parent)
				->setOrder(['BINDING_ID' => 'ASC'])->setLimit(1)->fetch()
			;

			return $row ? $this->load((int)$row['BINDING_ID']) : null;
		});
	}

	/** @return null|array{bindingId:int,title:string,isSource:bool,isConnected:bool} */
	public function findTypeUsage(int $type): ?array
	{
		return $this->primary(function () use ($type): ?array {
			$source = ObjectTable::query()->setSelect(['BINDING_ID'])->where('ENTITY_TYPE_ID', $type)
				->setOrder(['BINDING_ID' => 'ASC'])->setLimit(1)->fetch()
			;
			$connection = ConnectionTable::query()->setSelect(['BINDING_ID'])->where('ENTITY_TYPE_ID', $type)
				->setOrder(['BINDING_ID' => 'ASC'])->setLimit(1)->fetch()
			;
			if (!$source && !$connection)
			{
				return null;
			}
			$id = min((int)($source['BINDING_ID'] ?? PHP_INT_MAX), (int)($connection['BINDING_ID'] ?? PHP_INT_MAX));
			$binding = BindingTable::query()->setSelect(['TITLE'])->where('ID', $id)->fetch();
			if (!$binding)
			{
				throw new PersistenceException('Binding reference has no aggregate root.');
			}

			return [
				'bindingId' => $id,
				'title' => $binding['TITLE'],
				'isSource' => $source && (int)$source['BINDING_ID'] === $id,
				'isConnected' => $connection && (int)$connection['BINDING_ID'] === $id,
			];
		});
	}

	private function load(int $id): ?Binding
	{
		$model = BindingTable::query()->setSelect(['*'])->where('ID', $id)->fetchObject();
		if ($model === null)
		{
			return null;
		}
		$objects = [];
		foreach (ObjectTable::query()->setSelect(['*'])->where('BINDING_ID', $id)->fetchCollection() as $object)
		{
			$objects[] = $this->mapper->objectFromOrm($object);
		}
		$connectedTypes = $this->loadConnections([$id])[$id] ?? [];

		return $this->mapper->convertFromOrm($model, $objects, $connectedTypes);
	}

	/**
	 * @param list<int> $ids
	 * @return array<int,list<int>>
	 */
	private function loadConnections(array $ids): array
	{
		$connections = [];
		foreach (ConnectionTable::query()->setSelect(['BINDING_ID', 'ENTITY_TYPE_ID'])->whereIn('BINDING_ID', $ids)
			->setOrder(['ENTITY_TYPE_ID' => 'ASC'])->fetchAll() as $connection)
		{
			$id = (int)$connection['BINDING_ID'];
			$connections[$id][] = (int)$connection['ENTITY_TYPE_ID'];
		}

		return $connections;
	}

	private function assertId(mixed $id): void
	{
		if (!is_int($id))
		{
			throw new \TypeError('Binding ID must be an integer.');
		}
		if ($id <= 0)
		{
			throw new RuleViolation('INVALID_ID');
		}
	}

	private function assertStored(Result $result): void
	{
		if (!$result->isSuccess())
		{
			throw new PersistenceException('Failed to persist binding aggregate.', errors: $result->getErrors());
		}
	}

	/**
	 * @param class-string<DataManager> $table
	 * @param null|list<int> $ids
	 */
	private function deleteRows(string $table, int $bindingId, ?array $ids = null): void
	{
		if ($ids === [])
		{
			return;
		}
		$query = $table::query()->setSelect(['ID'])->where('BINDING_ID', $bindingId);
		if ($ids !== null)
		{
			$query->whereIn('ID', $ids);
		}
		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$this->assertStored($table::delete((int)$row['ID']));
		}
	}

	private function primary(callable $operation): mixed
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $operation();
		}
		catch (SqlException $exception)
		{
			throw new PersistenceException('Failed to access binding storage.', $exception);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
