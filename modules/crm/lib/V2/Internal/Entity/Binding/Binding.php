<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Binding;

use Bitrix\Main\Entity\EntityInterface;

final class Binding implements EntityInterface
{
	public \DateTimeImmutable $updatedAt;

	/**
	 * @param list<BindingObject> $objects
	 * @param list<int> $connectedTypes
	 */
	public function __construct(
		public ?int $id = null,
		public string $title = '',
		public \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
		?\DateTimeImmutable $updatedAt = null,
		public array $objects = [],
		public array $connectedTypes = [],
	)
	{
		$this->updatedAt = $updatedAt ?? $createdAt;
	}

	public function getId(): ?int
	{
		return $this->id;
	}
}
