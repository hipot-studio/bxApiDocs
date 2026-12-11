<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ManagedCache;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;

/**
 * The banners of the manifests the outside code puts into ManifestDirectory::Banners, every .json file of it
 * at any depth, in the order of their full paths and then of each document.
 *
 * A path is relative to the module and must name a .json file of ManifestDirectory::Banners; any other, an
 * example among them, is skipped. A subdirectory the server may not open is passed over, and a directory
 * that cannot be opened at all lists no manifest, with a line. A document that cannot be read, is not JSON,
 * is not an object, declares a schema version the engine does not support or has no list of banners is
 * turned away whole, and the other manifests work. A banner the parser rejects is turned away alone. A code
 * declared more than once, in one manifest or in several, keeps the banner read last and passes the earlier
 * ones over. Every refusal is a line of the journal.
 *
 * The checked banners are kept in the managed cache for a day under the fingerprint of the files, so the
 * files are read, checked and their refusals written down once per fingerprint. On a hit no file is read and
 * nothing is written; the banners are built anew from the checked form, the moment of the creation of the
 * portal with them. A cache that fails leaves the catalog reading the files. A result with a manifest that
 * the server may read but failed to is not kept, while one the server may not read is a state of the files
 * and is kept; a kept form that cannot be built any more is read anew and replaced.
 *
 * @phpstan-import-type NormalizedBanner from BannerParser
 * @phpstan-type CheckedBanner array{normalized: NormalizedBanner, source: string, order: int}
 */
final class ManifestCatalog
{
	public const MIN_SCHEMA_VERSION = 1;
	public const MAX_SCHEMA_VERSION = 1;

	/** The newest schema and the revision of the checks; raise the latter whenever a check changes. */
	public const ENGINE_REVISION = self::MAX_SCHEMA_VERSION . '.10';

	public const CACHE_TTL = 86400;
	private const CACHE_KEY_PREFIX = 'mobile_marketing_manifests_';

	private const MODULE_ID = 'mobile';
	private const LOG_PREFIX = 'Marketing manifests: ';

	private static ?self $configured = null;

	/** @var array<mixed> */
	private readonly array $paths;
	/** @var \Closure(string): ?string */
	private readonly \Closure $reader;
	private readonly BannerParser $parser;
	private readonly SelectionLog $log;
	private readonly ?ManagedCache $cache;
	/** @var \Closure(string): ?array{mtime: int, ctime: int, inode: int, size: int, readable: bool} */
	private readonly \Closure $stat;

	/** @var BannerDefinition[]|null */
	private ?array $banners = null;

	/**
	 * @param array<mixed>|null $paths the manifests relative to the module; every .json file of
	 *     ManifestDirectory::Banners when null
	 * @param (\Closure(string): ?string)|null $reader the content of a manifest by its path, null when it
	 *     cannot be read; the file of the module when not given
	 * @param ManagedCache|null $cache where the checked banners are kept; none - every catalog reads the files
	 * @param (\Closure(string): ?array{mtime: int, ctime: int, inode: int, size: int, readable: bool})|null $stat the
	 *     state of a manifest by its path, null when it is absent; the file of the module when not given
	 * @param (\Closure(): string[])|null $lister the manifests of ManifestDirectory::Banners when no paths are
	 *     given; the directory of the module when not given
	 */
	public function __construct(
		?array $paths = null,
		?\Closure $reader = null,
		?BannerParser $parser = null,
		?SelectionLog $log = null,
		?ManagedCache $cache = null,
		?\Closure $stat = null,
		?\Closure $lister = null,
	)
	{
		$this->log = $log ?? new SelectionLog();
		$this->paths = $paths ?? $this->listManifests($lister ?? self::listModuleManifests(...));
		$this->reader = $reader ?? self::readModuleFile(...);
		$this->parser = $parser ?? new BannerParser();
		$this->cache = $cache;
		$this->stat = $stat ?? self::statModuleFile(...);
	}

	/**
	 * The catalog of the manifests of the module, cached in the managed cache of the application, one for the
	 * hit.
	 */
	public static function fromConfiguration(): self
	{
		return self::$configured ??= new self(cache: Application::getInstance()->getManagedCache());
	}

	/**
	 * @return BannerDefinition[] in the order of the paths, then of the document
	 */
	public function getBanners(): array
	{
		return $this->banners ??= $this->readBanners();
	}

