<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Runtime\ActivitySearcher\Searcher;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ManagedCache;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\IO;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Trigger codes of the registry (TRIGGER_TYPE) resolved to the module that supplies the trigger, its description
 * name and presets. Only trigger activities shipped in `<module>/install/activities/bitrix/<code>` of installed
 * modules are known, plus the codes derived from their presets (CRM automation): a code is derived when an
 * instance initialized with the preset properties reports another type, as it does when the registry is written.
 *
 * One managed cache record per language and set of installed modules holds the found codes and the misses.
 * The installed activities are traversed at most once per record: a code unknown after the traversal is a miss.
 */
final class TriggerCodeDirectory
{
	public const CACHE_DIR = 'bizproc_start_point_codes';
	public const TTL = 86400;

	private const CODE_PATTERN = '/^[A-Za-z0-9_]{1,128}$/';
	private const ACTIVITY_DIR = '/install/activities/bitrix';
	private const PROBE_NAME = 'start_point_probe';
	private const LOGGER_ID = 'bizproc.start_point.trigger_code_directory';

	private static int $generation = 0;

	private ?array $record = null;
	private int $recordGeneration = -1;
	private ?LoggerInterface $logger = null;

	private readonly \Closure $getModuleIds;
	private readonly \Closure $listModuleActivityDirs;
	private readonly \Closure $includeActivityFile;

	/**
	 * @param \Closure|null $getModuleIds fn(): list<string> - ids of the installed modules.
	 * @param \Closure|null $listModuleActivityDirs fn(string $moduleId): list<string> - activity directory names
	 *     shipped by the module.
	 * @param \Closure|null $includeActivityFile fn(string $code): bool - loads the class of the activity.
	 */
	public function __construct(
		?\Closure $getModuleIds = null,
		?\Closure $listModuleActivityDirs = null,
		?\Closure $includeActivityFile = null,
		private readonly ?string $languageId = null,
	)
	{
		$this->getModuleIds = $getModuleIds ?? static fn(): array => array_keys(ModuleManager::getInstalledModules());
		$this->listModuleActivityDirs = $listModuleActivityDirs ?? self::listShippedActivityDirs(...);
		$this->includeActivityFile = $includeActivityFile
			?? static fn(string $code): bool => (bool)\CBPRuntime::getRuntime()->includeActivityFile($code);
	}

	/**
	 * @return array{
	 *     owner: string,
	 *     name: string,
	 *     presets: list<array{name: string, document: ?string}>,
	 *     derived: bool
	 * }|null Null is a miss.
	 */
	public function find(string $triggerType): ?array
	{
		if (!preg_match(self::CODE_PATTERN, $triggerType))
		{
			return null;
		}

		$code = $this->getSearcher()->normalizeActivityCode($triggerType);
		if ($code === '')
		{
			return null;
		}

		$record = $this->loadRecord();
		if (isset($record['codes'][$code]))
		{
			return $record['codes'][$code];
		}

		if (isset($record['misses'][$code]))
		{
			return null;
		}

		if (!$record['scanned'])
		{
			$record['codes'] = $this->scan();
			$record['scanned'] = true;
		}

		$found = $record['codes'][$code] ?? null;
		if ($found === null)
		{
			$record['misses'][$code] = true;
		}

		$this->saveRecord($record);

		return $found;
	}

	/** Drops the records of every language and set of modules. */
	public static function invalidate(): void
	{
		self::$generation++;
		Application::getInstance()->getManagedCache()->cleanDir(self::CACHE_DIR);
	}

	private function loadRecord(): array
	{
		if ($this->record !== null && $this->recordGeneration === self::$generation)
		{
			return $this->record;
		}

		$record = null;
		$cache = $this->getCache();
		$cacheId = $this->getCacheId();
		if ($cache->read(self::TTL, $cacheId, self::CACHE_DIR))
		{
			$record = $cache->get($cacheId);
		}

		if (!$this->isValidRecord($record))
		{
			$record = ['scanned' => false, 'codes' => [], 'misses' => []];
		}

		$this->record = $record;
		$this->recordGeneration = self::$generation;

		return $record;
	}

	private function saveRecord(array $record): void
	{
		$this->record = $record;

		$cache = $this->getCache();
		$cacheId = $this->getCacheId();
		// setImmediate() writes only an entry read before and refuses one dropped since that read.
		$cache->read(self::TTL, $cacheId, self::CACHE_DIR);
		$cache->setImmediate($cacheId, $record);
	}

	private function isValidRecord(mixed $record): bool
	{
		return
			is_array($record)
			&& is_bool($record['scanned'] ?? null)
			&& is_array($record['codes'] ?? null)
			&& is_array($record['misses'] ?? null)
		;
	}

	private function getCacheId(): string
	{
		$moduleIds = array_map('strval', ($this->getModuleIds)());
		sort($moduleIds, SORT_STRING);

		$languageId = $this->languageId ?? (defined('LANGUAGE_ID') ? LANGUAGE_ID : 'en');

		return $languageId . '_' . md5(implode(',', $moduleIds));
	}

