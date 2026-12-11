<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Item\ProductRow;

use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\Title;

#[Title('CRM product row')]
final class ProductRowListItemDto extends ProductRowDto
{
	#[Filterable]
	public int $ownerTypeId;
}
