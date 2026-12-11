<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Entity\Binding\Binding;
use Bitrix\Crm\V2\Internal\Entity\Binding\BindingObject;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Crm\V2\Internal\Repository\Binding\Repository;

final class MutationService
{
	public function __construct(
		private readonly Repository $repository,
		private readonly ValueUsageProvider $usage,
		private readonly StructureValidator $validator = new StructureValidator(),
		private readonly ValueProtection $protection = new ValueProtection(),
	)
	{
	}

	public function save(?int $id, Binding $next): Binding
	{
		if ($id !== null)
		{
			$this->assertId($id);
		}
		if ($next->id !== null && $next->id !== $id)
		{
			throw new RuleViolation('INVALID_ID');
		}
		$old = $id === null ? null : $this->getExisting($id);
		$working = clone $next;
		$working->id = $id;
		$working->objects = array_map(static fn (BindingObject $object): BindingObject => clone $object, $next->objects);
		$this->validator->validate($working, $old);
		$usage = $old === null ? new ValueUsageSnapshot(false, [], []) : $this->getUsage($old);
		$this->protection->validate($old, $working, $usage);
		if ($old !== null && $this->snapshot($old) === $this->snapshot($working))
		{
			return $old;
		}
		$now = new \DateTimeImmutable();
		$now = $now->setTimestamp($now->getTimestamp());
		$working->createdAt = $old?->createdAt ?? $now;
		$working->updatedAt = $now;
		$this->repository->save($working);

		return $working;
	}

	public function delete(int $id): void
	{
		$this->assertId($id);
		$old = $this->getExisting($id);
		$this->protection->validate($old, null, $this->getUsage($old));
		$this->repository->delete($id);
	}

	private function assertId(int $id): void
	{
		if ($id <= 0)
		{
			throw new RuleViolation('INVALID_ID');
		}
	}

	private function getExisting(int $id): Binding
	{
		return $this->repository->getById($id) ?? throw new RuleViolation('NOT_FOUND');
	}

	private function getUsage(Binding $old): ValueUsageSnapshot
	{
		try
		{
			return $this->usage->get($old->id, array_column($old->objects, 'id'));
		}
		catch (\Exception $exception)
		{
			if ($exception instanceof \LogicException)
			{
				throw $exception;
			}

			throw new RuleViolation('VALUES_UNAVAILABLE');
		}
	}

	private function snapshot(Binding $binding): array
	{
		return [
			$binding->title,
			array_map(static fn (BindingObject $object): array => get_object_vars($object), $binding->objects),
			$binding->connectedTypes,
		];
	}
}
