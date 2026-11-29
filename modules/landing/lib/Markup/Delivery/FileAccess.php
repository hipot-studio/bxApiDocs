<?php

namespace Bitrix\Landing\Markup\Delivery;

use Bitrix\Landing\Internals\BlockTable;
use Bitrix\Landing\Internals\LandingTable;
use Bitrix\Landing\Markup\Editor\EditorUploadStore;
use Bitrix\Landing\Markup\FileStore;
use Bitrix\Landing\Markup\Manifest;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Access decision for a file of a markup package requested by a signed link (API-12).
 *
 * The link must be signed for the block and the file, the file must belong to the current
 * manifest of the block and be stored by the package storage. A published link (no expiry)
 * serves only a public block which is not deleted, of an active page of an active site;
 * a draft link serves a block while its window lasts. A link of the editor view names its holder:
 * it serves only while the holder is an active user with the edit right of the page
 * (LinkHolderAccess), and is refused as a forged one otherwise. A file outside of the manifest is served
 * only as a live upload of the editor (EditorUploadStore) by a link with a term and its holder: a picture
 * uploaded and not saved yet is reached by no one else.
 * No session is involved: the frame of a custom block sends no portal cookies.
 */
class FileAccess
{
	public const ERROR_BAD_SIGNATURE = 'MARKUP_FILE_BAD_SIGNATURE';
	public const ERROR_NOT_FOUND = 'MARKUP_FILE_NOT_FOUND';
	public const ERROR_NOT_PUBLISHED = 'MARKUP_FILE_NOT_PUBLISHED';
	public const ERROR_HOLDER_DENIED = 'MARKUP_FILE_HOLDER_DENIED';

	private const TEXT_TYPES = ['text/css', 'text/javascript', 'application/javascript'];

	private FileLinkSigner $signer;

	/** @var \Closure(int, int): bool */
	private \Closure $canHolderEdit;

	/** @var \Closure(int, int, int): ?array */
	private \Closure $findEditorUpload;

	/**
	 * @param callable(int, int): bool|null $canHolderEdit Whether the user (first) may edit the landing
	 * (second) now; LinkHolderAccess by default.
	 * @param callable(int, int, int): ?array|null $findEditorUpload The live upload of the editor by the block,
	 * the file and its holder, array{fileId: int, path: string, hash: string}, or null: a live upload is a
	 * file of the package; EditorUploadStore by default.
	 */
	public function __construct(
		?FileLinkSigner $signer = null,
		?callable $canHolderEdit = null,
		?callable $findEditorUpload = null,
	)
	{
		$this->signer = $signer ?? new FileLinkSigner();
		$this->canHolderEdit = $canHolderEdit
			? \Closure::fromCallable($canHolderEdit)
			: static fn(int $userId, int $landingId): bool => (new LinkHolderAccess())->canEdit($userId, $landingId);
		$this->findEditorUpload = $findEditorUpload
			? \Closure::fromCallable($findEditorUpload)
			: static fn(int $blockId, int $fileId, int $userId): ?array
				=> (new EditorUploadStore())->findLiveByFile($blockId, $fileId, $userId);
	}

