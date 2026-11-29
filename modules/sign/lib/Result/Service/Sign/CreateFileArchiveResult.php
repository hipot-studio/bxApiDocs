<?php

namespace Bitrix\Sign\Result\Service\Sign;

use Bitrix\Sign\Result\SuccessResult;

class CreateFileArchiveResult extends SuccessResult
{
	public function __construct(
		public readonly string $filePath,
		public readonly string $fileName,
	)
	{
	}
}
