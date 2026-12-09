<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\Block;
use Bitrix\Landing\Landing;
use Bitrix\Landing\Manager;
use Bitrix\Landing\Markup\Delivery\FileLinkSigner;
use Bitrix\Landing\Markup\FileStore;
use Bitrix\Landing\Markup\Intake;
use Bitrix\Landing\Markup\Manifest;
use Bitrix\Landing\Markup\MarkupPage;
use Bitrix\Landing\Markup\Package;
use Bitrix\Landing\Markup\RetouchSeries;
use Bitrix\Landing\Markup\Validator;
use Bitrix\Landing\Rights;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Error;
use Bitrix\Main\FileTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\VisualEditor\Public\Adapter\EditorAdapterInterface;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilities;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilitiesInterface;
use Bitrix\VisualEditor\Public\Adapter\EditorUploadInterface;
use Bitrix\VisualEditor\Public\Adapter\UploadedImage;

Loc::loadMessages(__FILE__);

/**
 * The landing.markup adapter of the visualeditor (ADR 3): the entry of a custom markup page for the
 * Retouch editor. The context names the page, `['landingId' => int]`; every call resolves it anew - a
 * custom page the user may edit, with a stored version - and answers access-denied otherwise, with no
 * data and no write (AC-004). The list is the entry alone; the read gives the editor view of the entry
 * (AC-002); the save brings the edited view back to the contract entry, applies the package by the
 * intake as one step of the landing history (AC-003) - successive saves of the user with short pauses
 * extend one step (RetouchSeries) - and marks the page changed for the publication of
 * the site. The links of a view name the user it is given to: they serve the files only while that
 * user may edit the page (FileAccess). A picture chosen in the editor is uploaded as a file of the
 * package outside of the version (EditorUploadStore): its link names its holder, the save maps the link
 * back to its package path and the intake takes the very file of the upload into the version; a link of
 * the files left in the entry after that refuses the save - the entry never stores a signed link.
 * The base version is not checked here: the service of the editor compares it with a fresh read before
 * the call (getCapabilities) and applies the operations of the editor to that read. The editor takes the
 * version of the page from the whole text it holds
 * (AC-005): the links of the view are issued for the fixed term of the carrier block (EditorLinkTerm),
 * and the text a save brings is kept as it is beside the version it made (EditorViewSnapshot) - the read
 * of that version by the same user gives it back, any other version or user is rendered afresh.
 * A save succeeds only with its text kept for the version it made: a text that cannot be kept refuses
 * the save before the package is applied.
 *
 * The class implements an interface of the visualeditor, so it is loaded only when the module is
 * available (AdapterRegistration).
 */
