<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Provider\Thumbnail;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Repository\Thumbnail\FilePreviewRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\UI\Viewer\FilePreviewTable;

/**
 * Reads thumbnails of a page of files at once. A failure is logged and the files stay with their icons.
 */
final class ThumbnailProvider
{
	public function __construct(
		private readonly FilePreviewRepository $previews = new FilePreviewRepository(),
	)
	{
	}

	/**
	 * The picture is shown by the first row of the file, as the viewer reads it. An older main put the picture
	 * of a document into a row of its own after the pdf: such rows are gathered into the first one here, once.
	 *
	 * @param int[] $bFileIds
	 * @return array<int, int> b_file id => b_file id of its thumbnail picture, only files that have one
	 */
	public function getPreviewImageIds(array $bFileIds): array
	{
		$bFileIds = array_values(array_unique(array_filter(
			array_map('intval', $bFileIds),
			static fn(int $id): bool => $id > 0,
		)));
		if (empty($bFileIds))
		{
			return [];
		}

		try
		{
			$rows = FilePreviewTable::query()
				->setSelect(['FILE_ID', 'PREVIEW_IMAGE_ID'])
				->whereIn('FILE_ID', $bFileIds)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
			;
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, ['files' => count($bFileIds)]);

			return [];
		}

		$previewImageIds = [];
		$firstRowSeen = [];
		$separated = [];
		foreach ($rows as $row)
		{
			$fileId = (int)$row['FILE_ID'];
			$previewImageId = (int)$row['PREVIEW_IMAGE_ID'];
			if (!isset($firstRowSeen[$fileId]))
			{
				$firstRowSeen[$fileId] = true;
				if ($previewImageId > 0)
				{
					$previewImageIds[$fileId] = $previewImageId;
				}

				continue;
			}

			// the newest picture wins, as mergeRows takes it
			if ($previewImageId > 0 && !isset($previewImageIds[$fileId]))
			{
				$separated[$fileId] = $previewImageId;
			}
		}

		foreach ($separated as $fileId => $previewImageId)
		{
			try
			{
				$this->previews->mergeRows($fileId);
				$previewImageIds[$fileId] = $previewImageId;
			}
			catch (\Throwable $exception)
			{
				$this->logFailure($exception, ['fileId' => $fileId]);
			}
		}

		return $previewImageIds;
	}

	/**
	 * Sources of the files among the objects, in their order. The row of a link has no b_file of its own:
	 * a link gets the b_file, name and size of its original, read for all links at once.
	 *
	 * @param BaseObject[] $objects
	 * @return array<int, ThumbnailSource> by object id
	 */
	public function resolveSources(array $objects): array
	{
		$files = [];
		$realObjectIds = [];
		foreach ($objects as $object)
		{
			if (!$object instanceof File)
			{
				continue;
			}

			$files[(int)$object->getId()] = $object;
			if ($object->isLink())
			{
				$realObjectIds[] = (int)$object->getRealObjectId();
			}
		}

		try
		{
			$originals = $this->loadOriginals($realObjectIds);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, ['links' => count($realObjectIds)]);
			$originals = [];
		}

		$sources = [];
		foreach ($files as $objectId => $file)
		{
			$source = $file->isLink()
				? $this->buildLinkSource($objectId, $originals[(int)$file->getRealObjectId()] ?? null)
				: new ThumbnailSource(
					$objectId,
					$objectId,
					(int)$file->getFileId(),
					(string)$file->getName(),
					(int)$file->getSize(),
				)
			;

			if ($source !== null && $source->fileId > 0)
			{
				$sources[$objectId] = $source;
			}
		}

		return $sources;
	}

	/**
	 * @param int[] $realObjectIds
	 * @return array<int, array> rows of the originals by id
	 */
	private function loadOriginals(array $realObjectIds): array
	{
		$realObjectIds = array_values(array_unique(array_filter($realObjectIds)));
		if (empty($realObjectIds))
		{
			return [];
		}

		$rows = ObjectTable::query()
			->setSelect(['ID', 'NAME', 'FILE_ID', 'SIZE'])
			->whereIn('ID', $realObjectIds)
			->where('TYPE', ObjectTable::TYPE_FILE)
			->fetchAll()
		;

		return array_column($rows, null, 'ID');
	}

	private function buildLinkSource(int $objectId, ?array $original): ?ThumbnailSource
	{
		if ($original === null)
		{
			return null;
		}

		return new ThumbnailSource(
			$objectId,
			(int)$original['ID'],
			(int)$original['FILE_ID'],
			(string)$original['NAME'],
			(int)$original['SIZE'],
		);
	}

	private function logFailure(\Throwable $exception, array $context): void
	{
		LoggerFactory::create('thumbnail', feature: 'thumbnail')->error(
			'Thumbnails could not be read: {message}',
			['message' => $exception->getMessage()] + $context,
		);
	}
}
