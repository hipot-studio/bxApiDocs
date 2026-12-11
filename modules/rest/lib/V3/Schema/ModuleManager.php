<?php

namespace Bitrix\Rest\V3\Schema;

use Bitrix\Main\Config\Configuration;

final class ModuleManager
{
	private const CONFIGURATION_KEY = 'rest';

	private static ?array $configs = null;

	/**
	 * A module whose configuration cannot be read is logged and left out.
	 *
	 * @return ModuleConfig[]
	 */
	public function getConfigs(): array
	{
		if (self::$configs !== null)
		{
			return self::$configs;
		}

		$configs = [];
		$failureReporter = new SchemaFailureReporter();
		foreach (\Bitrix\Main\ModuleManager::getInstalledModules() as $moduleId => $moduleData)
		{
			try
			{
				$config = $this->createModuleConfig($moduleId);
			}
			catch (\Throwable $exception)
			{
				$failureReporter->report($moduleId, SchemaIsolationException::STAGE_CONFIGURATION, null, $exception);

				continue;
			}

			if ($config !== null)
			{
				$configs[$moduleId] = $config;
			}
		}
		self::$configs = $configs;

		return self::$configs;
	}

	private function createModuleConfig(string $moduleId): ?ModuleConfig
	{
		$config = Configuration::getInstance($moduleId)->get(self::CONFIGURATION_KEY);
		if ($config === null || empty($config['defaultNamespace']))
		{
			return null;
		}

		return new ModuleConfig(
			$moduleId,
			\Bitrix\Main\ModuleManager::getVersion($moduleId),
			$config['defaultNamespace'],
			$config['namespaces'] ?? [],
			$config['routes'] ?? [],
			$config['controllerProvider'] ?? null,
			$config['documentation'] ?? [],
			\Bitrix\Main\ModuleManager::getModificationDateTime($moduleId),
			$config['events']['providers'] ?? null,
		);
	}
}
