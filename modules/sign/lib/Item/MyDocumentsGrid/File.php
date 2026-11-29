<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Sign\Contract;

class File implements Contract\Item
{
	public function __construct(
		public ?int $entityFileCode,
		public ?string $ext,
		public ?string $url,
		// storage file id: for server-side operations only, the markup gets the url
		public ?int $fileId = null,
	)
	{}
}