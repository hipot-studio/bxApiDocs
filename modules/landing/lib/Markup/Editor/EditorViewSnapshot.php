<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\File;
use Bitrix\Landing\Markup\FileStore;
use Bitrix\Main;
use Bitrix\Main\Security\Random;

/**
 * The view of the entry as the editor last saved it, kept beside the version of the package it made
 * (ADR 3, AC-005).
 *
 * The editor derives the version of a page from the whole text it holds and refuses a save whose base
 * is not the version of a fresh read. The intake stores another representation of a saved view: the
 * links come back as references, a picture declared earlier may get its file, the entities and the
 * absolute links of the SDK are not kept. So the bytes the editor sent are kept as they are, bound to
 * the block, to the version of the package they made and to the user who saved them, and a read of that
 * version by that user gives them back; any other version - a change made by the chat, an undo - and any
 * other user are rendered afresh: the links of a view name the user it was issued to, and another
 * editor gets the links of his own. The snapshot is a file
 * of the block outside of the manifest: it is no package file (never served, exported or kept by the
 * history), it goes away with the block, and a new one replaces the previous one.
 *
 * A save keeps the view before the package is applied, as a pending one no read finds (keep), and binds
 * it to the version the intake made (bind) or drops it when the package is refused (discard): a save
 * that cannot keep its view is refused before anything is written. The limit is the one of a page of
 * the SDK, not the one of the entry: the view carries the signed links in place of the references and
 * the loaders of the forms, so a view of an entry within its limit is longer than the entry.
 */
final class EditorViewSnapshot
{
	// the page limit of the SDK of the editor (LIMITS.maxPageBytes of visualeditor ve.js): a page the
	// SDK lets edit is kept whatever the links of its view
	public const LIMIT = 8388608;

	private const MODULE_ID = 'landing';
	private const SAVE_DIR = 'landing_markup_editor';
	private const NAME_PREFIX = 'editor-view-';
	private const MARKER = 'landing.markup.editor-view';
	// the version key of a view kept before its version exists: never an md5 of a manifest
	private const PENDING_KEY = 'pending';

	/** @var \Closure(array, string): int */
	private \Closure $saveFile;

	/** @var \Closure(int, string): void */
	private \Closure $describeFile;

	/**
	 * @param callable(array, string): int|null $saveFile Storage of a file by its array and directory;
	 *  CFile by default.
	 * @param callable(int, string): void|null $describeFile Update of the description of a stored file;
	 *  CFile by default.
	 */
	public function __construct(?callable $saveFile = null, ?callable $describeFile = null)
	{
		$this->saveFile = $saveFile
			? \Closure::fromCallable($saveFile)
			: static fn(array $file, string $dir): int => (int)\CFile::saveFile($file, $dir);
		$this->describeFile = $describeFile
			? \Closure::fromCallable($describeFile)
			: static function (int $fileId, string $description): void {
				\CFile::updateDesc($fileId, $description);
			};
	}

	/**
	 * The view the user kept for the version of the block, with the expiry its links were issued with;
	 * null when the version has none of the user.
	 * @param string $manifestJson The manifest of the version as the block stores it.
	 * @return array{content: string, expiresAt: int}|null
	 */
	public function read(int $blockId, string $manifestJson, int $userId): ?array
	{
		$snapshot = $this->find($blockId, $manifestJson, $userId);
		if ($snapshot === null)
		{
			return null;
		}

		$content = $this->readContent($snapshot['fileId']);

		return $content === null ? null : ['content' => $content, 'expiresAt' => $snapshot['expiresAt']];
	}

	/**
	 * The expiry the links of the view the user kept for the version were issued with; null when the
	 * version has none of the user.
	 */
	public function getExpiresAt(int $blockId, string $manifestJson, int $userId): ?int
	{
		return $this->find($blockId, $manifestJson, $userId)['expiresAt'] ?? null;
	}

	/**
	 * Keeps the view as a pending one of the block: no read finds it until it is bound to its version.
	 * @param int $expiresAt The expiry the links of the view were issued with.
	 * @param int $userId The user the view was issued to.
	 * @return int|null The file of the view; null when it is not kept: empty, over the limit or not stored.
	 */
	public function keep(int $blockId, int $expiresAt, string $content, int $userId): ?int
	{
		if ($blockId <= 0 || $userId <= 0 || $content === '' || strlen($content) > self::LIMIT)
		{
			return null;
		}

		$fileId = (int)($this->saveFile)(
			[
				'name' => self::NAME_PREFIX . Random::getString(32) . '.' . FileStore::ENTRY_EXTENSION,
				'content' => $content,
				'description' => self::describe($blockId, self::PENDING_KEY, $expiresAt, $userId),
				'MODULE_ID' => self::MODULE_ID,
			],
			self::SAVE_DIR,
		);
		if ($fileId <= 0)
		{
			return null;
		}
		File::addToBlock($blockId, $fileId);

		return $fileId;
	}

