<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Cache\Cache;
use Bitrix\AiAssistant\Definition\Agent\BaseAgent;
use Bitrix\AiAssistant\Definition\Common\BaseDefinition;
use Bitrix\AiAssistant\Definition\Dto\DefinitionDto;
use Bitrix\AiAssistant\Definition\Dto\ModuleDefinitionsDto;
use Bitrix\AiAssistant\Definition\Scenario\BaseScenario;
use Bitrix\AiAssistant\Definition\Tool\ToolNameFormatter;
use Bitrix\AiAssistant\Definition\ToolSet\Contract\ToolProviderDefinitionInterface;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Throwable;

class DefinitionRegistry
{
	public const CACHE_KEY = 'aiassistant.marta.mcp.cache.v8';

	/**
	 * @var array<string, ModuleDefinitionsDto>
	 */
	private array $definitionRegistry = [];

	public function __construct(private readonly Cache $cache, private readonly TracedLogger $tracedLogger)
	{
		$combineToolsEnabled = Feature::getInstance()->isCombineAllToolToDefaultAgentEnabled();
		$cacheId = 'combine_tools_' . ($combineToolsEnabled ? 'Y' : 'N');

		$this->definitionRegistry = $this->cache->get(
			$this::CACHE_KEY,
			fn() => $this->buildRegistry(),
			$cacheId,
		);
	}

	/**
	 * @return array<string, ModuleDefinitionsDto>
	 */
	private function buildRegistry(): array
	{
		$definitionRegistry = [];

		foreach ($this->getInstalledModules() as $moduleId => $moduleDesc)
		{
			try
			{
				$definitions = $this->loadModuleDefinitions($moduleId);
				if ($definitions !== null)
				{
					$definitionRegistry[$moduleId] = $definitions;
				}
			}
			catch (Throwable $e)
			{
				$this->tracedLogger->error(
					'Error building registry for module {moduleId}',
					[
						'moduleId' => $moduleId,
						'exception' => $e,
					],
				);

				$this->logApplicationException($e);
			}
		}

		$this->tracedLogger->info(
			'Definition registry built with {count} modules',
			[
				'count' => count($definitionRegistry),
			],
		);

		return $definitionRegistry;
	}

	protected function loadModuleDefinitions(string $moduleId): ?ModuleDefinitionsDto
	{
		try
		{
			$isBoxPortal = $this->isBoxPortal();
			if ($isBoxPortal && !$this->loadModule($moduleId))
			{
				return null;
			}

			$moduleSettings = $this->getModuleSettings($moduleId);
			if (empty($moduleSettings))
			{
				return null;
			}

			if (!$isBoxPortal)
			{
				$this->loadModule($moduleId);
			}

			$moduleDefinitions = new ModuleDefinitionsDto();

			foreach (
				[
					'agent' => [BaseAgent::class, $moduleSettings['agents'] ?? []],
					'scenario' => [BaseScenario::class, $moduleSettings['scenarios'] ?? []],
					'tool_set' => [BaseToolSet::class, $moduleSettings['toolSets'] ?? []],
				] as $type => [$baseClass, $classNames]
			)
			{
				$this->loadDefinitions(
					$moduleDefinitions,
					$type,
					$classNames,
					$baseClass,
					$moduleId,
				);
			}

			return $moduleDefinitions->hasDefinitions() ? $moduleDefinitions : null;
		}
		catch (Throwable $e)
		{
			$this->tracedLogger->error(
				'Error loading definitions for module {moduleId}',
				[
					'moduleId' => $moduleId,
					'exception' => $e,
				],
			);

			$this->logApplicationException($e);

			return null;
		}
	}

	protected function loadDefinitions(
		ModuleDefinitionsDto $moduleDefinitions,
		string $type,
		array $classNames,
		string $baseClass,
		string $moduleId,
	): void {
		foreach ($classNames as $className)
		{
			try
			{
				if (!$this->isValidDefinitionClass($className, $baseClass, $moduleId))
				{
					continue;
				}

				/** @var BaseDefinition $instance */
				$instance = new $className();

				if (!$this->areRequiredModulesLoaded($instance))
				{
					continue;
				}

				$toolMap = $instance->getToolMap();
				$sanitizedToolMap = $this->buildSanitizedToolMap($toolMap);
				// Uniqueness is enforced inside a single definition (static + provider tools).
				$definitionToolNames = $this->collectDefinitionToolNames($instance, $sanitizedToolMap);
				$moduleUri = $this->getModuleUri($instance, $moduleId, $definitionToolNames);

				$moduleDefinitions->addDefinition(
					$type,
					$instance->getCode(),
					new DefinitionDto(
						class: $className,
						data: $instance->getShortDescription(),
						tools: $sanitizedToolMap,
						uri: $moduleUri,
					),
				);

				$this->tracedLogger->debug(
					'Loaded {type} definition {class} from module {moduleId}',
					[
						'type' => $type,
						'class' => $className,
						'moduleId' => $moduleId,
					],
				);
			}
			catch (Throwable $e)
			{
				$this->tracedLogger->error(
					'Error loading definition {class} from module {moduleId}',
					[
						'class' => $className,
						'moduleId' => $moduleId,
						'exception' => $e,
					],
				);

				$this->logApplicationException($e);
			}
		}
	}

