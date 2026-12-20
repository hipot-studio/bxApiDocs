<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Attachment;

use Bitrix\Main\FileTable;

/**
 * Files of stored attachments as the file layer resolves them: an id with a replacement answers with the row
 * of the replacement (@see \CFile::GetFromDb()), so the id stays alive while its own row or a stored
 * replacement exists, and its row is kept under the id it was asked by.
 * Own rows are looked up in bulk; replacements are left to \CFile, the only public reader of them.
 */
class AttachmentFileReader
{
	private const ID_CHUNK_SIZE = 500;

	/**
	 * Tells which ids \CFile::getFileArray() would answer with a row. Ids with their own row are found by one
	 * query per chunk; each id without it is asked from \CFile::getFileArray() on its own, which also sees
	 * a stored replacement, so only replaced and gone files cost a call each.
	 *
	 * @param int[] $fileIds
	 * @return array<int, true> The existing ids in the order they were asked
	 */
	public function findExistingFileIds(array $fileIds): array
	{
		$existingIds = [];
		foreach (array_chunk($this->normalizeIds($fileIds), self::ID_CHUNK_SIZE) as $chunk)
		{
			$storedIds = $this->selectStoredIds($chunk);
			foreach ($chunk as $fileId)
			{
				if (isset($storedIds[$fileId]) || $this->isAnsweredByFileLayer($fileId))
				{
					$existingIds[$fileId] = true;
				}
			}
		}

		return $existingIds;
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, array> Rows of \CFile::getFileArray() by the id they were asked by
	 */
	public function getFileRows(array $fileIds): array
	{
		$rows = [];
		foreach ($this->normalizeIds($fileIds) as $fileId)
		{
			$row = \CFile::getFileArray($fileId);
			if (is_array($row))
			{
				$rows[$fileId] = $row;
			}
		}

		return $rows;
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, true>
	 */
	private function selectStoredIds(array $fileIds): array
	{
		$rows = FileTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $fileIds)
			->fetchAll()
		;

		return array_fill_keys(array_map('intval', array_column($rows, 'ID')), true);
	}

	private function isAnsweredByFileLayer(int $fileId): bool
	{
		return is_array(\CFile::getFileArray($fileId));
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $fileIds): array
	{
		$normalized = [];
		foreach ($fileIds as $fileId)
		{
			$fileId = (int)$fileId;
			if ($fileId > 0)
			{
				$normalized[$fileId] = $fileId;
			}
		}

		return array_values($normalized);
	}
}