	/**
	 * @return array<string, array{owner: string, name: string, presets: list<array>, derived: bool}>
	 */
	private function scan(): array
	{
		$codes = [];
		$rawPresets = [];
		$moduleIds = array_map('strval', ($this->getModuleIds)());
		sort($moduleIds, SORT_STRING);

		foreach ($moduleIds as $moduleId)
		{
			$dirs = ($this->listModuleActivityDirs)($moduleId);
			if (!$dirs || !Loader::includeModule($moduleId))
			{
				continue;
			}

			foreach ($dirs as $dir)
			{
				$dir = (string)$dir;
				if (!preg_match(self::CODE_PATTERN, $dir))
				{
					continue;
				}

				$code = $this->getSearcher()->normalizeActivityCode($dir);
				if ($code === '' || isset($codes[$code]))
				{
					continue;
				}

				$described = $this->describeTrigger($moduleId, $code);
				if ($described !== null)
				{
					[$codes[$code], $rawPresets[$code]] = $described;
				}
			}
		}

		$derivedCodes = [];
		foreach ($codes as $code => $entry)
		{
			foreach ($this->deriveCodes((string)$code, $entry, $rawPresets[$code]) as $derivedCode => $derivedEntry)
			{
				if (!isset($codes[$derivedCode]) && !isset($derivedCodes[$derivedCode]))
				{
					$derivedCodes[$derivedCode] = $derivedEntry;
				}
			}
		}

		return $codes + $derivedCodes;
	}

	/**
	 * @return array{0: array, 1: array}|null The entry and the presets as the description declares them.
	 */
	private function describeTrigger(string $moduleId, string $code): ?array
	{
		try
		{
			$searcher = $this->getSearcher();
			$description = $searcher->searchByCode($code);
			if ($description === null || !$searcher->isTriggerActivityByDescription($code, $description))
			{
				return null;
			}

			$entry = [
				'owner' => $moduleId,
				'name' => $description->getName(),
				'presets' => $this->extractPresets($description),
				'derived' => false,
			];

			return [$entry, $description->getPresets() ?? []];
		}
		catch (\Throwable $exception)
		{
			$this->getLogger()->warning(
				'Trigger {code} of module {module} is skipped: {error}',
				['code' => $code, 'module' => $moduleId, 'error' => $exception->getMessage()],
			);

			return null;
		}
	}

	/**
	 * @return array<string, array>
	 */
	private function deriveCodes(string $code, array $entry, array $rawPresets): array
	{
		if (!$rawPresets)
		{
			return [];
		}

		$derived = [];
		try
		{
			if (!($this->includeActivityFile)($code))
			{
				return [];
			}

			foreach ($rawPresets as $preset)
			{
				$instance = \CBPActivity::createInstance($code, self::PROBE_NAME);
				if (!($instance instanceof \IBPTriggerActivity) || !($instance instanceof \CBPActivity))
				{
					return [];
				}

				$properties = $preset['PROPERTIES'] ?? [];
				$instance->initializeFromArray(is_array($properties) ? $properties : []);

				$type = (string)$instance->getType();
				if (!preg_match(self::CODE_PATTERN, $type))
				{
					continue;
				}

				$derivedCode = $this->getSearcher()->normalizeActivityCode($type);
				if ($derivedCode === '' || $derivedCode === $code || isset($derived[$derivedCode]))
				{
					continue;
				}

				$derived[$derivedCode] = [
					'owner' => $entry['owner'],
					'name' => $entry['name'],
					'presets' => [$this->toPreset($preset)],
					'derived' => true,
				];
			}
		}
		catch (\Throwable $exception)
		{
			$this->getLogger()->warning(
				'Derived codes of trigger {code} are skipped: {error}',
				['code' => $code, 'error' => $exception->getMessage()],
			);

			return [];
		}

		return $derived;
	}

	/**
	 * @return list<array{name: string, document: ?string}>
	 */
	private function extractPresets(ActivityDescription $description): array
	{
		return array_map($this->toPreset(...), array_values($description->getPresets() ?? []));
	}

	/**
	 * @return array{name: string, document: ?string}
	 */
	private function toPreset(mixed $preset): array
	{
		$preset = is_array($preset) ? $preset : [];
		$document = $preset['PROPERTIES']['Document'] ?? null;

		return [
			'name' => is_string($preset['NAME'] ?? null) ? $preset['NAME'] : '',
			'document' => is_string($document) && $document !== '' ? $document : null,
		];
	}

	/**
	 * @return list<string>
	 */
	private static function listShippedActivityDirs(string $moduleId): array
	{
		$localPath = getLocalPath('modules/' . $moduleId);
		if (!is_string($localPath) || $localPath === '')
		{
			return [];
		}

		$directory = new IO\Directory(Application::getDocumentRoot() . $localPath . self::ACTIVITY_DIR);
		if (!$directory->isExists())
		{
			return [];
		}

		$dirs = [];
		foreach ($directory->getChildren() as $child)
		{
			if ($child->isDirectory())
			{
				$dirs[] = $child->getName();
			}
		}
		sort($dirs, SORT_STRING);

		return $dirs;
	}

	private function getSearcher(): Searcher
	{
		return Container::instance()->getActivitySearcherService();
	}

	private function getCache(): ManagedCache
	{
		return Application::getInstance()->getManagedCache();
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}
}
