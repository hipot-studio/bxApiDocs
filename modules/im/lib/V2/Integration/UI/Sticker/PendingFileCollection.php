<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\Sticker;

use Bitrix\Im\V2\Controller\Sticker\StickerUploader;
use Bitrix\Im\V2\Message\Sticker\CustomPacks;
use Bitrix\Main\Loader;
use Bitrix\UI\FileUploader\PendingFile;
use Bitrix\UI\FileUploader\Uploader;

Loader::requireModule('ui');

class PendingFileCollection
{
	/**
	 * A pack never holds more stickers than CustomPacks::MAX_STICKERS, so a request naming more uploads than
	 * that holds more files than any pack would take, and it is refused as a whole rather than read to the
	 * limit and cut: the files past the cut would reach neither the pack nor a refusal of their own. The
	 * limit is the very size of a pack: a request one upload past it is over the same limit as a request
	 * of a hundred, and both are answered the same way.
	 */
	public const MAX_UPLOADS = CustomPacks::MAX_STICKERS;

	protected \Bitrix\UI\FileUploader\PendingFileCollection $pendingFileCollection;
	/** @var array<int, array{uuid: string, previewUuid: string|null}> */
	protected array $uploads;
	protected bool $namesMoreUploadsThanAPackHolds;
	protected array $fileMap;

	/**
	 * @param string[] $uuids compatible form: files without preview frames
	 * @param array[] $items pairs of ['uuid' => string, 'previewUuid' => string|null]
	 */
	public function __construct(array $uuids = [], array $items = [])
	{
		$uploads = $this->readInput($uuids, $items);
		$this->namesMoreUploadsThanAPackHolds = count($uploads) > self::MAX_UPLOADS;
		// resolving a token is work of its own, and the request is refused whatever stands past the limit
		$this->uploads = array_slice($uploads, 0, self::MAX_UPLOADS);
		$this->pendingFileCollection = (new Uploader(new StickerUploader()))->getPendingFiles($this->collectUuids());
	}

	/**
	 * Whether the request named more uploads than a pack can ever hold, counted by the uploads it asks for
	 * rather than by the times it names them. Such a request is answered by its size alone: the uploads
	 * past the limit are never resolved, so the files behind them would otherwise be left out without a
	 * word about either the pack or themselves.
	 */
	public function namesMoreUploadsThanAPackHolds(): bool
	{
		return $this->namesMoreUploadsThanAPackHolds;
	}

	protected function getPendingFiles(): \Bitrix\UI\FileUploader\PendingFileCollection
	{
		return $this->pendingFileCollection;
	}

	/**
	 * Uploads ready to become stickers, in the order they came from the client, one entry per file.
	 * A preview frame is absent for a static sticker.
	 *
	 * @return array<int, array{fileId: int, previewFileId: int|null}>
	 */
	public function getItems(): array
	{
		$items = [];
		// every file the request names as a sticker of its own is known before a single frame is given
		// out, so the order of the request decides nothing
		$stickerFileIds = $this->collectStickerFileIds();
		$framesTaken = [];

		foreach ($this->uploads as $upload)
		{
			$fileId = $this->getFileIdByUuid($upload['uuid']);
			if ($fileId === null)
			{
				continue;
			}

			// a token named twice and two tokens of one stored file alike bring a single file, and a single
			// file is a single sticker: two rows over one file would leave one of them without an image
			// the moment the other one is deleted
			$item = $items[$fileId] ?? ['fileId' => $fileId, 'previewFileId' => null];

			if ($item['previewFileId'] === null)
			{
				$item['previewFileId'] = $this->takeFrameFileId($upload['previewUuid'], $stickerFileIds, $framesTaken);
			}

			$items[$fileId] = $item;
		}

		return array_values($items);
	}

