<?php

declare(strict_types=1);

namespace Bitrix\UI\RichText\Disk;

use Bitrix\Disk\Folder;
use Bitrix\Disk\File;
use Bitrix\Disk\Storage;

interface ContextProvider
{
	public function getWritableField(array $identity, int $userId): ?array;

	/** @return array{folder: Folder, storage: Storage}|null */
	public function getUploadTarget(array $identity, int $userId): ?array;

	public function withUploadAccess(Folder $folder, Storage $storage, callable $operation): mixed;

	public function confirmUpload(File $file, int $userId): bool;

	public function onUploadedFileRemoved(int $objectId, int $fileId): void;
}
