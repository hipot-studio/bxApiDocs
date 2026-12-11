<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\ResourceType;

use Bitrix\Booking\Entity\ResourceType\ResourceType;
use Bitrix\Booking\Internals\Repository\ResourceTypeRepositoryInterface;

/**
 * Tells whether a resource type name is already taken. Names are compared the way a person reads
 * them: surrounding spaces, letter case and the difference between "ё" and "е" do not make two
 * names distinct. The service knows nothing about transactions and locks - the caller takes the
 * lock and keeps the check and the write in one transaction.
 */
class ResourceTypeNameService
{
	public const MAX_NAME_LENGTH = 255;

	public function __construct(
		private readonly ResourceTypeRepositoryInterface $resourceTypeRepository,
	)
	{
	}

	public function normalize(string $name): string
	{
		return str_replace('ё', 'е', mb_strtolower(trim($name)));
	}

	public function findConflictingId(string $name, int|null $exceptId = null): int|null
	{
		$normalized = $this->normalize($name);

		$nameIndex = $this->resourceTypeRepository->getNameIndex(ResourceType::INTERNAL_MODULE_ID);

		foreach ($nameIndex as $id => $existingName)
		{
			if ($id === $exceptId)
			{
				continue;
			}

			if ($this->normalize($existingName) === $normalized)
			{
				return $id;
			}
		}

		return null;
	}
}
