<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

use Bitrix\Disk\Internal\Service\Restrictions\ContentHeadReader;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\IO;

final class BFileStoredContent implements StoredContent
{
	public function isInCloud(int $fileId): ?bool
	{
		$row = $this->getRow($fileId);

		return $row === null ? null : ContentHeadReader::isCloudHandler($row['HANDLER_ID'] ?? null);
	}

	public function getLocalPath(int $fileId): ?string
	{
		$row = $this->getRow($fileId);
		if ($row === null || ContentHeadReader::isCloudHandler($row['HANDLER_ID'] ?? null))
		{
			return null;
		}

		// Not CFile::getFileSRC: it gives the address for a browser, prefixed by BX_IMG_SERVER or a handler.
		$fileName = (string)($row['FILE_NAME'] ?? '');
		if ($fileName === '')
		{
			return null;
		}
		$uploadDir = (string)Option::get('main', 'upload_dir', 'upload');
		$source = str_replace('//', '/', '/' . $uploadDir . '/' . ($row['SUBDIR'] ?? '') . '/' . $fileName);

		$path = IO\Path::convertLogicalToPhysical(Application::getDocumentRoot() . $source);

		return is_file($path) ? $path : null;
	}

	public function readHead(int $fileId): ?string
	{
		return (new ContentHeadReader())->readStoredHead($fileId, $this->isInCloud($fileId));
	}

	private function getRow(int $fileId): ?array
	{
		if ($fileId <= 0)
		{
			return null;
		}

		$row = \CFile::getFileArray($fileId);

		return is_array($row) ? $row : null;
	}
}
