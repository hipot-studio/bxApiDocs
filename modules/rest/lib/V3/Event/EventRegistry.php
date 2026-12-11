<?php

namespace Bitrix\Rest\V3\Event;

use Bitrix\Rest\V3\CacheManager;
use Bitrix\Rest\V3\Event\Provider\EventProviderInterface;
use Bitrix\Rest\V3\Schema\ModuleManager;
use Bitrix\Rest\V3\Schema\SchemaFailureReporter;
use Bitrix\Rest\V3\Schema\SchemaIsolationException;

final class EventRegistry
{
	private const CACHE_KEY = 'event_registry_descriptors';

	private const CACHE_DESCRIPTORS = 'descriptors';

	private const CACHE_FAILURES = 'failures';

	private const CACHE_REBUILD_AFTER = 'rebuildAfter';

	/** @var array<string, EventDescriptor> uppercase event name => descriptor */
	private array $descriptors = [];

	private bool $initialized = false;

	private bool $loading = false;

	/**
	 * Returns descriptor by event name or null if not registered.
	 */
	public function get(string $eventName): ?EventDescriptor
	{
		$this->ensureInitialized();

		return $this->descriptors[mb_strtoupper($eventName)] ?? null;
	}

	/**
	 * Returns all registered descriptors.
	 *
	 * @return array<string, EventDescriptor>
	 */
	public function all(): array
	{
		$this->ensureInitialized();

		return $this->descriptors;
	}

	/**
	 * Manually registers a descriptor (useful for tests and runtime plugins).
	 *
	 * When called outside of {@see ensureInitialized()} loading phase, invalidates
	 * the persisted registry cache so the next process rebuilds from live sources.
	 * The current process keeps using its in-memory registry state.
	 */
	public function register(EventDescriptor $descriptor): void
	{
		$this->descriptors[mb_strtoupper($descriptor->name)] = $descriptor;

		if (!$this->loading)
		{
			CacheManager::delete(self::CACHE_KEY);
		}
	}

	private function ensureInitialized(): void
	{
		if ($this->initialized)
		{
			return;
		}

		$cached = $this->readCachedDescriptors();
		if ($cached !== null)
		{
			$this->descriptors = $cached;
			$this->initialized = true;

			return;
		}

		$this->loading = true;
		try
		{
			$failures = $this->loadFromModuleConfigs();
		}
		finally
		{
			$this->loading = false;
		}

		ksort($this->descriptors);
		$this->initialized = true;

		CacheManager::set(self::CACHE_KEY, [
			self::CACHE_DESCRIPTORS => $this->descriptors,
			self::CACHE_FAILURES => $failures,
			self::CACHE_REBUILD_AFTER => $failures === [] ? null : time() + CacheManager::PARTIAL_SCHEMA_TTL,
		]);
	}

	/**
	 * Returns null when the registry has to be read from the providers: nothing is cached,
	 * or the registry was cached without the events of failed providers and its deadline has passed.
	 * A plain descriptor map is a value cached before failures were tracked and is read as complete.
	 *
	 * @return array<string, EventDescriptor>|null
	 */
	private function readCachedDescriptors(): ?array
	{
		$cached = CacheManager::get(self::CACHE_KEY);
		if (!is_array($cached))
		{
			return null;
		}

		if (!is_array($cached[self::CACHE_DESCRIPTORS] ?? null))
		{
			return $cached;
		}

		$rebuildAfter = $cached[self::CACHE_REBUILD_AFTER] ?? null;
		if ($rebuildAfter !== null && (!is_int($rebuildAfter) || $rebuildAfter <= time()))
		{
			return null;
		}

		return $cached[self::CACHE_DESCRIPTORS];
	}

	/**
	 * Iterates all module configs, finds eventProviders entries,
	 * instantiates each provider and registers its descriptors.
	 * A provider that fails is logged and its events are left out.
	 *
	 * @return list<string> sorted failed providers as "<moduleId>:<providerClass>"
	 */
	private function loadFromModuleConfigs(): array
	{
		$moduleManager = new ModuleManager();
		$failureReporter = new SchemaFailureReporter();
		$failures = [];

		foreach ($moduleManager->getConfigs() as $moduleConfig)
		{
			if (empty($moduleConfig->eventProviders))
			{
				continue;
			}

			foreach ($moduleConfig->eventProviders as $providerClass)
			{
				try
				{
					$descriptors = $this->loadProvider($providerClass);
				}
				catch (\Throwable $exception)
				{
					$sourceClass = is_string($providerClass) ? $providerClass : null;
					$failureReporter->report(
						$moduleConfig->id,
						SchemaIsolationException::STAGE_EVENT_PROVIDER,
						$sourceClass,
						$exception,
					);
					$failures[] = $moduleConfig->id . ':' . $sourceClass;

					continue;
				}

				foreach ($descriptors as $descriptor)
				{
					$this->register($descriptor);
				}
			}
		}

		$failures = array_values(array_unique($failures));
		sort($failures);

		return $failures;
	}

	/**
	 * Returns all descriptors of the given provider instance.
	 *
	 * @return EventDescriptor[]
	 */
	private function collectFromProvider(EventProviderInterface $provider): array
	{
		$descriptors = [];
		foreach ($provider::getDescriptors() as $descriptor)
		{
			if (!$descriptor instanceof EventDescriptor)
			{
				continue;
			}

			$descriptors[] = $descriptor;
		}

		return $descriptors;
	}

	/**
	 * @return EventDescriptor[]
	 */
	private function loadProvider(string $providerClass): array
	{
		if (!class_exists($providerClass))
		{
			return [];
		}

		$provider = new $providerClass();

		if (!($provider instanceof EventProviderInterface))
		{
			return [];
		}

		return $this->collectFromProvider($provider);
	}
}