final class MarkupEditorAdapter implements
	EditorAdapterInterface,
	EditorCapabilitiesInterface,
	EditorUploadInterface
{
	public const ID = 'landing.markup';

	public const ERROR_ACCESS_DENIED = 'access-denied';
	public const ERROR_WRITE_REJECTED = 'write-rejected';
	public const ERROR_READ_ERROR = 'read-error';
	// the code of the editor for a version other than the one it holds: it reads the page anew
	public const ERROR_STALE_VERSION = 'stale-version';

	// the default maximum of the retouch editor itself
	private const MAX_OPS = 500;
	private const UPLOAD_ALIASES_SESSION = 'landing.markup.retouch-upload-aliases';
	private const MAX_UPLOAD_ALIASES = 100;
	private const UPLOAD_EXTENSIONS = [
		IMAGETYPE_PNG => 'png',
		IMAGETYPE_JPEG => 'jpg',
		IMAGETYPE_WEBP => 'webp',
		IMAGETYPE_GIF => 'gif',
	];

	private EntryView $entryView;
	private EditorPackageBuilder $packageBuilder;
	private Intake $intake;
	private FileLinkSigner $signer;
	private EditorViewSnapshot $snapshots;
	private EditorUploadStore $uploads;
	private UploadImageProcessor $imageProcessor;

	/** @var \Closure(int): bool */
	private \Closure $canEdit;

	/** @var \Closure(): int */
	private \Closure $currentUserId;

	/** @var \Closure(): int|null */
	private ?\Closure $now;

	/**
	 * @param callable(int): bool|null $canEdit The edit right of a page; the rights of the module by default.
	 * @param FileLinkSigner|null $signer The count of the term of the links; the view signs the links with its own.
	 * @param EditorViewSnapshot|null $snapshots The store of the saved views of the entry.
	 * @param callable(): int|null $currentUserId The user the edit right is checked for; the context user of
	 *  the rights by default.
	 * @param EditorUploadStore|null $uploads The store of the pictures uploaded in the editor.
	 * @param callable(): int|null $now The clock of the retouch series in unix seconds; time() by default.
	 * @param UploadImageProcessor|null $imageProcessor The processing of an uploaded picture before it is stored.
	 */
	public function __construct(
		?EntryView $entryView = null,
		?EditorPackageBuilder $packageBuilder = null,
		?Intake $intake = null,
		?callable $canEdit = null,
		?FileLinkSigner $signer = null,
		?EditorViewSnapshot $snapshots = null,
		?callable $currentUserId = null,
		?EditorUploadStore $uploads = null,
		?callable $now = null,
		?UploadImageProcessor $imageProcessor = null,
	)
	{
		$this->snapshots = $snapshots ?? new EditorViewSnapshot();
		$this->entryView = $entryView ?? new EntryView();
		$this->packageBuilder = $packageBuilder ?? new EditorPackageBuilder();
		$this->uploads = $uploads ?? new EditorUploadStore();
		$this->imageProcessor = $imageProcessor ?? new UploadImageProcessor();
		$this->intake = $intake ?? new Intake();
		$this->signer = $signer ?? new FileLinkSigner();
		$this->canEdit = $canEdit
			? \Closure::fromCallable($canEdit)
			: static fn(int $landingId): bool => Rights::hasAccessForLanding($landingId, Rights::ACCESS_TYPES['edit']);
		$this->currentUserId = $currentUserId
			? \Closure::fromCallable($currentUserId)
			: static fn(): int => Rights::getContextUserId();
		$this->now = $now ? \Closure::fromCallable($now) : null;
	}

	/**
	 * The service of the editor checks the base version against a fresh read: the adapter does not.
	 */
	public function getCapabilities(array $context): EditorCapabilities
	{
		return new EditorCapabilities(verifyBaseVersion: true, maxOps: self::MAX_OPS);
	}

	/**
	 * The paths the editor may read: the entry of the stored version.
	 */
	public function list(array $context): Result
	{
		$target = $this->resolveTarget($context);
		if ($target === null)
		{
			return $this->accessDenied();
		}

		return (new Result())->setData(['paths' => [$target['entryPath']], 'truncated' => false]);
	}

	/**
	 * The editor view of the entry: the text the user saved in the editor for the stored version, or the
	 * view of the version rendered afresh for the user; null content for any other path of the package.
	 */
	public function read(array $context, string $path): Result
	{
		$target = $this->resolveTarget($context);
		if ($target === null)
		{
			return $this->accessDenied();
		}
		if ($path !== $target['entryPath'])
		{
			return (new Result())->setData(['content' => null]);
		}

		$block = $target['block'];
		$userId = $target['userId'];
		$content = $this->snapshots->read($block->getId(), $target['manifestJson'], $userId)['content']
			?? $this->entryView->render(
				$target['manifest'],
				$block->getId(),
				$this->getLinkExpiresAt($block),
				$userId,
			);
		if ($content === null)
		{
			return (new Result())->addError(new Error(
				(string)Loc::getMessage('LANDING_MARKUP_EDITOR_READ_ERROR'),
				self::ERROR_READ_ERROR,
			));
		}

		return (new Result())->setData(['content' => $content]);
	}

	/**
	 * The edited view of the entry applied as the next version of the page; the text is then kept as the
	 * view of that version. The change set comes from the service of the editor: 'path' and 'content', the
	 * text it made by applying the operations to a fresh read; its 'baseVersion' is not read here, the
	 * service has compared it already (ADR 6, getCapabilities). The links of the edited view are the ones
	 * of the view the editor read - the kept one, when the stored version has it - and the ones of the live
	 * uploads of the holder: they come back as the package paths of the uploads, and the uploads the entry
	 * refers to enter the version with their own files. The pictures the change set names have to be such
	 * uploads or files of the version, and no link of the files may be left in the entry: otherwise the
	 * picture is out of date and the save is refused. A successful save releases the uploads of the holder
	 * it found before applying the package, the ones the version did not take are deleted at once; a refused
	 * one leaves them live for the next attempt.
	 *
	 * The text is kept before the package is applied and bound to the version after: a text over the
	 * limit of the view or one that is not stored refuses the save with nothing written, a refused package
	 * drops it. A version applied whose view is not bound is answered as a version other than the one
	 * the editor holds: the editor reads the page anew instead of taking the next save for a stale one.
	 */
	public function save(array $context, array $changeSet): Result
	{
		$target = $this->resolveTarget($context);
		if ($target === null)
		{
			return $this->accessDenied();
		}
		$path = $changeSet['path'] ?? null;
		if ($path !== $target['entryPath'])
		{
			return $this->writeRejected((string)Loc::getMessage('LANDING_MARKUP_EDITOR_FOREIGN_PATH'));
		}
		$content = $changeSet['content'] ?? null;
		if (!is_string($content))
		{
			return $this->writeRejected((string)Loc::getMessage('LANDING_MARKUP_EDITOR_SAVE_READ_FAILED'));
		}
		if (strlen($content) > EditorViewSnapshot::LIMIT)
		{
			return $this->writeRejected((string)Loc::getMessage(
				'LANDING_MARKUP_EDITOR_VIEW_TOO_LARGE',
				['#SIZE#' => \CFile::FormatSize(EditorViewSnapshot::LIMIT)],
			));
		}

		$manifest = $target['manifest'];
		$block = $target['block'];
		$blockId = $block->getId();
		$userId = $target['userId'];
		$expiresAt = $this->getViewExpiresAt($target);
		$uploads = $this->uploads->findLive($blockId, $userId);
		$uploadUrls = $this->collectUploadUrls($uploads, $blockId, $expiresAt, $userId);
		$entry = $this->entryView->restore(
			$content,
			$manifest,
			$blockId,
			$expiresAt,
			$userId,
			array_combine($uploadUrls, array_column($uploads, 'path')),
		);

		if (
			!$this->isChangeSetAssetsKnown($changeSet, $target, $uploads, $uploadUrls, $expiresAt)
			|| EntryView::containsIssuedLink($entry)
		)
		{
			return $this->writeRejected((string)Loc::getMessage('LANDING_MARKUP_EDITOR_IMAGE_EXPIRED'));
		}

		$package = $this->packageBuilder->build($manifest, $entry, $uploads);
		if ($package === null)
		{
			return $this->writeRejected((string)Loc::getMessage('LANDING_MARKUP_EDITOR_SAVE_READ_FAILED'));
		}

		// the view is kept as sent, before the package: the next read gives the editor the bytes it holds
		$viewFileId = $this->snapshots->keep($blockId, $expiresAt, $content, $userId);
		if ($viewFileId === null)
		{
			return $this->writeRejected((string)Loc::getMessage('LANDING_MARKUP_EDITOR_VIEW_NOT_KEPT'));
		}

		$storedFiles = $this->collectStoredFiles($package, $uploads);
		// the history writes a step under the session user (History::push), the series compares its author
		// with the same one: the context user of the rights may be another
		$applied = $this->intake->apply(
			$package,
			$block,
			$target['landingId'],
			[],
			$storedFiles,
			new RetouchSeries(Manager::getUserId(), $this->now),
		);
		if (!$applied->isSuccess())
		{
			$this->snapshots->discard($blockId, $viewFileId);

			return $this->writeRejected($this->toReason($this->firstErrorMessage($applied)));
		}
		// the publication of the site skips the pages that are not marked changed
		$target['landing']->touch();

		$newManifest = $applied->getData()['manifest'] ?? null;
		$isBound = false;
		if ($newManifest instanceof Manifest)
		{
			$isBound = $this->snapshots->bind($blockId, $viewFileId, $newManifest->toJson(), $expiresAt, $userId);
		}
		// only the uploads found before the apply: a second tab may have added or be taking others by now
		$this->uploads->releaseSaved($blockId, $uploads);
		if (!$isBound)
		{
			$this->snapshots->discard($blockId, $viewFileId);

			return (new Result())->addError(new Error(
				(string)Loc::getMessage('LANDING_MARKUP_EDITOR_VIEW_NOT_BOUND'),
				self::ERROR_STALE_VERSION,
			));
		}

		return new Result();
	}

	/**
	 * A picture chosen in the editor as a file of the package outside of the version: the signed link of the
	 * view for the holder and the package path the save maps the link back to. Bytes of a picture of the
	 * version or of a live upload of the holder - the stored ones or the ones they were made of - give that file
	 * again; a refusal writes and binds nothing. Other bytes are processed before the limits
	 * (UploadImageProcessor): processed bytes of such a file give it again before the limits, the limit of a file
	 * and the ones of the package apply to the bytes stored, a picture over its pixels is refused before decoding.
	 * A source within the limit of a file whose result is over it is stored as it is.
	 * @return Result Data: ['ok' => true, 'src' => string, 'path' => string].
	 */
	public function upload(array $context, string $page, UploadedImage $file): Result
	{
		$target = $this->resolveTarget($context);
		if ($target === null)
		{
			return $this->accessDenied();
		}
		if ($page !== $target['entryPath'])
		{
			return $this->writeRejected((string)Loc::getMessage('LANDING_MARKUP_EDITOR_FOREIGN_PATH'));
		}
		$bytes = $file->bytes;
		$extension = $this->detectUploadExtension($bytes);
		if ($extension === null)
		{
			return $this->writeRejected((string)Loc::getMessage('LANDING_MARKUP_EDITOR_UPLOAD_NOT_IMAGE'));
		}
		$manifest = $target['manifest'];
		$blockId = $target['block']->getId();
		$userId = $target['userId'];
		$expiresAt = $this->getViewExpiresAt($target);
		$sourceHash = FileStore::hash($bytes);
		$known = $this->findAssetByHash($manifest, $sourceHash);
		$uploads = $known === null ? $this->uploads->findLive($blockId, $userId) : [];
		$known ??= $this->findUploadByHash($uploads, $sourceHash);
		$known ??= $this->findAssetBySourceHash($manifest, $sourceHash);
		$aliasKey = $blockId . ':' . $userId . ':' . $sourceHash;
		if ($known === null)
		{
			$known = $this->findUploadAlias($aliasKey, $manifest, $uploads);
		}
		if ($known !== null)
		{
			// known bytes give their file again: they are not processed, the limits are not checked and nothing
			// is stored a second time
			return $this->giveUpload($blockId, (int)$known['fileId'], (string)$known['path'], $expiresAt, $userId);
		}

		$processed = $this->imageProcessor->process($bytes, Validator::LIMIT_FILE_SIZE);
		foreach ($processed->getErrors() as $error)
		{
			if ($error->getCode() === UploadImageProcessor::ERROR_TOO_MANY_PIXELS)
			{
				$megapixels = (int)($error->getCustomData()['megapixels'] ?? 0);
				$separator = Context::getCurrent()?->getCulture()?->getNumberThousandsSeparator();
				return $this->writeRejected((string)Loc::getMessage(
					'LANDING_MARKUP_EDITOR_UPLOAD_TOO_MANY_PIXELS',
					['#MEGAPIXELS#' => number_format($megapixels, 0, '', (string)$separator)],
				));
			}
		}
		$stored = $processed->getData()['bytes'] ?? null;
		$stored = is_string($stored) && $stored !== '' ? $stored : $bytes;

		$hash = FileStore::hash($stored);
		if ($hash !== $sourceHash)
		{
			// the processing may give the bytes of a file the page or the holder has already: it is given again
			// before the limits, as it passed them and takes nothing more of the package
			$known = $this->findAssetByHash($manifest, $hash) ?? $this->findUploadByHash($uploads, $hash);
			if ($known !== null)
			{
				$this->rememberUploadAlias($aliasKey, (int)$known['fileId']);

				return $this->giveUpload($blockId, (int)$known['fileId'], (string)$known['path'], $expiresAt, $userId);
			}
		}

		$size = strlen($stored);
		if ($size > Validator::LIMIT_FILE_SIZE)
		{
			return $this->writeRejected((string)Loc::getMessage(
				'LANDING_MARKUP_EDITOR_UPLOAD_TOO_BIG',
				['#SIZE#' => \CFile::FormatSize(Validator::LIMIT_FILE_SIZE)],
			));
		}

		$availableBytes = $this->getAvailablePackageBytes($manifest, $uploads);
		if ($availableBytes !== null && $size > $availableBytes && strlen($bytes) <= $availableBytes)
		{
			$stored = $bytes;
			$size = strlen($bytes);
		}
		if ($availableBytes === null || $size > $availableBytes)
		{
			return $this->writeRejected((string)Loc::getMessage(
				'LANDING_MARKUP_EDITOR_UPLOAD_PACKAGE_LIMIT',
				['#SIZE#' => \CFile::FormatSize(Validator::LIMIT_PACKAGE_SIZE)],
			));
		}

		$path = $this->generateUploadPath($extension, $manifest, $uploads);
		$saved = $this->uploads->save($blockId, $userId, $path, $stored, $sourceHash);
		$fileId = (int)($saved->getData()['upload']['fileId'] ?? 0);
		if (!$saved->isSuccess() || $fileId <= 0)
		{
			return $this->writeRejected($this->describeStoreRefusal($saved));
		}

		return $this->giveUpload($blockId, $fileId, $path, $expiresAt, $userId);
	}

	/**
	 * An alias only points to a file the current page or holder can still use.
	 * @param list<array{fileId: int, path: string}> $uploads
	 * @return array{fileId: int, path: string}|null
	 */
	private function findUploadAlias(string $key, Manifest $manifest, array $uploads): ?array
	{
		$session = Application::getInstance()->getLocalSession(self::UPLOAD_ALIASES_SESSION);
		$fileId = $session[$key] ?? null;
		if ($fileId === null)
		{
			return null;
		}

		foreach ([$uploads, $manifest->getAssets()] as $files)
		{
			foreach ($files as $file)
			{
				if ((int)$file['fileId'] === $fileId)
				{
					return $file;
				}
			}
		}

		unset($session[$key]);

		return null;
	}

	private function rememberUploadAlias(string $key, int $fileId): void
	{
		$session = Application::getInstance()->getLocalSession(self::UPLOAD_ALIASES_SESSION);
		$aliases = $session->getData();
		unset($aliases[$key]);
		$aliases[$key] = $fileId;
		$session->setData(array_slice($aliases, -self::MAX_UPLOAD_ALIASES, preserve_keys: true));
	}

	/**
	 * Expiry of the links of a view of the block rendered afresh (EditorLinkTerm).
	 */
	private function getLinkExpiresAt(Block $block): int
	{
		return EditorLinkTerm::ofBlock($block, $this->signer)->getExpiresAt();
	}

	/**
	 * Expiry of the links of the view of the holder: the one of the view he saved for the stored version,
	 * or the term of the block for a view rendered afresh.
	 * @param array{block: Block, manifestJson: string, userId: int} $target
	 */
	private function getViewExpiresAt(array $target): int
	{
		$block = $target['block'];

		return $this->snapshots->getExpiresAt($block->getId(), $target['manifestJson'], $target['userId'])
			?? $this->getLinkExpiresAt($block);
	}

	/**
	 * The links of the view of the uploads, in the order of the uploads.
	 * @param list<array{fileId: int, path: string}> $uploads
	 * @return list<string>
	 */
	private function collectUploadUrls(array $uploads, int $blockId, int $expiresAt, int $userId): array
	{
		return array_map(
			fn(array $upload): string => $this->signer->getUrl($blockId, (int)$upload['fileId'], $expiresAt, $userId),
			$uploads,
		);
	}

	/**
	 * The pictures the change set names, when it names them: each one a live upload of the holder or a file
	 * of the version, by its path and its link of the view. The store is the source of truth, the change
	 * set only has to agree with it.
	 * @param list<array{fileId: int, path: string}> $uploads
	 * @param list<string> $uploadUrls
	 */
	private function isChangeSetAssetsKnown(
		array $changeSet,
		array $target,
		array $uploads,
		array $uploadUrls,
		int $expiresAt,
	): bool
	{
		if (!array_key_exists('assets', $changeSet))
		{
			return true;
		}
		$assets = $changeSet['assets'];
		if (!is_array($assets) || !array_is_list($assets))
		{
			return false;
		}

		$urlByPath = array_combine(array_column($uploads, 'path'), $uploadUrls);
		$blockId = $target['block']->getId();
		foreach ($target['manifest']->getAssets() as $asset)
		{
			$urlByPath[(string)$asset['path']] ??= $this->signer->getUrl(
				$blockId,
				(int)$asset['fileId'],
				$expiresAt,
				$target['userId'],
			);
		}
		foreach ($assets as $asset)
		{
			$path = is_array($asset) ? ($asset['path'] ?? null) : null;
			$src = is_array($asset) ? ($asset['src'] ?? null) : null;
			if (!is_string($path) || !is_string($src) || !isset($urlByPath[$path]) || $urlByPath[$path] !== $src)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The files of the uploads the package took, by their paths: the intake puts them into the version
	 * as they are.
	 * @param list<array{fileId: int, path: string, hash: string}> $uploads
	 * @return array<string, array{fileId: int, hash: string}>
	 */
	private function collectStoredFiles(Package $package, array $uploads): array
	{
		$packagePaths = array_flip(array_column($package->getAssets(), 'path'));
		$storedFiles = [];
		foreach ($uploads as $upload)
		{
			if (isset($packagePaths[$upload['path']]))
			{
				$storedFiles[$upload['path']] = ['fileId' => $upload['fileId'], 'hash' => $upload['hash']];
			}
		}

		return $storedFiles;
	}

	/**
	 * The extension of the picture type told by the content; null for any content but a png, jpeg, webp or
	 * gif picture.
	 */
	private function detectUploadExtension(string $bytes): ?string
	{
		$info = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
		if (!is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1)
		{
			return null;
		}

		return self::UPLOAD_EXTENSIONS[$info[2] ?? 0] ?? null;
	}

	/**
	 * A picture of the version with the bytes of the hash, of a type an upload is served as.
	 * @return array{fileId: int, path: string}|null
	 */
	private function findAssetByHash(Manifest $manifest, string $hash): ?array
	{
		foreach ($manifest->getAssets() as $asset)
		{
			if (
				$asset['hash'] === $hash
				&& in_array(Manifest::typeByPath((string)$asset['path']), EditorUploadStore::TYPES, true)
			)
			{
				return $asset;
			}
		}

		return null;
	}

	/**
	 * A picture of the version stored from the bytes of the hash by an upload that processed them: the
	 * description of its file keeps the hash of the source. Belonging to the version is enough, the block
	 * and the holder of the description are not checked - as for a picture of the version by its own hash.
	 * @return array{fileId: int, path: string}|null
	 */
	private function findAssetBySourceHash(Manifest $manifest, string $sourceHash): ?array
	{
		$pictures = [];
		foreach ($manifest->getAssets() as $asset)
		{
			$fileId = (int)$asset['fileId'];
			if (
				$fileId > 0
				&& in_array(Manifest::typeByPath((string)$asset['path']), EditorUploadStore::TYPES, true)
			)
			{
				$pictures[$fileId] ??= $asset;
			}
		}
		if (!$pictures)
		{
			return null;
		}

		foreach ($this->uploads->findSourceHashes(array_keys($pictures)) as $fileId => $hash)
		{
			if ($hash === $sourceHash && isset($pictures[$fileId]))
			{
				return $pictures[$fileId];
			}
		}

		return null;
	}

	/**
	 * A live upload of the holder with the bytes of the hash, stored as they are or made of them.
	 * @param list<array{fileId: int, path: string, hash: string, sourceHash: string}> $uploads
	 * @return array{fileId: int, path: string, hash: string, sourceHash: string}|null
	 */
	private function findUploadByHash(array $uploads, string $hash): ?array
	{
		foreach ($uploads as $upload)
		{
			if ($upload['hash'] === $hash || $upload['sourceHash'] === $hash)
			{
				return $upload;
			}
		}

		return null;
	}

	/**
	 * Whether the version, the live uploads of the holder outside of it and the new file of the size stay
	 * within the limits of the package the validator of the intake applies.
	 * Null means there is no slot for another file.
	 * @param list<array{fileId: int, size: int}> $uploads
	 */
	private function getAvailablePackageBytes(Manifest $manifest, array $uploads): ?int
	{
		$entryFileId = $manifest->getEntryFileId();
		$versionFileIds = array_merge(
			$entryFileId > 0 ? [$entryFileId] : [],
			array_map(static fn(array $asset): int => (int)$asset['fileId'], $manifest->getAssets()),
		);
		$sizeByFileId = $this->readFileSizes($versionFileIds);
		$count = count($versionFileIds) + 1;
		$total = 0;
		foreach ($versionFileIds as $fileId)
		{
			$total += $sizeByFileId[$fileId] ?? 0;
		}
		foreach ($uploads as $upload)
		{
			if (!$manifest->containsFileId((int)$upload['fileId']))
			{
				$count++;
				$total += (int)$upload['size'];
			}
		}

		return $count <= Validator::LIMIT_FILES_COUNT
			? Validator::LIMIT_PACKAGE_SIZE - $total
			: null;
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, int> The size of every stored file by its id.
	 */
	private function readFileSizes(array $fileIds): array
	{
		$fileIds = array_values(array_unique(array_filter($fileIds, static fn(int $fileId): bool => $fileId > 0)));
		if (!$fileIds)
		{
			return [];
		}

		$sizes = [];
		$rows = FileTable::getList([
			'select' => ['ID', 'FILE_SIZE'],
			'filter' => ['@ID' => $fileIds],
		]);
		while ($row = $rows->fetch())
		{
			$sizes[(int)$row['ID']] = (int)$row['FILE_SIZE'];
		}

		return $sizes;
	}

	/**
	 * A random path of the pictures of the editor, none of the version or of the uploads of the holder.
	 * The path is not told by the bytes: two holders of the same bytes get files of their own.
	 * @param list<array{path: string}> $uploads
	 */
	private function generateUploadPath(string $extension, Manifest $manifest, array $uploads): string
	{
		$takenPaths = array_flip(array_merge(
			[(string)($manifest->getEntry()['path'] ?? '')],
			array_column($manifest->getAssets(), 'path'),
			array_column($uploads, 'path'),
		));
		do
		{
			$name = Random::getStringByAlphabet(
				EditorUploadStore::PATH_NAME_LENGTH,
				Random::ALPHABET_NUM | Random::ALPHABET_ALPHALOWER,
			);
			$path = EditorUploadStore::PATH_PREFIX . $name . '.' . $extension;
		}
		while (isset($takenPaths[$path]));

		return $path;
	}

	private function giveUpload(int $blockId, int $fileId, string $path, int $expiresAt, int $userId): Result
	{
		return (new Result())->setData([
			'ok' => true,
			'src' => $this->signer->getUrl($blockId, $fileId, $expiresAt, $userId),
			'path' => $path,
		]);
	}

	/**
	 * The text of the disk quota as the storage gives it; any other refusal is a picture not stored.
	 */
	private function describeStoreRefusal(Result $saved): string
	{
		foreach ($saved->getErrors() as $error)
		{
			if ($error->getCode() === FileStore::ERROR_DISK_QUOTA)
			{
				return (string)$error->getMessage();
			}
		}

		return (string)Loc::getMessage('LANDING_MARKUP_EDITOR_UPLOAD_NOT_STORED');
	}

	/**
	 * The page of the context as the editor may work with it: a custom page the user - an authorized one -
	 * may edit, with a carrier block holding a stored version. Null when any of it does not hold.
	 * @return array{
	 *     userId: int,
	 *     landingId: int,
	 *     landing: Landing,
	 *     block: Block,
	 *     manifest: Manifest,
	 *     manifestJson: string,
	 *     entryPath: string,
	 * }|null
	 */
	private function resolveTarget(array $context): ?array
	{
		$landingId = $this->readLandingId($context);
		$userId = ($this->currentUserId)();
		if (
			$landingId <= 0
			|| $userId <= 0
			|| !MarkupPage::isMarkupLanding($landingId)
			|| !($this->canEdit)($landingId)
		)
		{
			return null;
		}

		[$landing, $block] = $this->findCarrier($landingId);
		$manifestJson = (string)$block?->getMarkupManifest();
		$manifest = $block ? Manifest::fromJson($manifestJson) : null;
		$entryPath = (string)($manifest?->getEntry()['path'] ?? '');
		// a manifest of the first version has no reverse map of links: its view could not be saved back
		if ($block === null || $manifest === null || $manifest->getVersion() < 2 || $entryPath === '')
		{
			return null;
		}

		return [
			'userId' => $userId,
			'landingId' => $landingId,
			'landing' => $landing,
			'block' => $block,
			'manifest' => $manifest,
			'manifestJson' => $manifestJson,
			'entryPath' => $entryPath,
		];
	}

	/**
	 * The id of the page: an integer, or the digits of a string the JSON of the request carries it as.
	 */
	private function readLandingId(array $context): int
	{
		$landingId = $context['landingId'] ?? 0;
		if (is_string($landingId) && preg_match('/^[0-9]+$/D', $landingId) === 1)
		{
			$landingId = (int)$landingId;
		}

		return is_int($landingId) ? $landingId : 0;
	}

	/**
	 * The page and its carrier block as the editor works with them: the draft blocks, the way the edit
	 * mode of the landing loads them. Nulls when the page does not exist or has no carrier block.
	 * @return array{0: Landing|null, 1: Block|null}
	 */
	private function findCarrier(int $landingId): array
	{
		$editModeBefore = Landing::getEditMode();
		Landing::setEditMode(true);
		try
		{
			$landing = Landing::createInstance($landingId);
			$block = $landing->exist() ? Intake::findCustomBlock($landing) : null;

			return $block ? [$landing, $block] : [null, null];
		}
		finally
		{
			Landing::setEditMode($editModeBefore);
		}
	}

	private function accessDenied(): Result
	{
		return (new Result())->addError(new Error(
			(string)Loc::getMessage('LANDING_MARKUP_EDITOR_ACCESS_DENIED'),
			self::ERROR_ACCESS_DENIED,
		));
	}

	/**
	 * The editor names the failed save itself and puts the reason after it: the refusal carries the
	 * reason alone.
	 */
	private function writeRejected(string $reason): Result
	{
		return (new Result())->addError(new Error($reason, self::ERROR_WRITE_REJECTED));
	}

	/**
	 * A message of the intake is a phrase of its own: as a reason after the words of the editor it starts
	 * with a lowercase letter. An abbreviation (HTML, CRM) keeps its case, and so does German, where
	 * nouns and a sentence after a colon start with a capital.
	 */
	private function toReason(string $message): string
	{
		$first = mb_substr($message, 0, 1);
		$lower = mb_strtolower($first);
		$second = mb_substr($message, 1, 1);
		if (
			Loc::getCurrentLang() === 'de'
			|| $lower === $first
			|| mb_strlen($lower) !== 1
			|| mb_strtolower($second) !== $second
		)
		{
			return $message;
		}

		return $lower . mb_substr($message, 1);
	}

	private function firstErrorMessage(Result $result): string
	{
		$errors = $result->getErrors();

		return isset($errors[0]) ? (string)$errors[0]->getMessage() : '';
	}
}