	/**
	 * @param array<string, class-string> $toolMap
	 * @return array<string, class-string>
	 */
	private function buildSanitizedToolMap(array $toolMap): array
	{
		$sanitizedToolMap = [];
		foreach ($toolMap as $toolName => $toolClass)
		{
			$sanitizedName = ToolNameFormatter::format((string)$toolName);
			if (isset($sanitizedToolMap[$sanitizedName]))
			{
				throw new \UnexpectedValueException(
					sprintf('Duplicate static tool name "%s" after normalization', $sanitizedName),
				);
			}

			$sanitizedToolMap[$sanitizedName] = $toolClass;
		}

		return $sanitizedToolMap;
	}

	/**
	 * @param array<string, class-string> $sanitizedToolMap
	 * @return array<int, string>
	 */
	private function collectDefinitionToolNames(BaseDefinition $instance, array $sanitizedToolMap): array
	{
		$toolNames = array_keys($sanitizedToolMap);
		$seenToolNames = array_fill_keys($toolNames, true);

		if ($instance instanceof ToolProviderDefinitionInterface)
		{
			foreach ($instance->getRegistryToolNames() as $toolName)
			{
				$sanitizedName = ToolNameFormatter::format($toolName);
				if (isset($seenToolNames[$sanitizedName]))
				{
					throw new \UnexpectedValueException(
						sprintf('Duplicate tool name "%s" between static and provider tools', $sanitizedName),
					);
				}

				$toolNames[] = $sanitizedName;
				$seenToolNames[$sanitizedName] = true;
			}
		}

		return $toolNames;
	}

	/**
	 * @return array<string, ModuleDefinitionsDto>
	 */
	public function getDefinitions(): array
	{
		return $this->definitionRegistry;
	}

	public function getDefinition(string $moduleId, string $type, string $definitionName): ?DefinitionDto
	{
		if (!isset($this->definitionRegistry[$moduleId]))
		{
			$this->tracedLogger->debug(
				'Module {moduleId} not found in definition registry',
				[
					'moduleId' => $moduleId,
				],
			);

			return null;
		}

		$definition = $this->definitionRegistry[$moduleId]->getDefinition($type, $definitionName);

		if ($definition === null)
		{
			$this->tracedLogger->debug(
				'Definition {type}.{name} not found in module {moduleId}',
				[
					'type' => $type,
					'name' => $definitionName,
					'moduleId' => $moduleId,
				],
			);
		}

		return $definition;
	}

	private function isValidDefinitionClass(mixed $className, string $baseClass, string $moduleId): bool
	{
		if (!class_exists($className))
		{
			$this->tracedLogger->warning(
				'Definition class {class} not found in module {moduleId}',
				[
					'class' => $className,
					'moduleId' => $moduleId,
				],
			);

			return false;
		}

		if (!is_subclass_of($className, $baseClass))
		{
			$this->tracedLogger->warning(
				'Class {class} in module {moduleId} does not extend {baseClass}',
				[
					'class' => $className,
					'moduleId' => $moduleId,
					'baseClass' => $baseClass,
				],
			);

			return false;
		}

		return true;
	}

	/**
	 * @return array
	 */
	protected function getInstalledModules(): array
	{
		return ModuleManager::getInstalledModules();
	}

	protected function logApplicationException(Throwable $e): void
	{
		$exceptionHandler = Application::getInstance()->getExceptionHandler();
		$exceptionHandler->writeToLog($e);
	}

	private function getModuleUri(BaseDefinition $instance, string $moduleId, array $toolNames): ?string
	{
		if (!empty($toolNames) || $instance instanceof ToolProviderDefinitionInterface)
		{
			return $instance->getUri($moduleId);
		}

		return null;
	}

	protected function loadModule(string $moduleId): bool
	{
		return Loader::includeModule($moduleId);
	}

	protected function getModuleSettings(string $moduleId): mixed
	{
		return Configuration::getInstance($moduleId)->get('aiassistant.marta');
	}

	protected function isBoxPortal(): bool
	{
		return PortalDetails::isBox();
	}

	private function areRequiredModulesLoaded(BaseDefinition $definition): bool
	{
		foreach ($definition->getAdditionalRequiredModules() as $requiredModuleId)
		{
			if (!$this->loadModule($requiredModuleId))
			{
				return false;
			}
		}

		return true;
	}
}