	/**
	 * One stored file belongs to one sticker, as its own file or as the still frame of an animation, never
	 * as both and never to two of them. Shared, the file would leave the sticker that lost it without an
	 * image the moment the other one is deleted, and a sticker clients never receive holds its place in the
	 * pack without a way to be deleted through them.
	 *
	 * @param array<int, true> $stickerFileIds files the request named as stickers of their own
	 * @param array<int, true> $framesTaken frames already given to a sticker of this request
	 */
	private function takeFrameFileId(?string $previewUuid, array $stickerFileIds, array &$framesTaken): ?int
	{
		if ($previewUuid === null)
		{
			return null;
		}

		$previewFileId = $this->getFileIdByUuid($previewUuid);
		if (
			$previewFileId === null
			|| isset($stickerFileIds[$previewFileId])
			|| isset($framesTaken[$previewFileId])
		)
		{
			return null;
		}

		$framesTaken[$previewFileId] = true;

		return $previewFileId;
	}

	/**
	 * @return array<int, true>
	 */
	private function collectStickerFileIds(): array
	{
		$fileIds = [];

		foreach ($this->uploads as $upload)
		{
			$fileId = $this->getFileIdByUuid($upload['uuid']);
			if ($fileId !== null)
			{
				$fileIds[$fileId] = true;
			}
		}

		return $fileIds;
	}

	/**
	 * Uploads the request named as still frames that no sticker of it holds: the frame of a pair whose own
	 * token reached no upload, and a second frame named for a file that already took one. Nothing writes
	 * such a file and nothing removes it by the sticker it came with, so it would stand in the temporary
	 * storage until the sweep, belonging to no sticker at all.
	 *
	 * A frame the request also names as a sticker of its own, or gives to another sticker of the pack, is
	 * held by an item and stays out of the list: the items are what the pack is built of.
	 *
	 * @return int[]
	 */
	public function getUnclaimedFrameFileIds(): array
	{
		$claimed = [];

		foreach ($this->getItems() as $item)
		{
			$claimed[$item['fileId']] = true;

			if ($item['previewFileId'] !== null)
			{
				$claimed[$item['previewFileId']] = true;
			}
		}

		$unclaimed = [];

		foreach ($this->uploads as $upload)
		{
			if ($upload['previewUuid'] === null)
			{
				continue;
			}

			$fileId = $this->getFileIdByUuid($upload['previewUuid']);
			if ($fileId !== null && !isset($claimed[$fileId]))
			{
				$unclaimed[$fileId] = true;
			}
		}

		return array_keys($unclaimed);
	}

	/**
	 * Tokens of the request that reached no upload: expired, spent or issued to another uploader. The file
	 * behind such a token is out of reach, and the client learns about it by the very token it sent.
	 *
	 * @return string[]
	 */
	public function getUnresolvedUuids(): array
	{
		$unresolved = [];

		foreach ($this->uploads as $upload)
		{
			if ($this->getFileIdByUuid($upload['uuid']) === null)
			{
				$unresolved[] = $upload['uuid'];
			}
		}

		return array_values(array_unique($unresolved));
	}

	/**
	 * Tells a request that named no file at all from a request whose files did not reach the pack: the
	 * first one asks for nothing, the second one hears about every file it named.
	 */
	public function isEmpty(): bool
	{
		return empty($this->uploads);
	}

	public function getFileMap(): array
	{
		if (isset($this->fileMap))
		{
			return $this->fileMap;
		}

		$result = [];
		foreach ($this->uploads as $upload)
		{
			$file = $this->getPendingFiles()->get($upload['uuid']);
			$fileId = $file?->getFileId();

			if ($fileId !== null)
			{
				$result[$fileId] = $file->getGuid();
			}
		}

		$this->fileMap = $result;

		return $this->fileMap;
	}

	public function makePersistent(array $stickers): void
	{
		// the uploads are taken by file id twice per sticker, so they are laid out by that id beforehand
		$pendingFiles = $this->getPendingFilesByFileId();

		foreach ($stickers as $sticker)
		{
			($pendingFiles[(int)$sticker['FILE_ID']] ?? null)?->makePersistent();

			$previewFileId = (int)($sticker['PREVIEW_FILE_ID'] ?? 0);
			if ($previewFileId > 0)
			{
				($pendingFiles[$previewFileId] ?? null)?->makePersistent();
			}
		}
	}

