<?php

namespace Bitrix\Sign\Item\Api\Company;

class ProviderStateListRequest implements \Bitrix\Sign\Contract\Item
{
	public function __construct(
		public array $companyUids,
	)
	{
	}
}
