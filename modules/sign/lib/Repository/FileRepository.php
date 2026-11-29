<?php

namespace Bitrix\Sign\Repository;

use Bitrix\Main;
use Bitrix\Main\Web\MimeType;
use Bitrix\Sign\Item;

class FileRepository
{
	private const MODULE_ID = 'sign';
	private const DOWNLOAD_SOURCE_CHUNK_SIZE = 500;

	public function __construct(
		private string $path,
	)
	{
	}

	public function put(Item\Fs\File $file): Main\Result
	{
		$result = new Main\Result();
		if ($file->content->data === null)
		{
			return $result->addError(new Main\Error('Can not save file. Content data is not set.'));
		}

		$saveParameters = $this->prepareSave($file, $result);
		if ($saveParameters === null)
		{
			return $result;
		}

		$id = (int)\CFile::SaveFile(
			arFile: [
				'MODULE_ID' => self::MODULE_ID,
				'name' => $file->name,
				'type' => $saveParameters['type'],
				'content' => $file->content->data,
			],
			strSavePath: $this->path,
			dirAdd: $saveParameters['fileDir'],
		);
		if ($id)
		{
			$file->type = $saveParameters['type'];
			$file->id = $id;
			return $result;
		}

		return $result->addError(new Main\Error('Can not save file'));
	}

	public function putFromPath(Item\Fs\File $file, string $sourcePath): Main\Result
	{
		$result = new Main\Result();
		$saveParameters = $this->prepareSave($file, $result);
		if ($saveParameters === null)
		{
			return $result;
		}

		$sourcePath = realpath($sourcePath);
		if ($sourcePath === false || !is_file($sourcePath) || !is_readable($sourcePath))
		{
			return $result->addError(new Main\Error('Can not save file. Source file does not exist.'));
		}

		$sourceSize = filesize($sourcePath);
		if ($sourceSize === false)
		{
			return $result->addError(new Main\Error('Can not save file. Source file size is unavailable.'));
		}

		$id = (int)\CFile::SaveFile(
			arFile: [
				'MODULE_ID' => self::MODULE_ID,
				'name' => $file->name,
				'type' => $saveParameters['type'],
				'tmp_name' => $sourcePath,
				'size' => $sourceSize,
			],
			strSavePath: $this->path,
			dirAdd: $saveParameters['fileDir'],
		);
		if ($id)
		{
			$file->type = $saveParameters['type'];
			$file->id = $id;
			$file->size = $sourceSize;

			return $result;
		}

		return $result->addError(new Main\Error('Can not save file'));
	}

	/**
	 * @return array{fileDir: string, type: string}|null
	 */
	private function prepareSave(Item\Fs\File $file, Main\Result $result): ?array
	{
		if (Main\IO\Path::getName($file->name) !== $file->name)
		{
			$result->addError(new Main\Error('Can not save file. Wrong file name.'));

			return null;
		}

		if (!Main\IO\Path::validateFilename($file->name))
		{
			$result->addError(new Main\Error('Can not save file. Invalid file name format.'));

			return null;
		}

		$documentRoot = Main\Application::getDocumentRoot();
		if ($documentRoot === null)
		{
			$result->addError(new Main\Error('Can not save file. Invalid document root.'));

			return null;
		}

		$fileDir = $this->trimSlashes($file->dir);
		$paths = [
			$documentRoot,
			$this->trimSlashes(Main\Config\Option::get('main', 'upload_dir', 'upload')),
			$this->trimSlashes($this->path),
			$fileDir,
			$file->name,
		];
		$path = implode('/', array_filter($paths));

		if (!preg_match('/^((?!\.\/).)*$/', $path))
		{
			$result->addError(new Main\Error('Can not save file. You can use only absolute path.'));

			return null;
		}

		if (!Main\IO\Path::validate($path))
		{
			$result->addError(new Main\Error('Can not save file. Invalid path: ' . $path));

			return null;
		}

		if (Main\IO\File::isFileExists($path))
		{
			$result->addError(new Main\Error('Can not save file. File already exists in filesystem.'));

			return null;
		}

		$type = MimeType::normalize($file->type ?: self::getMimeTypeByFileName($file->name));

		return [
			'fileDir' => $fileDir,
			'type' => $type,
		];
	}

	private function trimSlashes(string $path): string
	{
		$path = rtrim($path, '/');

		return trim($path, '/');
	}

	public function copyById(int $id): ?Item\Fs\File
	{
		$newId = \CFile::CloneFile($id);
		if (!$newId)
		{
			return null;
		}
		return $this->getById($newId);
	}

	public function deleteById(int $id): Main\Result
	{
		\CFile::delete($id);

		return new Main\Result();
	}

	/**
	 * @param array<int> $ids
	 *
	 * @return Main\Result
	 */
	public function deleteByIds(array $ids): Main\Result
	{
		foreach ($ids as $id)
		{
			$this->deleteById($id);
		}

		return new Main\Result();
	}

	public function getFileSrc(int $id): ?string
	{
		$fileArray = \CFile::GetFileArray($id);
		if($fileArray === false)
		{
			return null;
		}

		return $fileArray['SRC'] ?? null;
	}