	/**
	 * Drops the named uploads from the temporary storage, whatever part of a sticker each of them was
	 * about to be. An upload already made permanent is not touched.
	 *
	 * @param int[] $fileIds
	 */
	public function removeUploads(array $fileIds): void
	{
		$pendingFiles = $this->getPendingFilesByFileId();

		foreach ($fileIds as $fileId)
		{
			($pendingFiles[$fileId] ?? null)?->remove();
		}
	}

	/**
	 * Resolves the tokens of the request against the temporary storage again. The uploads were resolved
	 * when the request was read, and the files behind them are read long enough for another call of the
	 * same author to make some of them permanent or to drop some of them in the meantime: what is written
	 * or dropped after that has to go by the uploads that are still there. The names the files are refused
	 * by stay as they were resolved the first time - a file that has gone is still named to the client.
	 */
	public function reload(): void
	{
		$this->pendingFileCollection = (new Uploader(new StickerUploader()))->getPendingFiles($this->collectUuids());
	}

	/**
	 * Whether the stored file is still held by an upload of the request.
	 */
	public function hasUpload(int $fileId): bool
	{
		return $this->getPendingFiles()->getByFileId($fileId) !== null;
	}

	/**
	 * @return array<int, PendingFile>
	 */
	private function getPendingFilesByFileId(): array
	{
		$byFileId = [];

		foreach ($this->getPendingFiles()->getAll() as $file)
		{
			$fileId = $file->getFileId();
			if ($fileId !== null)
			{
				$byFileId[$fileId] = $file;
			}
		}

		return $byFileId;
	}

	protected function getFileIdByUuid(string $uuid): ?int
	{
		return $this->getPendingFiles()->get($uuid)?->getFileId();
	}

	private function readInput(array $uuids, array $items): array
	{
		// files come in one form or the other: a request that used both named them in no form the
		// server takes, and nothing of it is read
		if (!empty($uuids) && !empty($items))
		{
			return [];
		}

		$uploads = empty($items) ? $this->readUuids($uuids) : $this->readItems($items);

		return $this->dropRepeatedUploads($uploads);
	}

	/**
	 * An upload named over and over is one upload: it resolves to one file, becomes one sticker and is
	 * refused by one name, so the repetitions go where the request is read and the size of the request is
	 * the count of the uploads it actually asks for. What tells one upload from another is the whole pair
	 * it names rather than the file alone: the same file with a frame of its own and without one are two
	 * different things to ask of the pack.
	 *
	 * @param array<int, array{uuid: string, previewUuid: string|null}> $uploads
	 * @return array<int, array{uuid: string, previewUuid: string|null}>
	 */
	private function dropRepeatedUploads(array $uploads): array
	{
		$byPair = [];

		foreach ($uploads as $upload)
		{
			$byPair[$upload['uuid'] . "\0" . $upload['previewUuid']] ??= $upload;
		}

		return array_values($byPair);
	}

	private function readUuids(array $uuids): array
	{
		$uploads = [];

		foreach ($uuids as $uuid)
		{
			if (is_string($uuid) && $uuid !== '')
			{
				$uploads[] = ['uuid' => $uuid, 'previewUuid' => null];
			}
		}

		return $uploads;
	}

	private function readItems(array $items): array
	{
		$uploads = [];

		foreach ($items as $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			$uuid = $item['uuid'] ?? null;
			if (!is_string($uuid) || $uuid === '')
			{
				continue;
			}

			$previewUuid = $item['previewUuid'] ?? null;

			$uploads[] = [
				'uuid' => $uuid,
				'previewUuid' => (is_string($previewUuid) && $previewUuid !== '') ? $previewUuid : null,
			];
		}

		return $uploads;
	}

	private function collectUuids(): array
	{
		$uuids = [];

		foreach ($this->uploads as $upload)
		{
			$uuids[] = $upload['uuid'];

			if ($upload['previewUuid'] !== null)
			{
				$uuids[] = $upload['previewUuid'];
			}
		}

		return array_values(array_unique($uuids));
	}
}
