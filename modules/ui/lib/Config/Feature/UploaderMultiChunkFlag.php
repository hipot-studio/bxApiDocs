<?php

namespace Bitrix\UI\Config\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Loader;

/**
 * Enables multichunk upload (parallel and presigned chunk upload) in the file uploader.
 * Explicit "parallelChunkUpload" and "presignedChunkUpload" settings take precedence over the flag.
 *
 * @see \Bitrix\UI\FileUploader\Configuration
 */
class UploaderMultiChunkFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	public function getRequirements(): array
	{
		return [
			static fn (): bool => Loader::includeModule('ui'),
		];
	}
}
