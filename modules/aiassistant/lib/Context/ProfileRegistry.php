<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Cache\Cache;
use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Throwable;

class ProfileRegistry
{
	protected array $providersMap = [];
	protected string $cacheKey = 'aiassistant.marta.context.providers_map';

	public function __construct(private readonly TracedLogger $tracedLogger, private readonly Cache $cache)
	{
	}

	public function collectProviders(): void
	{
		$this->providersMap = (array)$this->cache->get($this->cacheKey, function () {
			$providersInfo = [];

			foreach ($this->getInstalledModules() as $moduleId => $moduleDesc)
			{
				try
				{
					$settings = $this->getModuleConfiguration($moduleId);
					if (empty($settings) || empty($settings['profileDataProviders']))
					{
						continue;
					}

					if (!$this->loadModule($moduleId))
					{
						$this->tracedLogger->warning(
							'Failed to include module {moduleId} for Marta context providers',
							[
								'moduleId' => $moduleId,
							],
						);

						continue;
					}

					foreach ((array)$settings['profileDataProviders'] as $dataProviderClassName)
					{
						$this->processDataProvider($dataProviderClassName, $providersInfo);
					}
				}
				catch (Throwable $e)
				{
					$this->tracedLogger->error(
						'Error while processing module {moduleId} for Marta context providers',
						[
							'moduleId' => $moduleId,
							'exception' => $e,
						],
					);

					$exceptionHandler = Application::getInstance()->getExceptionHandler();
					$exceptionHandler->writeToLog($e);
				}
			}

			return $providersInfo;
		});
	}

	protected function processDataProvider(string $dataProviderClassName, array &$providersInfo): void
	{
		try
		{
			if (!class_exists($dataProviderClassName))
			{
				$this->tracedLogger->warning(
					'Data provider {className} not found',
					[
						'className' => $dataProviderClassName,
					],
				);

				return;
			}

			if (!is_subclass_of($dataProviderClassName, AbstractDataProvider::class))
			{
				$this->tracedLogger->warning(
					'Data provider {className} does not extend AbstractDataProvider',
					[
						'className' => $dataProviderClassName,
					],
				);

				return;
			}

			$provider = new $dataProviderClassName();
			$entityType = $provider->getEntityType();

			if (!isset($providersInfo[$entityType]))
			{
				$providersInfo[$entityType] = [];
			}

			$providersInfo[$entityType][] = $dataProviderClassName;
		}
		catch (Throwable $e)
		{
			$this->tracedLogger->error(
				'Error while processing data provider {className}',
				[
					'className' => $dataProviderClassName,
					'exception' => $e,
				],
			);

			$exceptionHandler = Application::getInstance()->getExceptionHandler();
			$exceptionHandler->writeToLog($e);
		}
	}

	public function getProvidersInfoForEntityType(string $entityType): array
	{
		$this->collectProviders();

		return $this->providersMap[$entityType] ?? [];
	}

	protected function loadModule(int|string $moduleId): bool
	{
		return Loader::includeModule($moduleId);
	}

	protected function getInstalledModules(): array
	{
		return ModuleManager::getInstalledModules();
	}

	protected function getModuleConfiguration(int|string $moduleId): mixed
	{
		return Configuration::getInstance($moduleId)->get('aiassistant.marta');
	}
}
