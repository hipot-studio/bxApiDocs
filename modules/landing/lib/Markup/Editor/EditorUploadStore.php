<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\File;
use Bitrix\Landing\Markup\FileStore;
use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * The pictures uploaded in the editor for a block and not saved to a version of its package yet
 * (ADR 3).
 *
 * An upload is a package file bound to the block by a temporary binding of its own type: the commit
 * of a build keeps it temporary, so the clearTempFiles agent marks an upload no save took. The
 * description of the file names the block, the user it was uploaded by (its holder), the sha256 of its
 * bytes and its package path, and then the sha256 of the bytes the user gave when the stored ones differ
 * from them: a description without that tail is of an upload stored as given. An upload is live while its
 * binding is live, the file is a package file and the description names the same block and holder, a path
 * of the form the editor gives its pictures and, if any, a tail of a sha256:
 * a binding copied to another block, a file of another storage, a description of another holder or of
 * another path is no upload of the block for him.
 */
final class EditorUploadStore
{
	public const MARKER = 'landing.markup.editor-upload';

	// the length of b_file.DESCRIPTION: a longer description would be cut and lose the path
	private const DESCRIPTION_LIMIT = 255;
	// the parts MarkupEditorAdapter makes the path of a picture of the editor of
	public const PATH_PREFIX = 'images/retouch-';
	public const PATH_NAME_LENGTH = 16;
	// the types a picture of the editor is taken and served as
	public const TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

	private const HASH_PATTERN = '/^[0-9a-f]{64}$/D';

	// a path of these parts with an extension of one of the types; any other path is no upload
	private const PATH_PATTERN = '#^' . self::PATH_PREFIX . '[a-z0-9]{' . self::PATH_NAME_LENGTH . '}'
		. '\.(?:png|jpg|jpeg|webp|gif)$#D';

	/** @var \Closure(string, string): Result */
	private \Closure $saveAsset;

	/** @var \Closure(int, string): void */
	private \Closure $updateDesc;

	/**
	 * @param callable(string, string): Result|null $saveAsset Storage of a package file by its path and
	 *  content, data ['fileId' => int]; FileStore by default.
	 * @param callable(int, string): void|null $updateDesc Update of the description of a stored file;
	 *  CFile by default.
	 */
	public function __construct(?callable $saveAsset = null, ?callable $updateDesc = null)
	{
		$this->saveAsset = $saveAsset
			? \Closure::fromCallable($saveAsset)
			: static fn(string $path, string $content): Result => FileStore::saveAsset($path, $content);
		$this->updateDesc = $updateDesc
			? \Closure::fromCallable($updateDesc)
			: static function (int $fileId, string $description): void {
				\CFile::updateDesc($fileId, $description);
			};
	}

	/**
	 * Stores the content as a package file and binds it to the block as a temporary upload of the holder.
	 * A refusal of the storage (the disk quota among them) is given as it is; a description over the
	 * limit is refused before anything is written, a description not stored drops the file.
	 * @param string|null $sourceHash The sha256 of the bytes the user gave, when the content is made of them;
	 *  null or the hash of the content itself is an upload stored as given.
	 * @return Result Data: ['upload' => array{fileId: int, path: string, hash: string, sourceHash: string,
	 *  size: int}].
	 */
	public function save(int $blockId, int $userId, string $path, string $content, ?string $sourceHash = null): Result
	{
		$result = new Result();

		$hash = FileStore::hash($content);
		$sourceHash ??= $hash;
		$description = self::describe($blockId, $userId, $hash, $path, $sourceHash);
		if (
			$blockId <= 0
			|| $userId <= 0
			|| $path === ''
			|| preg_match(self::HASH_PATTERN, $sourceHash) !== 1
			|| strlen($description) > self::DESCRIPTION_LIMIT
		)
		{
			return $result->addError(self::notStored($path));
		}

		$saved = ($this->saveAsset)($path, $content);
		if (!$saved->isSuccess())
		{
			return $result->addErrors($saved->getErrors());
		}
		$fileId = (int)($saved->getData()['fileId'] ?? 0);
		if ($fileId <= 0)
		{
			return $result->addError(self::notStored($path));
		}

		if (!$this->describeFile($fileId, $description))
		{
			\CFile::delete($fileId);

			return $result->addError(self::notStored($path));
		}
		File::addToEditorUpload($blockId, $fileId);

		return $result->setData([
			'upload' => [
				'fileId' => $fileId,
				'path' => $path,
				'hash' => $hash,
				'sourceHash' => $sourceHash,
				'size' => strlen($content),
			],
		]);
	}

	/**
	 * The live uploads of the holder for the block, the earliest first; the size is the one of the
	 * stored file.
	 * @return list<array{fileId: int, path: string, hash: string, sourceHash: string, size: int}>
	 */
	public function findLive(int $blockId, int $userId): array
	{
		if ($blockId <= 0 || $userId <= 0)
		{
			return [];
		}

		return $this->readLive(File::getFilesFromEditorUpload($blockId), $blockId, $userId);
	}

