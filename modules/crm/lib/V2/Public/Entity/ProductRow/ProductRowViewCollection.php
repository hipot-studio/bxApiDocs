<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Entity\ProductRow;

use Bitrix\Main\Entity\EntityCollection;

/** @extends EntityCollection<ProductRowView> */
final class ProductRowViewCollection extends EntityCollection
{
	/** @return ProductRowView[] */
	public function getAll(): array
	{
		return $this->items;
	}

	protected static function getEntityClass(): string
	{
		return ProductRowView::class;
	}
}
