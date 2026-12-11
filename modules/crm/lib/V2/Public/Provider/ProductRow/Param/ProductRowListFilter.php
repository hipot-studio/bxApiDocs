<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\ProductRow\Param;

use Bitrix\Main\ArgumentException;

final class ProductRowListFilter
{
	public function __construct(
		private readonly ?int $ownerId = null,
		private readonly ?int $ownerTypeId = null,
		private readonly ?array $ids = null,
		private readonly ?array $productIds = null,
		private readonly array $ranges = [],
	)
	{
		if ($ownerId !== null && $ownerId <= 0)
		{
			throw new ArgumentException('Owner ID must be positive.', 'ownerId');
		}
		if (
			$ownerTypeId !== null
			&& ($ownerTypeId <= 0 || \CCrmOwnerTypeAbbr::ResolveByTypeID($ownerTypeId) === \CCrmOwnerTypeAbbr::Undefined)
		)
		{
			throw new ArgumentException('Owner type ID is not supported.', 'ownerTypeId');
		}
		foreach (['ids' => $ids, 'productIds' => $productIds] as $name => $values)
		{
			if ($values === null)
			{
				continue;
			}
			if (!array_is_list($values))
			{
				throw new ArgumentException('Expected a list of integer IDs.', $name);
			}
			foreach ($values as $value)
			{
				if (!is_int($value))
				{
					throw new ArgumentException('Expected a list of integer IDs.', $name);
				}
			}
		}
		foreach ($ranges as $field => $bounds)
		{
			if (!in_array($field, ['id', 'ownerId', 'productId'], true) || !is_array($bounds) || !array_is_list($bounds))
			{
				throw new ArgumentException('Unsupported range field.', 'ranges');
			}
			foreach ($bounds as $bound)
			{
				if (!is_array($bound) || count($bound) !== 2 || !array_is_list($bound))
				{
					throw new ArgumentException('Invalid range condition.', 'ranges');
				}
				[$operator, $value] = $bound;
				$isBetween = $operator === 'between';
				if ($isBetween)
				{
					$valid = is_array($value) && array_is_list($value) && count($value) === 2
						&& is_int($value[0]) && is_int($value[1]);
				}
				else
				{
					$valid = in_array($operator, ['>', '>=', '<', '<='], true) && is_int($value);
				}
				if (!$valid || ($field === 'ownerId' && ($isBetween
					? $value[0] <= 0 || $value[1] <= 0
					: $value <= 0)))
				{
					throw new ArgumentException('Invalid range value.', 'ranges');
				}
			}
		}
	}

	public function getOwnerId(): ?int
	{
		return $this->ownerId;
	}

	public function getOwnerTypeId(): ?int
	{
		return $this->ownerTypeId;
	}

	public function getIds(): ?array
	{
		return $this->ids;
	}

	public function getProductIds(): ?array
	{
		return $this->productIds;
	}

	public function getRanges(): array
	{
		return $this->ranges;
	}
}
