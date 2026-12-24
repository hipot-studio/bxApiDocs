<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Contract;

interface CloudImportFolderPageInterface extends CloudImportInterface
{
	/** @return array{items: array, nextCursor: string|null}|null */
	public function listPickerFolderPage(string $path, string $folderId, ?string $cursor): ?array;
}
