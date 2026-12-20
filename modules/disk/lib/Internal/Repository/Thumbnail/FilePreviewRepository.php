<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Repository\Thumbnail;

use Bitrix\Main\UI\Viewer\FilePreviewTable;

/**
 * Previews of a b_file as main keeps them. One file may have several rows: the transformer sends the view and
 * the picture in separate callbacks, and each of them adds its own row while none is there yet. So the state
 * of a file is read across all its rows, never from the first one.
 */
class FilePreviewRepository
{
	/**
	 * @return int[] ids of the pictures of the file, the newest first
	 */
	public function findPreviewImageIds(int $fileId): array
	{
		if ($fileId <= 0)
		{
			return [];
		}

		$rows = FilePreviewTable::query()
			->setSelect(['PREVIEW_IMAGE_ID'])
			->where('FILE_ID', $fileId)
			->where('PREVIEW_IMAGE_ID', '>', 0)
			->setOrder(['ID' => 'DESC'])
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['PREVIEW_IMAGE_ID'], $rows);
	}

	public function hasPreviewImage(int $fileId): bool
	{
		return !empty($this->findPreviewImageIds($fileId));
	}

	/**
	 * Whether the viewer has got its mp4/pdf for the file.
	 */
	public function hasView(int $fileId): bool
	{
		if ($fileId <= 0)
		{
			return false;
		}

		$row = FilePreviewTable::query()
			->setSelect(['ID'])
			->where('FILE_ID', $fileId)
			->where('PREVIEW_ID', '>', 0)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	/**
	 * Gathers the rows of the file into the first one, which the viewer and the file read: its own view and
	 * picture stay, the missing ones are taken from the newest other rows. The previews left unused are deleted.
	 */
	public function mergeRows(int $fileId): void
	{
		if ($fileId <= 0)
		{
			return;
		}

		$rows = FilePreviewTable::query()
			->setSelect(['ID', 'PREVIEW_ID', 'PREVIEW_IMAGE_ID'])
			->where('FILE_ID', $fileId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
		if (count($rows) < 2)
		{
			return;
		}

		$kept = array_shift($rows);
		$previewId = (int)$kept['PREVIEW_ID'];
		$previewImageId = (int)$kept['PREVIEW_IMAGE_ID'];
		foreach (array_reverse($rows) as $row)
		{
			$previewId = $previewId ?: (int)$row['PREVIEW_ID'];
			$previewImageId = $previewImageId ?: (int)$row['PREVIEW_IMAGE_ID'];
		}

		FilePreviewTable::update($kept['ID'], [
			'PREVIEW_ID' => $previewId ?: null,
			'PREVIEW_IMAGE_ID' => $previewImageId ?: null,
		]);

		$unused = [];
		foreach ($rows as $row)
		{
			foreach ([(int)$row['PREVIEW_ID'], (int)$row['PREVIEW_IMAGE_ID']] as $id)
			{
				if ($id > 0 && $id !== $previewId && $id !== $previewImageId)
				{
					$unused[] = $id;
				}
			}

			// Deleting a row deletes its previews: the moved ones are taken out of it first.
			FilePreviewTable::update($row['ID'], ['PREVIEW_ID' => null, 'PREVIEW_IMAGE_ID' => null]);
			FilePreviewTable::delete($row['ID']);
		}

		foreach ($unused as $id)
		{
			\CFile::delete($id);
		}
	}
}