	/**
	 * The live upload of the holder for the block by its file, read by the file alone.
	 * @return array{fileId: int, path: string, hash: string, sourceHash: string, size: int}|null
	 */
	public function findLiveByFile(int $blockId, int $fileId, int $userId): ?array
	{
		if ($blockId <= 0 || $fileId <= 0 || $userId <= 0)
		{
			return null;
		}

		return $this->readLive(File::getFilesFromEditorUpload($blockId, $fileId), $blockId, $userId)[0] ?? null;
	}

	/**
	 * The sha256 of the bytes the user gave for the files of the package described as uploads made of
	 * other bytes, by file. Neither the binding nor the block nor the holder of the description is
	 * checked: the caller tells the files it may recognize, a file of the package once uploaded in the
	 * editor keeps its description after a save took it.
	 * @param int[] $fileIds
	 * @return array<int, string>
	 */
	public function findSourceHashes(array $fileIds): array
	{
		$hashes = [];
		foreach (FileStore::getPackageFileRecords($fileIds, ['DESCRIPTION']) as $row)
		{
			$parsed = self::parseDescription((string)($row['DESCRIPTION'] ?? ''));
			if ($parsed !== null && $parsed['sourceHash'] !== null)
			{
				$hashes[(int)$row['ID']] = $parsed['sourceHash'];
			}
		}

		return $hashes;
	}

	/**
	 * Releases the uploads a save found before it applied the package, after the save succeeded: the
	 * bindings go at once, the files with them unless bound to anything else - the block holds the files
	 * the version took. An upload the list does not name stays: a second tab may have made it meanwhile.
	 * @param list<array{fileId: int}> $uploads
	 */
	public function releaseSaved(int $blockId, array $uploads): void
	{
		File::deleteEditorUploads($blockId, array_column($uploads, 'fileId'));
	}

	/**
	 * The uploads of the holder for the block among the files bound to it as uploads, the earliest first.
	 * @param int[] $fileIds
	 * @return list<array{fileId: int, path: string, hash: string, sourceHash: string, size: int}>
	 */
	private function readLive(array $fileIds, int $blockId, int $userId): array
	{
		$uploads = [];
		foreach (FileStore::getPackageFileRecords($fileIds, ['DESCRIPTION', 'FILE_SIZE']) as $row)
		{
			$parsed = self::parseDescription((string)($row['DESCRIPTION'] ?? ''));
			if ($parsed === null || $parsed['blockId'] !== (string)$blockId || $parsed['userId'] !== (string)$userId)
			{
				continue;
			}
			$uploads[] = [
				'fileId' => (int)$row['ID'],
				'path' => $parsed['path'],
				'hash' => $parsed['hash'],
				'sourceHash' => $parsed['sourceHash'] ?? $parsed['hash'],
				'size' => (int)$row['FILE_SIZE'],
			];
		}

		return $uploads;
	}

	/**
	 * The parts of a description of an upload of either form; null for any other description.
	 * @return array{blockId: string, userId: string, hash: string, path: string, sourceHash: string|null}|null
	 */
	private static function parseDescription(string $description): ?array
	{
		$prefix = self::MARKER . ':';
		if (!str_starts_with($description, $prefix))
		{
			return null;
		}
		// the path of the editor holds no colon, so a fifth part can only be the tail
		$parts = explode(':', substr($description, strlen($prefix)));
		if (
			(count($parts) !== 4 && count($parts) !== 5)
			|| preg_match(self::HASH_PATTERN, $parts[2]) !== 1
			|| preg_match(self::PATH_PATTERN, $parts[3]) !== 1
			|| (isset($parts[4]) && preg_match(self::HASH_PATTERN, $parts[4]) !== 1)
		)
		{
			return null;
		}

		return [
			'blockId' => $parts[0],
			'userId' => $parts[1],
			'hash' => $parts[2],
			'path' => $parts[3],
			'sourceHash' => $parts[4] ?? null,
		];
	}

	private function describeFile(int $fileId, string $description): bool
	{
		try
		{
			($this->updateDesc)($fileId, $description);
		}
		catch (Main\SystemException)
		{
			return false;
		}

		$row = Main\FileTable::getList([
			'select' => ['DESCRIPTION'],
			'filter' => ['=ID' => $fileId],
		])->fetch();

		return is_array($row) && (string)$row['DESCRIPTION'] === $description;
	}

	private static function describe(int $blockId, int $userId, string $hash, string $path, string $sourceHash): string
	{
		$parts = [self::MARKER, $blockId, $userId, $hash, $path];
		if ($sourceHash !== $hash)
		{
			$parts[] = $sourceHash;
		}

		return implode(':', $parts);
	}

	private static function notStored(string $path): Error
	{
		return new Error('The upload is not stored.', FileStore::ERROR_ASSET_NOT_STORED, ['path' => $path]);
	}
}