	/**
	 * Makes the pending view the view of the version of the block in place of any previous one, of any
	 * user: a view of a replaced version is read by no one.
	 * @param int $fileId The file keep() gave.
	 * @param string $manifestJson The manifest of the version as the block stores it.
	 * @param int $expiresAt The expiry the links of the view were issued with.
	 * @param int $userId The user the view was issued to.
	 * @return bool False when the view is not bound: a read of the version would not find it.
	 */
	public function bind(int $blockId, int $fileId, string $manifestJson, int $expiresAt, int $userId): bool
	{
		try
		{
			($this->describeFile)(
				$fileId,
				self::describe($blockId, self::versionKey($manifestJson), $expiresAt, $userId),
			);
		}
		catch (Main\SystemException)
		{
			return false;
		}
		if (($this->find($blockId, $manifestJson, $userId)['fileId'] ?? 0) !== $fileId)
		{
			return false;
		}

		$previousIds = array_values(array_diff(array_column($this->findAll($blockId), 'fileId'), [$fileId]));
		if ($previousIds)
		{
			File::deleteFromBlock($blockId, $previousIds);
		}

		return true;
	}

	/**
	 * Drops a pending view: the package of its save is not applied.
	 */
	public function discard(int $blockId, int $fileId): void
	{
		if ($fileId > 0)
		{
			File::deleteFromBlock($blockId, [$fileId]);
		}
	}

	/**
	 * Drops every view kept for the block.
	 */
	public function remove(int $blockId): void
	{
		$fileIds = array_column($this->findAll($blockId), 'fileId');
		if ($fileIds)
		{
			File::deleteFromBlock($blockId, $fileIds);
		}
	}

	/**
	 * @return array{fileId: int, expiresAt: int}|null
	 */
	private function find(int $blockId, string $manifestJson, int $userId): ?array
	{
		if ($userId <= 0)
		{
			return null;
		}

		$versionKey = self::versionKey($manifestJson);
		foreach ($this->findAll($blockId) as $snapshot)
		{
			if ($snapshot['versionKey'] === $versionKey && $snapshot['userId'] === $userId)
			{
				return $snapshot;
			}
		}

		return null;
	}

	/**
	 * The views kept for the block, the latest first. A view is told by its description: the marker,
	 * the block it was kept for (a binding copied to another block is not its view), the version key,
	 * the expiry of its links and the user it was issued to; a view kept before the users were told
	 * apart belongs to no user.
	 * @return list<array{fileId: int, versionKey: string, expiresAt: int, userId: int}>
	 */
	private function findAll(int $blockId): array
	{
		$boundIds = array_values(array_filter(
			array_map('intval', File::getFilesFromBlock($blockId)),
			static fn(int $fileId): bool => $fileId > 0,
		));
		if (!$boundIds)
		{
			return [];
		}

		$prefix = self::MARKER . ':' . $blockId . ':';
		$found = [];
		$rows = Main\FileTable::getList([
			'select' => ['ID', 'DESCRIPTION'],
			'filter' => ['@ID' => $boundIds, '=MODULE_ID' => self::MODULE_ID],
			'order' => ['ID' => 'DESC'],
		]);
		while ($row = $rows->fetch())
		{
			$description = (string)($row['DESCRIPTION'] ?? '');
			if (!str_starts_with($description, $prefix))
			{
				continue;
			}
			$parts = explode(':', substr($description, strlen($prefix)));
			if (!in_array(count($parts), [2, 3], true) || $parts[0] === '')
			{
				continue;
			}
			$found[] = [
				'fileId' => (int)$row['ID'],
				'versionKey' => $parts[0],
				'expiresAt' => (int)$parts[1],
				'userId' => (int)($parts[2] ?? 0),
			];
		}

		return $found;
	}

	private function readContent(int $fileId): ?string
	{
		$fileArray = \CFile::makeFileArray($fileId);
		if (!is_array($fileArray) || empty($fileArray['tmp_name']))
		{
			return null;
		}

		$content = @file_get_contents($fileArray['tmp_name']);

		return $content === false ? null : $content;
	}

	private static function describe(int $blockId, string $versionKey, int $expiresAt, int $userId): string
	{
		return implode(':', [self::MARKER, $blockId, $versionKey, $expiresAt, $userId]);
	}

	private static function versionKey(string $manifestJson): string
	{
		return md5($manifestJson);
	}
}
