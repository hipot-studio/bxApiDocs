<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition;

use Bitrix\AiAssistant\Definition\Enum\MetadataType;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Definition\Common\BaseDefinition;
use Bitrix\AiAssistant\Definition\Dto\FilteredDefinitionDto;
use Bitrix\AiAssistant\Definition\Dto\PromptSetupDto;
use Bitrix\Main\Loader;

class DefinitionProvider
{
	public const CONTEXT_ID = 'marta_definition_provider';

	private ?PromptSetupDto $promptSetup = null;

	public function __construct(
		readonly private DefinitionRegistry $registry,
		readonly private TracedLogger $tracedLogger,
	) {
	}

	/**
	 * @return array<string, array<string, FilteredDefinitionDto>>
	 */
	public function getAgents(int $userId): array
	{
		return $this->getByType($userId, MetadataType::Agent->value);
	}

	/**
	 * @return array<string, array<string, FilteredDefinitionDto>>
	 */
	public function getScenarios(int $userId): array
	{
		return $this->getByType($userId, MetadataType::Scenario->value);
	}

	public function getToolSets(int $userId): array
	{
		return $this->getByType($userId, MetadataType::ToolSet->value);
	}

	public function getScenarioClass(string $moduleId, string $scenarioId): ?string
	{
		return $this->getDefinitionClass($moduleId, $scenarioId, MetadataType::Scenario->value);
	}

	public function getAgentClass(string $moduleId, string $agentId): ?string
	{
		return $this->getDefinitionClass($moduleId, $agentId, MetadataType::Agent->value);
	}

	public function getDefinitionClass(string $moduleId, string $definitionId, string $definitionType): ?string
	{
		$moduleDefinitions = $this->registry->getDefinitions()[$moduleId] ?? null;
		if (!$moduleDefinitions)
		{
			$this->tracedLogger->warning(
				'Module {moduleId} not found in definitions',
				[
					'moduleId' => $moduleId,
				],
			);

			return null;
		}

		$definitions = $moduleDefinitions->getDefinitionsByType($definitionType);

		if (empty($definitions[$definitionId]))
		{
			$this->tracedLogger->warning(
				'Definition of type {definitionType} {definitionId} not found in module {moduleId}',
				[
					'definitionType' => $definitionType,
					'definitionId' => $definitionId,
					'moduleId' => $moduleId,
				],
			);

			return null;
		}

		$definition = $definitions[$definitionId];

		return $definition->class;
	}

	/**
	 * @return array<string, array<string, FilteredDefinitionDto>>
	 */
	private function getByType(int $userId, string $type): array
	{
		$result = [];

		foreach ($this->registry->getDefinitions() as $moduleId => $moduleDefinitions)
		{
			try
			{
				$definitions = $moduleDefinitions->getDefinitionsByType($type);
				if (empty($definitions))
				{
					continue;
				}

				if (!$this->loadModule($moduleId))
				{
					continue;
				}

				$result = $this->filterDefinitions(
					$definitions,
					$userId,
					$result,
					$moduleId,
				);
			}
			catch (\Throwable $e)
			{
				$this->tracedLogger->error(
					'Error processing {type} definitions for module {moduleId}',
					[
						'moduleId' => $moduleId,
						'type' => $type,
						'exception' => $e,
					],
				);
			}
		}

		return $result;
	}

	protected function loadModule(string $moduleId): bool
	{
		if (Loader::includeModule($moduleId))
		{
			return true;
		}

		$this->tracedLogger->error(
			'Module {moduleId} not loaded',
			[
				'moduleId' => $moduleId,
			],
		);

		return false;
	}

	/**
	 * @param array<string, object{class: class-string, data: array, uri: string}> $definitions
	 * @param array<string, array<string, FilteredDefinitionDto>> $result
	 * @return array<string, array<string, FilteredDefinitionDto>>
	 */
	protected function filterDefinitions(
		array $definitions,
		int $userId,
		array $result,
		string $moduleId,
	): array {
		foreach ($definitions as $code => $definition)
		{
			try
			{
				$className = $definition->class;

				if (!$this->isValidDefinitionClass($className))
				{
					continue;
				}

				/** @var BaseDefinition $definitionObject */
				$definitionObject = new $className();

				if (!$definitionObject->canList($userId))
				{
					continue;
				}

				$result[$moduleId][$code] = $this->createFilteredDefinitionDto(
					$definitionObject,
					$definition->data,
					$definition->uri,
					$userId,
				);
			}
			catch (\Throwable $e)
			{
				$this->tracedLogger->error(
					'Error processing definition {class} in {moduleId}',
					[
						'moduleId' => $moduleId,
						'class' => $className ?? null,
						'exception' => $e,
					],
				);
			}
		}

		return $result;
	}

	/**
	 * @param class-string $className
	 */
	private function isValidDefinitionClass(string $className): bool
	{
		if (!class_exists($className))
		{
			$this->tracedLogger->warning(
				'Definition {className} not found',
				[
					'className' => $className,
				],
			);

			return false;
		}

		if (!is_subclass_of($className, BaseDefinition::class))
		{
			$this->tracedLogger->warning(
				'Definition {className} does not extend BaseDefinition',
				[
					'className' => $className,
				],
			);

			return false;
		}

		return true;
	}

	private function createFilteredDefinitionDto(
		BaseDefinition $definition,
		array $definitionData,
		?string $definitionUri,
		int $userId,
	): FilteredDefinitionDto {
		if ($definition->canRun($userId))
		{
			$definitionData['systemPrompt'] = $definition->getSystemPromptText($this->promptSetup);
			$definitionData['systemPromptCode'] = $definition->getPromptCode();
		}

		return new FilteredDefinitionDto($definitionData, $definitionUri);
	}

	public function setPromptSetup(?PromptSetupDto $promptSetup): void
	{
		$this->promptSetup = $promptSetup;
	}
}
