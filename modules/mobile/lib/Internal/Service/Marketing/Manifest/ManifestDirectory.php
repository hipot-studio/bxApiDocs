<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

/**
 * The directories manifests are taken from, one per kind: the only place that names them. The outside code
 * puts the manifests there, relative to the module; a reader takes a document of its kind from its directory
 * alone. data/marketing/examples/ only shows how a manifest is written and is none of them.
 */
enum ManifestDirectory: string
{
	case Banners = 'data/marketing/manifests/banners/';
	case Onboarding = 'data/marketing/manifests/onboarding/';

	private const EXTENSION = '.json';

	/**
	 * Every .json file of the directory at any depth, relative to the module, in the order of the full paths;
	 * nothing when the directory is not there. The extension is matched as is, in lower case; a linked file is
	 * read, a linked directory is not entered, a subdirectory the server may not open is passed over.
	 *
	 * @param string $moduleRoot the directory of the module on disk
	 * @return string[]
	 * @throws \UnexpectedValueException when the directory itself cannot be opened
	 */
	public function listFiles(string $moduleRoot): array
	{
		$directory = rtrim($moduleRoot, '/') . '/' . $this->value;
		if (!is_dir($directory))
		{
			return [];
		}

		$paths = [];
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::LEAVES_ONLY,
			\RecursiveIteratorIterator::CATCH_GET_CHILD,
		);
		foreach ($files as $file)
		{
			$path = $this->value . substr($file->getPathname(), strlen($directory));
			if ($file->isFile() && $this->holds($path))
			{
				$paths[] = $path;
			}
		}
		sort($paths, SORT_STRING);

		return $paths;
	}

	/**
	 * Whether the path names a .json file inside the directory, at any depth, without a step back, in place
	 * or empty that could lead out of it.
	 */
	public function holds(mixed $path): bool
	{
		return is_string($path)
			&& str_starts_with($path, $this->value)
			&& str_ends_with($path, self::EXTENSION)
			&& strlen($path) > strlen($this->value) + strlen(self::EXTENSION)
			&& !str_contains($path, '..')
			&& !str_contains($path, '/./')
			&& !str_contains($path, '//')
			&& !str_contains($path, '\\')
			&& !str_contains($path, "\0")
		;
	}
}
