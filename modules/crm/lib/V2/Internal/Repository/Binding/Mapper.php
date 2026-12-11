<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Binding;

use Bitrix\Crm\V2\Internal\Entity\Binding\Binding;
use Bitrix\Crm\V2\Internal\Entity\Binding\BindingObject;
use Bitrix\Crm\V2\Internal\Model\Binding\BindingTable;
use Bitrix\Crm\V2\Internal\Model\Binding\ObjectTable;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\Type\DateTime;

final class Mapper
{
	/**
	 * @param list<BindingObject> $objects
	 * @param list<int> $connectedTypes
	 */
	public function convertFromOrm(EntityObject $model, array $objects = [], array $connectedTypes = []): Binding
	{
		return new Binding(
			id: (int)$model->get('ID'),
			title: $model->get('TITLE'),
			createdAt: $this->immutable($model->get('CREATED_AT')),
			updatedAt: $this->immutable($model->get('UPDATED_AT')),
			objects: $this->orderObjects($objects),
			connectedTypes: $connectedTypes,
		);
	}

	public function convertToOrm(Binding $binding): EntityObject
	{
		$model = $binding->id === null ? BindingTable::createObject() : BindingTable::wakeUpObject($binding->id);
		$model->set('TITLE', $binding->title);
		$model->set('CREATED_AT', DateTime::createFromTimestamp($binding->createdAt->getTimestamp()));
		$model->set('UPDATED_AT', DateTime::createFromTimestamp($binding->updatedAt->getTimestamp()));

		return $model;
	}

	public function objectFromOrm(EntityObject $model): BindingObject
	{
		return new BindingObject(
			id: (int)$model->get('ID'),
			sourceTypeId: (int)$model->get('ENTITY_TYPE_ID'),
			title: $model->get('TITLE'),
			code: $model->get('CODE'),
			multiple: $model->get('IS_MULTIPLE'),
			required: $model->get('IS_REQUIRED'),
			parentId: $model->get('PARENT_ID') === null ? null : (int)$model->get('PARENT_ID'),
			sort: (int)$model->get('SORT'),
		);
	}

	public function objectToOrm(BindingObject $object, int $bindingId): EntityObject
	{
		$model = $object->id === null ? ObjectTable::createObject() : ObjectTable::wakeUpObject($object->id);
		$model->set('BINDING_ID', $bindingId);
		$model->set('ENTITY_TYPE_ID', $object->sourceTypeId);
		$model->set('TITLE', $object->title);
		$model->set('CODE', $object->code);
		$model->set('IS_MULTIPLE', $object->multiple);
		$model->set('IS_REQUIRED', $object->required);
		$model->set('PARENT_ID', $object->parentId);
		$model->set('SORT', $object->sort);

		return $model;
	}

	private function immutable(DateTime $date): \DateTimeImmutable
	{
		return (new \DateTimeImmutable())->setTimestamp($date->getTimestamp());
	}

	/**
	 * @param list<BindingObject> $objects
	 * @return list<BindingObject>
	 */
	private function orderObjects(array $objects): array
	{
		$codes = [];
		foreach ($objects as $object)
		{
			$codes[$object->id] = $object->code;
		}
		$children = [];
		foreach ($objects as $object)
		{
			if ($object->parentId !== null && !isset($codes[$object->parentId]))
			{
				throw new \UnexpectedValueException('Missing binding object parent in storage.');
			}
			$object->parentCode = $object->parentId === null ? null : $codes[$object->parentId];
			$children[$object->parentId ?? 0][] = $object;
		}
		foreach ($children as &$siblings)
		{
			usort($siblings, static function (BindingObject $a, BindingObject $b): int {
				return ($a->sort <=> $b->sort) ?: ($a->id <=> $b->id);
			});
		}
		unset($siblings);
		$ordered = [];
		$visited = [];
		$visit = function (int $parent) use (&$visit, &$ordered, &$visited, $children): void {
			foreach ($children[$parent] ?? [] as $object)
			{
				if (isset($visited[$object->id]))
				{
					throw new \UnexpectedValueException('Cyclic binding object tree in storage.');
				}
				$visited[$object->id] = true;
				$ordered[] = $object;
				$visit($object->id);
			}
		};
		$visit(0);
		if (count($ordered) !== count($objects))
		{
			throw new \UnexpectedValueException('Incomplete binding object tree in storage.');
		}

		return $ordered;
	}
}
