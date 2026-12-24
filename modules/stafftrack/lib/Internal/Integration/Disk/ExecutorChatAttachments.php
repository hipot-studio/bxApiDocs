<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Disk;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Ui\Text;
use Bitrix\Main\UI\Viewer\PreviewManager;
use CFile;

final class ExecutorChatAttachments
{
	/** @var list<File> */
	private array $sources = [];

	public function __construct(private readonly int $authorId)
	{
	}

	/**
	 * @param array $fileIds
	 * @return list<int>
	 */
	public function stage(array $fileIds): array
	{
		$files = FileResolver::loadForExecutorChat($fileIds, $this->authorId);
		if ($files === [])
		{
			return [];
		}

		$storage = Driver::getInstance()->getStorageByUserId($this->authorId);
		$folder = $storage?->getFolderForUploadedFiles();
		if (!$folder instanceof Folder || !$folder->canAdd($storage->getSecurityContext($this->authorId)))
		{
			return [];
		}

		$ids = [];
		foreach ($files as $data)
		{
			$ids[] = (int)$this->stageFile($folder, $data)->getId();
		}

		return $ids;
	}

	public function discard(): void
	{
		foreach ($this->sources as $source)
		{
			try
			{
				if (!$source->delete($this->authorId))
				{
					error_log('StaffTrack could not remove a temporary check-in chat attachment');
				}
			}
			catch (\Throwable $exception)
			{
				error_log('StaffTrack check-in attachment cleanup: ' . $exception::class);
			}
		}
		$this->sources = [];
	}

	private function stageFile(Folder $folder, array $data): File
	{
		$originalId = (int)$data['ID'];
		$copyId = FileSaver::duplicateStoredFile($data);
		if ($copyId === null)
		{
			throw new \RuntimeException('Cannot copy a check-in attachment');
		}

		$source = null;
		try
		{
			$source = $folder->addFile([
				'NAME' => Text::correctFilename($data['ORIGINAL_NAME'] ?: $data['FILE_NAME']),
				'FILE_ID' => $copyId,
				'SIZE' => (int)$data['FILE_SIZE'],
				'CREATED_BY' => $this->authorId,
			], [], true);
			if (!$source instanceof File)
			{
				throw new \RuntimeException('Cannot stage a check-in attachment');
			}

			$this->sources[] = $source;
			if (str_starts_with((string)$data['CONTENT_TYPE'], 'video/'))
			{
				$preview = (new PreviewManager())->getFilePreviewEntryByFileId($originalId);
				$poster = isset($preview['PREVIEW_IMAGE_ID'])
					? CFile::MakeFileArray((int)$preview['PREVIEW_IMAGE_ID'])
					: null
				;
				if (is_array($poster))
				{
					$source->attachImagePreview($poster);
				}
			}

			return $source;
		}
		finally
		{
			if (!$source instanceof File)
			{
				CFile::Delete($copyId);
			}
		}
	}
}
