<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\ProductRow\Param;

use Bitrix\Main\ArgumentException;

final class ProductRowListSort
{
	private readonly array $order;

	public function __construct(array $order = [])
	{
		$normalized = [];
		foreach ($order as $field => $direction)
		{
			if (
				!in_array($field, ['id', 'sort'], true)
				|| !is_string($direction)
				|| !in_array(strtoupper($direction), ['ASC', 'DESC'], true)
			)
			{
				throw new ArgumentException('Invalid product row order.', 'order');
			}
			$normalized[$field] = strtoupper($direction);
		}
		$normalized['id'] ??= 'ASC';
		$this->order = $normalized;
	}

	public function getRaw(): array
	{
		return $this->order;
	}
}