	public function getById(int $id, bool $readContent = false): ?Item\Fs\File
	{
		$fileData = \CFile::getFileArray($id);
		if (!$fileData)
		{
			return null;
		}

		$file = $this->extractItemFromFileData($id, $fileData);

		if ($readContent)
		{
			$this->readContent($file);
		}

		return $file;
	}

	/**
	 * Reads the given files in a single query, unlike a per-id sequence of getById().
	 *
	 * @param list<int> $ids
	 */
	public function listByIds(array $ids): Item\Fs\FileCollection
	{
		$ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
		if ($ids === [])
		{
			return new Item\Fs\FileCollection();
		}

		$collection = new Item\Fs\FileCollection();
		$rows = \CFile::GetList([], ['@ID' => $ids]);
		while ($fileData = $rows->Fetch())
		{
			$collection->addItem($this->extractItemFromFileData((int)$fileData['ID'], $fileData));
		}

		return $collection;
	}

	/**
	 * Reads file metadata in bounded batches and resolves paths without the per-file b_file query made by
	 * CFile::MakeFileArray(). External storage handlers still materialize each requested file as needed.
	 *
	 * @param list<int> $ids
	 *
	 * @return array<int, array{name: string, path: string}> by file identifier, in request order
	 */
	public function listDownloadSourcesByIds(array $ids): array
	{
		$ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
		if ($ids === [])
		{
			return [];
		}

		$rowsById = [];
		foreach (array_chunk($ids, self::DOWNLOAD_SOURCE_CHUNK_SIZE) as $chunk)
		{
			$rows = Main\FileTable::getList([
				'select' => ['*'],
				'filter' => ['@ID' => $chunk],
				'order' => ['ID' => 'ASC'],
			]);
			while ($fileData = $rows->Fetch())
			{
				$rowsById[(int)$fileData['ID']] = $fileData;
			}
		}

		$sources = [];
		foreach ($ids as $id)
		{
			$fileData = $rowsById[$id] ?? null;
			if ($fileData === null)
			{
				continue;
			}

			$source = $this->resolveDownloadSource($fileData);
			if ($source !== null)
			{
				$sources[$id] = $source;
			}
		}

		return $sources;
	}

	/** @return array{name: string, path: string}|null */
	private function resolveDownloadSource(array $fileData): ?array
	{
		$fileArray = [];
		$isExternal = false;
		foreach (GetModuleEvents('main', 'OnMakeFileArray', true) as $event)
		{
			if (ExecuteModuleEventEx($event, [$fileData, &$fileArray]))
			{
				$isExternal = true;
				break;
			}
		}

		if (!$isExternal)
		{
			$path = implode('/', [
				(string)Main\Application::getDocumentRoot(),
				trim(Main\Config\Option::get('main', 'upload_dir', 'upload'), '/'),
				trim((string)$fileData['SUBDIR'], '/'),
				(string)$fileData['FILE_NAME'],
			]);
			$fileArray = [
				'name' => $fileData['ORIGINAL_NAME'] ?: $fileData['FILE_NAME'],
				'tmp_name' => \CBXVirtualIo::GetInstance()->GetPhysicalName($path),
			];
		}

		$name = $fileArray['name'] ?? null;
		$path = $fileArray['tmp_name'] ?? null;
		if (!is_string($name) || $name === '' || !is_string($path) || $path === '')
		{
			return null;
		}

		return ['name' => $name, 'path' => $path];
	}

	private function extractItemFromFileData(int $id, array $fileData): Item\Fs\File
	{
		$dir = $fileData['SUBDIR'];
		if (mb_strpos($dir, $this->path) === 0)
		{
			$dir = mb_substr($dir, mb_strlen($this->path) + 1);
		}

		$file = new Item\Fs\File(
			name: $fileData['FILE_NAME'],
			dir: $dir,
			type: $fileData['CONTENT_TYPE'],
			id: $id,
			isImage: MimeType::isImage($fileData['CONTENT_TYPE']),
		);
		// Size comes from the b_file row: the constructor only weighs unread content, which is empty
		// after listByIds(), and callers that bound an operation by weight have nothing else to use.
		$file->size = (int)($fileData['FILE_SIZE'] ?? 0);

		return $file;
	}

	public function readContent(Item\Fs\File $file): Item\Fs\FileContent
	{
		$path = \CFile::MakeFileArray($file->id)['tmp_name'] ?? '';
		if (!$path || !Main\IO\File::isFileExists($path))
		{
			return $file->content;
		}

		$data = Main\IO\File::getFileContents($path);
		$file->content->data = ($data === null || $data === false) ? '' : $data;
		return $file->content;
	}

	public function list(int ...$ids): Item\Fs\FileCollection
	{
		$collection = new Item\Fs\FileCollection();
		foreach ($ids as $id)
		{
			$file = $this->getById($id);
			if ($file)
			{
				$collection->addItem($file);
			}
		}

		return $collection;
	}

	protected static function getMimeTypeByFileName($fileName): string
	{
		$extension = mb_strtolower(getFileExtension($fileName));
		$list = MimeType::getMimeTypeList();
		if (isset($list[$extension]))
		{
			return $list[$extension];
		}

		return 'text/plain';
	}
}
