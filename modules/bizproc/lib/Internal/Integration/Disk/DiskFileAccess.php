<?php
declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Disk;

use Bitrix\Disk\File;
use Bitrix\Main\Loader;

/**
 * Files of Disk a user may hand out. An id of a Disk object is only a number in a template, so the right of
 * the user is checked for every object on every call; download - not read - is the right a copy outside of
 * Disk needs.
 */
final class DiskFileAccess
{
	/**
	 * @param array $objectIds ids of Disk objects; ids that are not positive numbers are skipped
	 * @return File[] files the user may download, in the order of the ids and without repeats
	 */
	public function filterDownloadable(array $objectIds, int $userId): array
	{
		if ($userId <= 0 || !Loader::includeModule('disk'))
		{
			return [];
		}

		$files = [];
		foreach ($this->normalizeIds($objectIds) as $objectId)
		{
			$file = File::loadById($objectId);
			if ($file instanceof File && $this->canDownload($file, $userId))
			{
				$files[] = $file;
			}
		}

		return $files;
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $objectIds): array
	{
		$ids = [];
		foreach ($objectIds as $objectId)
		{
			if (!is_scalar($objectId) || !is_numeric($objectId))
			{
				continue;
			}

			$objectId = (int)$objectId;
			if ($objectId > 0)
			{
				$ids[$objectId] = $objectId;
			}
		}

		return array_values($ids);
	}

	private function canDownload(File $file, int $userId): bool
	{
		$storage = $file->getStorage();
		if (!$storage)
		{
			return false;
		}

		return $file->canDownload($storage->getSecurityContext($userId));
	}
}
