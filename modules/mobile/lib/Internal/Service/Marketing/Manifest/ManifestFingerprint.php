<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

/**
 * What the checked banners of the manifests depend on: the revision of the engine that checked them and,
 * for each path in the order given, its time of change, the time of the change of its state, its inode, size
 * and whether the server may read it. The time of the change of the state moves on any write, so a file
 * rewritten with its time of change put back still counts as changed, and the inode tells a file put in place
 * by a rename. A file that is absent is a state of its own, so a manifest that appears later is read, and so
 * is a file the server may not read, so a manifest given access later is read.
 */
final class ManifestFingerprint
{
	private const MISSING = 'missing';

	/**
	 * @param array<mixed> $paths the manifests in the order they are read
	 * @param \Closure(string): ?array{mtime: int, ctime: int, inode: int, size: int, readable: bool} $stat the state of
	 *     a file by its path, null when the file is absent
	 */
	public static function of(
		array $paths,
		\Closure $stat,
		string $revision = ManifestCatalog::ENGINE_REVISION,
	): string
	{
		$files = [];
		foreach ($paths as $path)
		{
			$state = is_string($path) ? $stat($path) : null;
			$files[] = is_array($state)
				? [
					$path,
					$state['mtime'],
					$state['ctime'],
					$state['inode'],
					$state['size'],
					$state['readable'],
				]
				: [$path, self::MISSING]
			;
		}

		return md5(serialize([$revision, $files]));
	}
}
