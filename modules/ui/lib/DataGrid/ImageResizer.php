<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\File\Internal\FileVersionTable;

/**
 * Resized copies of the images of a page, such as the photos of people, with their files and their versions
 * read in two queries: CFile::ResizeImageGet given a file id reads its file by itself, a query for every image
 * on a cold cache.
 */
final class ImageResizer
{
	/**
	 * @param bool $immediate whether the copies are made at once rather than left to a delayed resize of the clouds
	 */
	public function __construct(
		private readonly int $width,
		private readonly int $height,
		private readonly int $resizeType = BX_RESIZE_IMAGE_EXACT,
		private readonly bool $immediate = false,
	)
	{
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, string> the sources of the resized images by file id, none for a file that is gone
	 */
	public function resize(array $fileIds): array
	{
		$fileIds = array_values(array_unique(array_filter(array_map('intval', $fileIds))));
		if (empty($fileIds))
		{
			return [];
		}

		// A photo with a mask is a version of the file the id keeps, and CFile::GetFileArray gives the version.
		$versionIds = [];
		$versions = FileVersionTable::query()
			->setSelect(['ORIGINAL_ID', 'VERSION_ID'])
			->whereIn('ORIGINAL_ID', $fileIds)
			->fetchAll()
		;
		foreach ($versions as $version)
		{
			$versionIds[(int)$version['ORIGINAL_ID']] = (int)$version['VERSION_ID'];
		}

		$files = [];
		$rows = \CFile::GetList([], ['@ID' => array_values(array_unique([...$fileIds, ...$versionIds]))]);
		while ($file = $rows->Fetch())
		{
			// an image no larger than the copy is given as it is, by the path CFile::GetFileArray adds
			$file['SRC'] = \CFile::GetFileSRC($file);
			$files[(int)$file['ID']] = $file;
		}

		$sources = [];
		$size = ['width' => $this->width, 'height' => $this->height];
		foreach ($fileIds as $fileId)
		{
			$file = $files[$versionIds[$fileId] ?? $fileId] ?? null;
			$resized = $file
				? \CFile::ResizeImageGet($file, $size, $this->resizeType, false, false, $this->immediate)
				: null
			;
			if (!empty($resized['src']))
			{
				$sources[$fileId] = (string)$resized['src'];
			}
		}

		return $sources;
	}
}
