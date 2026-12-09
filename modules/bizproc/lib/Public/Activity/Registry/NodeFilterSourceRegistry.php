<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Registry;

use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterSourceProvider;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;

final class NodeFilterSourceRegistry
{
	private const CONFIG_KEY = 'bizproc.nodefilter';

	/** @var array<string, array{provider: NodeFilterSourceProvider, contexts: array}> */
	private array $registered = [];

	/** @var array<string, array{moduleId: string, provider: string, contexts: array}>|null */
	private ?array $declared = null;

	/** @var array<string, NodeFilterSourceProvider|null> */
	private array $instances = [];

	public function register(string $sourceKey, NodeFilterSourceProvider $provider, array $contexts): void
	{
		$key = trim($sourceKey);
		$contexts = self::normalizeContexts($contexts);
		if ($key === '' || !$contexts)
		{
			return;
		}

		$this->registered[$key] = ['provider' => $provider, 'contexts' => $contexts];
		$this->instances[$key] = $provider;
	}

	/**
	 * @return array<int, string> Keys of the sources offered in the given context.
	 */
	public function getSourcesForContext(array $contextDocumentType): array
	{
		$module = self::normalizeContextPart($contextDocumentType[0] ?? null);
		$entity = self::normalizeContextPart($contextDocumentType[2] ?? null);
		if ($module === '' || $entity === '')
		{
			return [];
		}

		$keys = [];
		foreach ($this->getDeclarations() as $sourceKey => $declaration)
		{
			if (in_array([$module, $entity], $declaration['contexts'], true))
			{
				$keys[] = $sourceKey;
			}
		}

		return $keys;
	}

	public function getProvider(string $sourceKey): ?NodeFilterSourceProvider
	{
		$declarations = $this->getDeclarations();
		if (!isset($declarations[$sourceKey]))
		{
			return null;
		}

		if (!array_key_exists($sourceKey, $this->instances))
		{
			$this->instances[$sourceKey] = self::instantiate($declarations[$sourceKey]);
		}

		return $this->instances[$sourceKey];
	}

	private static function instantiate(array $declaration): ?NodeFilterSourceProvider
	{
		try
		{
			$className = $declaration['provider'];
			if (!Loader::includeModule($declaration['moduleId']))
			{
				return null;
			}

			return is_subclass_of($className, NodeFilterSourceProvider::class) ? new $className() : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * @return array<string, array{moduleId?: string, provider: string|NodeFilterSourceProvider, contexts: array}>
	 */
	private function getDeclarations(): array
	{
		if ($this->declared === null)
		{
			$this->declared = self::collectDeclarations();
		}

		return $this->registered + $this->declared;
	}

	/**
	 * @return array<string, array{moduleId: string, provider: string, contexts: array}>
	 */
	private static function collectDeclarations(): array
	{
		$declarations = [];
		foreach (array_keys(ModuleManager::getInstalledModules()) as $moduleId)
		{
			$config = Configuration::getInstance((string)$moduleId)->get(self::CONFIG_KEY);
			$sources = is_array($config) ? ($config['sources'] ?? null) : null;
			if (!is_array($sources))
			{
				continue;
			}

			foreach ($sources as $sourceKey => $source)
			{
				$key = is_string($sourceKey) ? trim($sourceKey) : '';
				$declaration = self::normalizeDeclaration((string)$moduleId, $source);
				if ($key !== '' && $declaration !== null)
				{
					$declarations[$key] = $declaration;
				}
			}
		}

		return $declarations;
	}

	/**
	 * Reads the declaration as data: neither the declaring module nor the provider class is loaded here.
	 *
	 * @return array{moduleId: string, provider: string, contexts: array}|null
	 */
	private static function normalizeDeclaration(string $moduleId, mixed $source): ?array
	{
		if (!is_array($source))
		{
			return null;
		}

		$className = $source['provider'] ?? null;
		$contexts = self::normalizeContexts($source['contexts'] ?? []);
		if (!$contexts || !is_string($className) || trim($className) === '')
		{
			return null;
		}

		return ['moduleId' => $moduleId, 'provider' => trim($className), 'contexts' => $contexts];
	}

	private static function normalizeContexts(mixed $contexts): array
	{
		if (!is_array($contexts))
		{
			return [];
		}

		$normalized = [];
		foreach ($contexts as $context)
		{
			if (!is_array($context))
			{
				continue;
			}

			$module = self::normalizeContextPart($context[0] ?? null);
			$entity = self::normalizeContextPart($context[1] ?? null);
			if ($module !== '' && $entity !== '')
			{
				$normalized[] = [$module, $entity];
			}
		}

		return $normalized;
	}

	private static function normalizeContextPart(mixed $part): string
	{
		return is_string($part) ? mb_strtolower(trim($part)) : '';
	}
}
