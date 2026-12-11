<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Item\ProductRow;

use Bitrix\Crm\V2\Infrastructure\Rest\CustomController\AbstractPortalAdminController;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Item\ProductRow\ProductRowListItemDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Item\ProductRow\ProductRowListDtoMapper;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Item\ProductRow\ProductRowListQueryMapper;
use Bitrix\Crm\V2\Public\Provider\ProductRow\ProductRowListProvider;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

#[DtoType(ProductRowListItemDto::class)]
final class ProductRowList extends AbstractPortalAdminController
{
	public const DESCRIPTION = 'Lists CRM product rows across all owner types. '
		. 'Filter supports AND only: id/productId (=, in, >, >=, <, <=, between), '
		. 'ownerId (=, >, >=, <, <=, between), ownerTypeId (= only). '
		. 'OR, negation and expressions are unsupported. '
		. 'ownerTypeId matches the canonical stored code; rows with another code may display the same ownerTypeId.';

	#[Description(self::DESCRIPTION)]
	#[McpTool(toolSetCode: 'crm_rest_v3_product_row', descriptionOverride: self::DESCRIPTION)]
	public function listAction(ListRequest $request): ListResponse
	{
		$mapper = new ProductRowListQueryMapper();
		$result = (new ProductRowListProvider($this->userId))->getList(
			$mapper->mapFilter($request->filter),
			$mapper->mapSort($request->order),
			$mapper->mapPager($request->pagination),
		);
		if (!$result->isSuccess())
		{
			throw new AccessDeniedException();
		}

		return new ListResponse((new ProductRowListDtoMapper())->mapCollection($result->getProductRows(), $request));
	}
}
