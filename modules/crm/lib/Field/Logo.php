<?php

namespace Bitrix\Crm\Field;

use Bitrix\Main\Result;

final class Logo extends SystemFile
{
	protected function checkBoundFile(int $fileId): Result
	{
		return $this->fileUploader->checkFileById($this, $fileId, false);
	}
}
