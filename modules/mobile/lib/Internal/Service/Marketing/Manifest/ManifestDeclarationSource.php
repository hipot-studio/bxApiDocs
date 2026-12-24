<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

use Bitrix\Main\Loader;

/**
 * Every declaration of the manifests of the banners, file by file, before a repeated code is passed over. On
 * every read the paths are taken anew, from the list given or from the listing, and every file is read anew,
 * once and in the order of the paths; each banner is checked up to its first fault. A directory that cannot be
 * listed gives no file. The source writes nothing down and keeps nothing between reads.
 */
final class ManifestDeclarationSource
{
	private const MODULE_ID = 'mobile';

	/** @var array<mixed>|null */
	private readonly ?array $paths;
	/** @var \Closure(string): ?string */
	private readonly \Closure $reader;
	private readonly BannerParser $parser;
	/** @var \Closure(): string[] */
	private readonly \Closure $lister;

	/**
	 * @param array<mixed>|null $paths the manifests relative to the module; listed on every read when null
	 * @param (\Closure(string): ?string)|null $reader the content of a manifest by its path, null when it
	 *     cannot be read; the file of the module when not given
	 * @param (\Closure(): string[])|null $lister the manifests of ManifestDirectory::Banners when no paths are
	 *     given; the directory of the module when not given
	 */
	public function __construct(
		?array $paths = null,
		?\Closure $reader = null,
		?BannerParser $parser = null,
		?\Closure $lister = null,
	)
	{
		$this->paths = $paths;
		$this->reader = $reader ?? self::readModuleFile(...);
		$this->parser = $parser ?? new BannerParser();
		$this->lister = $lister ?? self::listModuleFiles(...);
	}

	/**
	 * @return list<ManifestFileEvent> one for every path, in the order of the paths
	 */
	public function read(): array
	{
		$events = [];
		foreach ($this->listPaths() as $path)
		{
			$events[] = $this->readFile($path);
		}

		return $events;
	}

	/**
	 * The module may be installed under /local/ or /bitrix/, so its directory is looked up in both.
	 *
	 * @return string[]
	 */
	public static function listModuleFiles(): array
	{
		$moduleRoot = Loader::getLocal('modules/' . self::MODULE_ID);

		return is_string($moduleRoot) ? ManifestDirectory::Banners->listFiles($moduleRoot) : [];
	}

	/**
	 * The module may be installed under /local/ or /bitrix/, so the file is looked up in both.
	 */
	public static function readModuleFile(string $path): ?string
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
	 * @return array<mixed>
	 */
	private function listPaths(): array
	{
		if ($this->paths !== null)
		{
			return $this->paths;
		}

		try
		{
			return ($this->lister)();
		}
		catch (\UnexpectedValueException)
		{
			return [];
		}
	}

	private function readFile(mixed $path): ManifestFileEvent
	{
		if (!is_string($path) || !ManifestDirectory::Banners->holds($path))
		{
			return new ManifestFileEvent($path, ManifestFileEvent::STATE_SKIPPED);
		}

		$raw = ($this->reader)($path);
		if (!is_string($raw))
		{
			return new ManifestFileEvent($path, ManifestFileEvent::STATE_UNREAD);
		}

		$document = ManifestDocumentCheck::check($raw);
		if ($document->fault !== null)
		{
			return new ManifestFileEvent($path, ManifestFileEvent::STATE_REJECTED, $document);
		}

		$refusals = [];
		$accepted = [];
		foreach ($document->banners as $index => $node)
		{
			if (!is_array($node))
			{
				$refusals[] = ['index' => $index, 'code' => null, 'fault' => ManifestDocumentCheck::notAnObject()];

				continue;
			}

			try
			{
				$accepted[] = $this->parser->normalize($node);
			}
			catch (ManifestException $exception)
			{
				$code = is_string($node['code'] ?? null) ? $node['code'] : null;
				$refusals[] = ['index' => $index, 'code' => $code, 'fault' => $exception];
			}
		}

		return new ManifestFileEvent($path, ManifestFileEvent::STATE_READ, $document, $refusals, $accepted);
	}
}
