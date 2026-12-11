<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

use Bitrix\Main\ArgumentException;

final class LeadConversionParams
{
	public const SUPPORTED_TARGETS = [
		\CCrmOwnerType::Deal,
		\CCrmOwnerType::Contact,
		\CCrmOwnerType::Company,
	];

	/**
	 * Null means the portal conversion scheme; a linked contact or company is a target in either case.
	 *
	 * @var int[]|null
	 */
	public readonly ?array $targetEntityTypeIds;

	/**
	 * @param int[]|null $targetEntityTypeIds
	 * @param array<int, array<string, mixed>> $overrides target entity type id => legacy field values
	 * @param int|null $contactId an existing contact to link instead of creating one
	 * @param int|null $companyId an existing company to link instead of creating one
	 */
	public function __construct(
		public readonly int $leadId,
		public readonly int $userId,
		?array $targetEntityTypeIds,
		public readonly ?int $categoryId,
		public readonly array $overrides,
		public readonly ?UserFieldsSyncMode $userFieldsSync,
		public readonly ?int $contactId = null,
		public readonly ?int $companyId = null,
	)
	{
		self::assertLinkedId($contactId, 'contactId');
		self::assertLinkedId($companyId, 'companyId');

		$targets = $targetEntityTypeIds === null ? null : self::normalizeTargets($targetEntityTypeIds);
		if ($targets !== null)
		{
			foreach (array_keys($this->getLinkedIds()) as $entityTypeId)
			{
				if (!in_array($entityTypeId, $targets, true))
				{
					$targets[] = $entityTypeId;
				}
			}
		}
		$this->targetEntityTypeIds = $targets;

		foreach (array_keys($this->getLinkedIds()) as $entityTypeId)
		{
			if (array_key_exists($entityTypeId, $overrides))
			{
				throw new ArgumentException('A linked entity takes no field values', 'overrides');
			}
		}
	}

	/**
	 * @return array<int, int> entity type id => id of the existing entity to link
	 */
	public function getLinkedIds(): array
	{
		$result = [];
		if ($this->contactId !== null)
		{
			$result[\CCrmOwnerType::Contact] = $this->contactId;
		}
		if ($this->companyId !== null)
		{
			$result[\CCrmOwnerType::Company] = $this->companyId;
		}

		return $result;
	}

	private static function assertLinkedId(?int $id, string $parameter): void
	{
		if ($id !== null && $id <= 0)
		{
			throw new ArgumentException('The id of a linked entity must be positive', $parameter);
		}
	}

	/**
	 * @return int[]
	 */
	private static function normalizeTargets(array $targetEntityTypeIds): array
	{
		$result = [];
		foreach ($targetEntityTypeIds as $entityTypeId)
		{
			if (!is_int($entityTypeId) || !in_array($entityTypeId, self::SUPPORTED_TARGETS, true))
			{
				throw new ArgumentException('Unsupported conversion target', 'targetEntityTypeIds');
			}

			if (!in_array($entityTypeId, $result, true))
			{
				$result[] = $entityTypeId;
			}
		}

		if (empty($result))
		{
			throw new ArgumentException('At least one conversion target is required', 'targetEntityTypeIds');
		}

		return $result;
	}
}