	/**
	 * @param int|null $expiresAt Null for a published link.
	 * @param int|null $userId The holder the link names; null for a link without one.
	 * @return Result Data: [
	 *     'manifest' => Manifest,
	 *     'file' => array{path: string, fileId: int, hash: string},
	 *     'type' => string,
	 *     'isText' => bool,
	 *     'isPublic' => bool,
	 * ]
	 */
	public function resolve(int $blockId, int $fileId, ?int $expiresAt, string $signature, ?int $userId = null): Result
	{
		$result = new Result();

		if (!$this->signer->verify($blockId, $fileId, $expiresAt, $signature, $userId))
		{
			return $result->addError(new Error('The link is not valid.', self::ERROR_BAD_SIGNATURE));
		}

		$block = BlockTable::getList([
			'select' => ['ID', 'LID', 'PUBLIC', 'DELETED', 'MARKUP_MANIFEST'],
			'filter' => ['=ID' => $blockId],
		])->fetch();
		if (!$block || $block['DELETED'] === 'Y')
		{
			return $result->addError(new Error('The file is not found.', self::ERROR_NOT_FOUND));
		}
		if ($userId !== null && !($this->canHolderEdit)($userId, (int)$block['LID']))
		{
			return $result->addError(new Error('The link is not valid.', self::ERROR_HOLDER_DENIED));
		}

		$manifest = Manifest::fromJson((string)$block['MARKUP_MANIFEST']);
		$file = $manifest ? $this->findAsset($manifest, $fileId) : null;
		if (!$file && $manifest && $expiresAt !== null && $userId !== null && $userId > 0)
		{
			return $this->resolveEditorUpload($manifest, $blockId, $fileId, $userId);
		}
		if (!$file || !FileStore::isPackageFile($fileId))
		{
			return $result->addError(new Error('The file is not found.', self::ERROR_NOT_FOUND));
		}

		$isPublic = $expiresAt === null;
		if ($isPublic && ($block['PUBLIC'] !== 'Y' || !$this->isLandingPublished((int)$block['LID'])))
		{
			return $result->addError(new Error('The file is not published.', self::ERROR_NOT_PUBLISHED));
		}

		$type = (string)($file['type'] ?? '');
		if ($type === '' || $type === Manifest::TYPE_UNKNOWN)
		{
			$type = FileStore::getContentType($fileId);
		}

		return $result->setData([
			'manifest' => $manifest,
			'file' => $file,
			'type' => $type,
			'isText' => in_array($type, self::TEXT_TYPES, true),
			'isPublic' => $isPublic,
		]);
	}

	/**
	 * The holder passed the check of his right before: his live upload of the block is served as a draft
	 * file of the package.
	 */
	private function resolveEditorUpload(Manifest $manifest, int $blockId, int $fileId, int $userId): Result
	{
		$result = new Result();

		$upload = ($this->findEditorUpload)($blockId, $fileId, $userId);
		$path = is_array($upload) ? (string)($upload['path'] ?? '') : '';
		$type = Manifest::typeByPath($path);
		if (
			!is_array($upload)
			|| (int)($upload['fileId'] ?? 0) !== $fileId
			// the editor uploads pictures only: an upload of any other path is never served from the portal origin
			|| !in_array($type, EditorUploadStore::TYPES, true)
		)
		{
			return $result->addError(new Error('The file is not found.', self::ERROR_NOT_FOUND));
		}

		return $result->setData([
			'manifest' => $manifest,
			'file' => [
				'path' => $path,
				'fileId' => $fileId,
				'hash' => (string)($upload['hash'] ?? ''),
			],
			'type' => $type,
			'isText' => false,
			'isPublic' => false,
		]);
	}

	/**
	 * Only the assets are served: the entry goes into the frame data.
	 */
	private function findAsset(Manifest $manifest, int $fileId): ?array
	{
		foreach ($manifest->getAssets() as $asset)
		{
			if ((int)$asset['fileId'] === $fileId)
			{
				return $asset;
			}
		}

		return null;
	}

	private function isLandingPublished(int $landingId): bool
	{
		if ($landingId <= 0)
		{
			return false;
		}

		// the query bypasses LandingTable::getList(): its scope filter by site type and its switchable
		// deleted filter depend on the request, the answer here must not
		$landing = LandingTable::query()
			->setSelect(['ID'])
			->where('ID', $landingId)
			->where('ACTIVE', 'Y')
			->where('DELETED', 'N')
			->where('SITE.ACTIVE', 'Y')
			->where('SITE.DELETED', 'N')
			->setLimit(1)
			->fetch()
		;

		return (bool)$landing;
	}
}
