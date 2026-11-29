<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Sign\Contract;

class RowFiles implements Contract\Item
{
	public function __construct(
		public readonly ?File $signed = null,
		public readonly ?File $printVersion = null,
		public readonly ?string $viewUrl = null,
	)
	{}
}
