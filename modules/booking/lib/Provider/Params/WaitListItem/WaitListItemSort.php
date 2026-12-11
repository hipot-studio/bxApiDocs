<?php

declare(strict_types=1);

namespace Bitrix\Booking\Provider\Params\WaitListItem;

use Bitrix\Booking\Provider\Params\Sort;

class WaitListItemSort extends Sort
{
	protected function getAllowedFields(): array
	{
		return [
			'ID',
			'CREATED_AT',
		];
	}
}
