<?php

namespace Bitrix\Sign\Item\Api\Company;

use Bitrix\Sign\Item;

class ProviderStateListResponse extends Item\Api\Response
{
	public array $results;

	public function __construct(array $results)
	{
		$this->results = $results;
	}
}
