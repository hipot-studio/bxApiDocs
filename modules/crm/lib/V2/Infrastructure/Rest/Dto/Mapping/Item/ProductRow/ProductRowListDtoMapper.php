<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Item\ProductRow;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Item\ProductRow\ProductRowListItemDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure\RequestSelectedFields;
use Bitrix\Crm\V2\Public\Entity\ProductRow\ProductRowViewCollection;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;

final class ProductRowListDtoMapper
{
	public function mapCollection(ProductRowViewCollection $rows, ListRequest $request): DtoCollection
	{
		$collection = new DtoCollection(ProductRowListItemDto::class);
		$fields = RequestSelectedFields::resolve($request, 'id');
		foreach ($rows as $row)
		{
			$dto = new ProductRowListItemDto();
			foreach ($fields as $field)
			{
				$getter = 'get' . ucfirst($field);
				$dto->{$field} = $row->{$getter}();
			}
			$collection->add($dto);
		}

		return $collection;
	}
}
