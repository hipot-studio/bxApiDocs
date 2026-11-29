<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\Markup\FileStore;
use Bitrix\Landing\Markup\Manifest;
use Bitrix\Landing\Markup\Package;
use Bitrix\Landing\Markup\PackageExporter;
use Bitrix\Landing\Markup\Reference\ReferenceMatcher;

/**
 * Builds the package the intake applies as the next version after an edit of the entry in the
 * editor (ADR 3, AC-003): the version is exported from its manifest, the entry is replaced by the
 * edited one, the text files travel by the content of the export, the binaries by their stored
 * bytes, the image declarations, the form declarations with their bindings and the meta come as
 * they are - the way the chat rebuilds a package. A file no text of the package refers to any
 * more is left out, so the validator of the intake never meets an unreferenced file; the references
 * are counted by the texts before any binary is read, so a file left out is never read. The
 * declarations of the images stay: a token without a file is not an asset of the package. The uploads of
 * the editor follow the files of the version by the same rule: an upload the texts refer to is read and
 * checked against its hash, an upload under a path of the version is not a file of the package.
 */
final class EditorPackageBuilder
{
	private const KIND_TEXT = 'text';

	private PackageExporter $exporter;
	private ReferenceMatcher $matcher;

	/** @var \Closure(int): ?string */
	private \Closure $readContent;

	/**
	 * @param callable(int): ?string|null $readContent Reader of a stored binary file by id.
	 */
	public function __construct(
		?PackageExporter $exporter = null,
		?ReferenceMatcher $matcher = null,
		?callable $readContent = null,
	)
	{
		$this->exporter = $exporter ?? new PackageExporter();
		$this->matcher = $matcher ?? new ReferenceMatcher();
		$this->readContent = $readContent
			? \Closure::fromCallable($readContent)
			: static fn(int $fileId): ?string => FileStore::readContent($fileId);
	}

	/**
	 * @param list<array{fileId: int, path: string, hash: string}> $uploads Uploads of the editor not in the version.
	 * @return Package|null Null when the version or a referenced upload cannot be read back from the storage.
	 */
	public function build(Manifest $manifest, string $entryContent, array $uploads = []): ?Package
	{
		$export = $this->exporter->export($manifest);
		if ($export === null)
		{
			return null;
		}

		$package = new Package();
		$entryPath = (string)($export['entry']['path'] ?? '');
		$package->setEntry($entryPath, $entryContent);

		$files = (array)$export['files'];
		$texts = [$entryPath => $entryContent];
		foreach ($files as $file)
		{
			if ($this->isText($file))
			{
				$texts[(string)$file['path']] = (string)$file['content'];
			}
		}
		foreach ($files as $file)
		{
			$path = (string)$file['path'];
			if (!$this->isReferenced($path, $texts))
			{
				continue;
			}
			$content = $this->readFileContent($file);
			if ($content === null)
			{
				return null;
			}
			$package->addAsset($path, $content);
		}
		if (!$this->addUploads($package, $uploads, $texts, $this->collectVersionPaths($entryPath, $files)))
		{
			return null;
		}
		foreach ((array)$export['images'] as $image)
		{
			$package->addImage($image);
		}
		foreach ((array)$export['forms'] as $form)
		{
			$this->restoreForm($package, $manifest, $form);
		}
		$package->setMeta((array)$export['meta']);

		return $package;
	}

	/**
	 * A text file of the version is exported with its content; a binary one is read from the storage
	 * and checked against the hash of the manifest, as the chat does with a referenced file.
	 */
	private function readFileContent(array $file): ?string
	{
		if ($this->isText($file))
		{
			return (string)$file['content'];
		}

		$content = ($this->readContent)((int)($file['fileId'] ?? 0));
		$hash = (string)($file['hash'] ?? '');
		if ($content === null || ($hash !== '' && FileStore::hash($content) !== $hash))
		{
			return null;
		}

		return $content;
	}

	/**
	 * @param list<array{fileId: int, path: string, hash: string}> $uploads
	 * @param array<string, string> $texts Content by path of the entry and the text files.
	 * @param array<string, true> $takenPaths Paths of the version.
	 * @return bool False when a referenced upload cannot be read or its bytes are not of its hash.
	 */
	private function addUploads(Package $package, array $uploads, array $texts, array $takenPaths): bool
	{
		foreach ($uploads as $upload)
		{
			$path = (string)($upload['path'] ?? '');
			if ($path === '' || isset($takenPaths[$path]) || !$this->isReferenced($path, $texts))
			{
				continue;
			}
			$content = ($this->readContent)((int)($upload['fileId'] ?? 0));
			if ($content === null || FileStore::hash($content) !== (string)($upload['hash'] ?? ''))
			{
				return false;
			}
			$package->addAsset($path, $content);
			$takenPaths[$path] = true;
		}

		return true;
	}

	/**
	 * @return array<string, true>
	 */
	private function collectVersionPaths(string $entryPath, array $files): array
	{
		$paths = [$entryPath => true];
		foreach ($files as $file)
		{
			$paths[(string)$file['path']] = true;
		}

		return $paths;
	}

	/**
	 * The export lists a form with the id of the bound CRM form; the design of the binding is the one
	 * the manifest stores, so the version keeps the binding as it was.
	 */
	private function restoreForm(Package $package, Manifest $manifest, array $form): void
	{
		$package->addForm($form);

		$token = $form['token'] ?? null;
		$formId = (int)($form['formId'] ?? 0);
		if (is_string($token) && $formId > 0)
		{
			$package->bindForm($token, $formId, (array)($manifest->getFormBinding($token)['design'] ?? []));
		}
	}

	private function isText(array $file): bool
	{
		return ($file['kind'] ?? '') === self::KIND_TEXT && isset($file['content']);
	}

	/**
	 * The rule of the validator: a file is referenced when any text of the version but the file
	 * itself names its path. Every text of the version counts, a text left out as well.
	 * @param array<string, string> $texts Content by path of the entry and the text files.
	 */
	private function isReferenced(string $path, array $texts): bool
	{
		unset($texts[$path]);

		return $this->matcher->isPathReferenced($path, $texts);
	}
}
