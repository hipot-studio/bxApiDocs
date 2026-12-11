<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\Binding;

use Bitrix\Crm\V2\Internal\Access\Binding\AccessPolicy;
use Bitrix\Crm\V2\Internal\Entity;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Crm\V2\Internal\Repository\Binding\Repository;
use Bitrix\Crm\V2\Internal\Service\Binding\FailureFactory;
use Bitrix\Crm\V2\Internal\Service\Binding\ParentRelationPolicy;
use Bitrix\Crm\V2\Internal\Service\Binding\SourceCatalog;
use Bitrix\Crm\V2\Public\Entity\Binding\Binding;
use Bitrix\Crm\V2\Public\Entity\Binding\Configuration;
use Bitrix\Crm\V2\Public\Entity\Binding\ObjectConfiguration;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;

final class Provider
{
	public function __construct(private readonly int $actorUserId)
	{
	}

	/** @return Result<array{binding: Binding}> */
	public function getById(int $id): Result
	{
		return $this->query(function () use ($id): array {
			(new AccessPolicy())->assertManage($this->actorUserId);
			$binding = (new Repository())->getById($id);
			if ($binding === null)
			{
				throw new RuleViolation('NOT_FOUND');
			}

			return ['binding' => $this->toPublic($binding)];
		});
	}

	/** @return Result<array{binding: Binding}> */
	public function getConnectedById(int $id, OwnerType $type): Result
	{
		return $this->query(function () use ($id, $type): array {
			(new AccessPolicy())->assertReadType($this->actorUserId, $type->getId());
			$binding = (new Repository())->getById($id);
			if ($binding === null || !in_array($type->getId(), $binding->connectedTypes, true))
			{
				throw new RuleViolation('NOT_FOUND');
			}

			return ['binding' => $this->toPublic($binding)];
		});
	}

	/** @return Result<array{bindings: list<Binding>}> */
	public function listByConnectedType(OwnerType $type): Result
	{
		return $this->query(function () use ($type): array {
			(new AccessPolicy())->assertReadType($this->actorUserId, $type->getId());

			return ['bindings' => array_map($this->toPublic(...),
				(new Repository())->findByConnectedType($type->getId()))];
		});
	}

	/** @return Result<array{types: list<OwnerType>}> */
	public function getAvailableTypes(): Result
	{
		return $this->query(function (): array {
			(new AccessPolicy())->assertManage($this->actorUserId);

			return ['types' => array_map(OwnerType::fromId(...), (new SourceCatalog())->getTypes())];
		});
	}

	/** @return Result<array{hasParentRelation: bool}> */
	public function hasParentRelation(OwnerType $parent, OwnerType $child): Result
	{
		return $this->query(function () use ($parent, $child): array {
			(new AccessPolicy())->assertManage($this->actorUserId);
			$catalog = new SourceCatalog();
			foreach ([$parent, $child] as $type)
			{
				if (!$catalog->contains($type->getId()))
				{
					throw new RuleViolation(OwnerType::isPossibleSmartProcessTypeId($type->getId())
						? 'TYPE_NOT_FOUND' : 'UNSUPPORTED_TYPE');
				}
			}

			return ['hasParentRelation' => (new ParentRelationPolicy($catalog))->allows(
				$parent->getId(), $child->getId())];
		});
	}

	private function toPublic(Entity\Binding\Binding $binding): Binding
	{
		return new Binding(
			$binding->id,
			new Configuration(
				$binding->title,
				array_map(static fn (Entity\Binding\BindingObject $object): ObjectConfiguration => new ObjectConfiguration(
					$object->id,
					OwnerType::fromId($object->sourceTypeId),
					$object->title,
					$object->code,
					$object->multiple,
					$object->required,
					$object->parentCode,
				), $binding->objects),
				array_map(OwnerType::fromId(...), $binding->connectedTypes),
			),
			$binding->createdAt,
			$binding->updatedAt,
		);
	}

	private function query(callable $operation): Result
	{
		$result = new Result();
		try
		{
			$result->setData($operation());
		}
		catch (RuleViolation $violation)
		{
			$result->addError(FailureFactory::create($violation->getErrorCode(), $violation->getParameters()));
		}
		catch (PersistenceException|SqlException)
		{
			$result->addError(FailureFactory::create('STORAGE_FAILED'));
		}

		return $result;
	}
}