	public function getBanner(string $code): ?BannerDefinition
	{
		foreach ($this->getBanners() as $banner)
		{
			if ($banner->code === $code)
			{
				return $banner;
			}
		}

		return null;
	}

	/**
	 * @return BannerDefinition[]
	 */
	private function readBanners(): array
	{
		return $this->cache === null
			? $this->buildBanners($this->checkBanners()[0])
			: $this->readCachedBanners($this->cache)
		;
	}

	/**
	 * A result is kept only when every manifest the server may read was read: a file that failed to be read
	 * once is read again by the next catalog, while one the server may not read waits for its state to change.
	 * A kept form that cannot be built any more is read anew from the
	 * files and replaced.
	 *
	 * @return BannerDefinition[]
	 */
	private function readCachedBanners(ManagedCache $cache): array
	{
		$states = [];
		foreach ($this->paths as $path)
		{
			if (is_string($path) && self::isAllowedPath($path))
			{
				$states[$path] = ($this->stat)($path);
			}
		}
		$key = self::CACHE_KEY_PREFIX . ManifestFingerprint::of(
			$this->paths,
			static fn(string $path): ?array => $states[$path] ?? null,
		);

		try
		{
			$cached = $cache->read(self::CACHE_TTL, $key) ? $cache->get($key) : null;
		}
		catch (\Throwable)
		{
			return $this->buildBanners($this->checkBanners()[0]);
		}

		if (is_array($cached) && is_array($cached['banners'] ?? null))
		{
			try
			{
				/** @var list<CheckedBanner> $checked */
				$checked = $cached['banners'];

				return $this->buildBanners($checked);
			}
			catch (\Throwable $throwable)
			{
				$this->write('cached banners cannot be built, the files are read again - '
					. SelectionLog::describe($throwable));
			}
		}

		[$checked, $unread] = $this->checkBanners();
		$isComplete = array_filter(
			$unread,
			static fn(string $path): bool => ($states[$path]['readable'] ?? false) === true,
		) === [];
		if ($isComplete)
		{
			try
			{
				$cache->set($key, ['banners' => $checked]);
			}
			catch (\Throwable)
			{
				// the banners are checked already; the next catalog checks them again
			}
		}

		return $this->buildBanners($checked);
	}

	/**
	 * @param list<CheckedBanner> $checked
	 * @return BannerDefinition[]
	 */
	private function buildBanners(array $checked): array
	{
		$banners = [];
		foreach ($checked as $banner)
		{
			$banners[] = $this->parser->build($banner['normalized'], $banner['source'], $banner['order']);
		}

		return $banners;
	}

	/**
	 * Reads and checks every manifest, writing down each refusal.
	 *
	 * @return array{0: list<CheckedBanner>, 1: string[]} the checked banners and the paths of the manifests that
	 *     could not be read
	 */
	private function checkBanners(): array
	{
		$accepted = [];
		$unread = [];
		foreach ($this->paths as $path)
		{
			if (!is_string($path) || !self::isAllowedPath($path))
			{
				$this->write('path ' . var_export($path, true) . ' skipped: a manifest is a .json file of '
					. ManifestDirectory::Banners->value);

				continue;
			}

			$document = $this->readDocument($path);
			if ($document === null)
			{
				$unread[] = $path;

				continue;
			}

			array_push($accepted, ...$document);
		}

		$checked = [];
		foreach ($this->keepLastOfRepeatedCodes($accepted) as $order => [$normalized, $source])
		{
			$checked[] = ['normalized' => $normalized, 'source' => $source, 'order' => $order];
		}

		return [$checked, $unread];
	}

	/**
	 * @return list<array{0: NormalizedBanner, 1: string}>|null the checked banners of the document with its path,
	 *     null when it cannot be read
	 */
	private function readDocument(string $path): ?array
	{
		$raw = ($this->reader)($path);
		if (!is_string($raw))
		{
			$this->write($path . ' turned away: cannot be read');

			return null;
		}

		try
		{
			$document = Json::decode($raw);
		}
		catch (\Throwable $throwable)
		{
			$this->write($path . ' turned away: malformed JSON: ' . SelectionLog::shorten($throwable->getMessage()));

			return [];
		}

		$reason = self::findDocumentFault($document);
		if ($reason !== null)
		{
			$this->write($path . ' turned away: ' . $reason);

			return [];
		}

		$accepted = [];
		foreach ($document['banners'] as $index => $node)
		{
			try
			{
				if (!is_array($node))
				{
					throw new ManifestException('', 'a banner must be an object');
				}

				$accepted[] = [$this->parser->normalize($node), $path];
			}
			catch (ManifestException $exception)
			{
				$code = is_array($node) && is_string($node['code'] ?? null) ? ' "' . $node['code'] . '"' : '';
				$this->write($path . ' banner #' . $index . $code . ' turned away: '
					. SelectionLog::shorten($exception->getMessage()));
			}
		}

		return $accepted;
	}

	private static function findDocumentFault(mixed $document): ?string
	{
		if (!is_array($document) || ($document !== [] && array_is_list($document)))
		{
			return 'not an object';
		}

		$version = $document['meta']['schemaVersion'] ?? null;
		if (!is_int($version) || $version < self::MIN_SCHEMA_VERSION || $version > self::MAX_SCHEMA_VERSION)
		{
			return 'schema version ' . var_export($version, true) . ' is not supported';
		}

		$banners = $document['banners'] ?? null;
		if (!is_array($banners) || !array_is_list($banners))
		{
			return '"banners" is not a list';
		}

		return null;
	}

	/**
	 * A repeated code keeps the banner read last; the earlier ones are passed over with a line.
	 *
	 * @param list<array{0: NormalizedBanner, 1: string}> $accepted
	 * @return list<array{0: NormalizedBanner, 1: string}>
	 */
	private function keepLastOfRepeatedCodes(array $accepted): array
	{
		$sources = [];
		$last = [];
		foreach ($accepted as $index => [$normalized, $source])
		{
			$sources[$normalized['code']][] = $source;
			$last[$normalized['code']] = $index;
		}

		foreach ($sources as $code => $paths)
		{
			if (count($paths) > 1)
			{
				$this->write('code "' . $code . '" declared in ' . implode(', ', $paths) . ': the last one is kept');
			}
		}

		return array_values(array_filter(
			$accepted,
			static fn(array $banner, int $index): bool => $last[$banner[0]['code']] === $index,
			ARRAY_FILTER_USE_BOTH,
		));
	}

	private static function isAllowedPath(mixed $path): bool
	{
		return ManifestDirectory::Banners->holds($path);
	}

	/**
	 * A directory that cannot be opened lists no manifest, with a line: the catalog works on without banners.
	 *
	 * @param \Closure(): string[] $lister
	 * @return string[]
	 */
	private function listManifests(\Closure $lister): array
	{
		try
		{
			return $lister();
		}
		catch (\UnexpectedValueException $exception)
		{
			$this->write('the directory of the manifests cannot be listed - ' . SelectionLog::describe($exception));

			return [];
		}
	}

	/**
	 * The module may be installed under /local/ or /bitrix/, so its directory is looked up in both.
	 *
	 * @return string[]
	 */
	private static function listModuleManifests(): array
	{
		$moduleRoot = Loader::getLocal('modules/' . self::MODULE_ID);

		return is_string($moduleRoot) ? ManifestDirectory::Banners->listFiles($moduleRoot) : [];
	}

	/**
	 * The module may be installed under /local/ or /bitrix/, so the file is looked up in both.
	 */
	private static function readModuleFile(string $path): ?string
	{
		$file = Loader::getLocal('modules/' . self::MODULE_ID . '/' . $path);
		if (!is_string($file) || !is_readable($file))
		{
			return null;
		}

		$content = file_get_contents($file);

		return $content === false ? null : $content;
	}

	/**
	 * @return array{mtime: int, ctime: int, inode: int, size: int, readable: bool}|null
	 */
	private static function statModuleFile(string $path): ?array
	{
		$file = Loader::getLocal('modules/' . self::MODULE_ID . '/' . $path);
		if (!is_string($file) || !is_file($file))
		{
			return null;
		}

		$state = stat($file);

		return is_array($state)
			? [
				'mtime' => $state['mtime'],
				'ctime' => $state['ctime'],
				'inode' => $state['ino'],
				'size' => $state['size'],
				'readable' => is_readable($file),
			]
			: null
		;
	}

	private function write(string $message): void
	{
		$this->log->write(self::LOG_PREFIX . $message);
	}
}
