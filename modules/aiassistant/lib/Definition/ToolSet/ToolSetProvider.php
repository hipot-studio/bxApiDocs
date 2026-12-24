<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\ToolSet;

use Bitrix\AiAssistant\Config\ToolSet;
use Bitrix\AiAssistant\Definition\DefinitionProvider;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;
use Bitrix\AiAssistant\Exceptions\ObjectNotFoundException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\Validator\ToolSetValidator;
use Bitrix\Main\DI\ServiceLocator;

class ToolSetProvider
{
	private const DYNAMIC_TOOLSET_URI_PREFIX = '/aiassistant/dynamic_tool_set/';

	private DefinitionProvider $definitionProvider;
	private ToolSetValidator $validator;

	public function __construct()
	{
		$this->definitionProvider = ServiceLocator::getInstance()->get(DefinitionProvider::class);
		$this->validator = ServiceLocator::getInstance()->get(ToolSetValidator::class);
	}

	public function getToolSets(int $userId): array
	{
		return $this->definitionProvider->getToolSets($userId);
	}

	public function getToolSet(int $userId, string $moduleId, string $code): array
	{
		$this->validateAndGetValidToolSetIdParts("{$moduleId}.{$code}");

		$toolSets = $this->definitionProvider->getToolSets($userId);

		if (!isset($toolSets[$moduleId][$code]))
		{
			throw new ObjectNotFoundException("ToolSet {$code} not found in module {$moduleId}");
		}

		$definitionClass = $this->definitionProvider->getDefinitionClass($moduleId, $code, MetadataType::ToolSet->value);
		if (!$definitionClass)
		{
			throw new ObjectNotFoundException("ToolSet {$code} class not found in module {$moduleId}");
		}

		/** @var \Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet $toolSet */
		$toolSet = new $definitionClass();
		$toolSet->loadAdditionalRequiredModules();

		return $toolSet->getFullDescription($userId);
	}

	public function buildUri(int $userId, array $toolSetIds): array
	{
		$toolSets = $this->definitionProvider->getToolSets($userId);
		$groupedConfig = $this->groupToolSetsAndTools($toolSetIds, $toolSets);

		$encodedConfig = $this->buildEncodedConfig($groupedConfig);
		$uri = self::DYNAMIC_TOOLSET_URI_PREFIX . rawurlencode($encodedConfig);

		return [
			'uri' => $uri,
			'toolSetIds' => $groupedConfig['toolSets'],
		];
	}

	private function validateAndGetValidToolSetIdParts(string $toolSetId): array
	{
		return $this->validator->validateToolSetId($toolSetId);
	}

	private function groupToolSetsAndTools(array $toolSetIds, array $availableToolSets): array
	{
		$toolSets = [];
		$tools = [];

		foreach ($toolSetIds as $item)
		{
			$parts = explode('.', $item);
			
			if (count($parts) === 2)
			{
				[$moduleId, $toolSetCode] = $this->validateAndGetValidToolSetIdParts($item);
				
				if (!isset($availableToolSets[$moduleId][$toolSetCode]))
				{
					throw new ObjectNotFoundException("ToolSet {$toolSetCode} not found in module {$moduleId}");
				}
				
				$toolSets[] = $item;
			}
			elseif (count($parts) === 3)
			{
				[$moduleId, $toolSetCode, $toolName] = $parts;
				$this->validateToolId($item);
				
				if (!isset($availableToolSets[$moduleId][$toolSetCode]))
				{
					throw new ObjectNotFoundException("ToolSet {$toolSetCode} not found in module {$moduleId}");
				}
				
				$toolSetKey = "{$moduleId}.{$toolSetCode}";
				if (!isset($tools[$toolSetKey]))
				{
					$tools[$toolSetKey] = [];
				}
				$tools[$toolSetKey][] = $toolName;
			}
			else
			{
				throw new ValidationException("Invalid format: {$item}. Expected 'moduleId.toolSetCode' or 'moduleId.toolSetCode.toolName'");
			}
		}

		$toolSets = array_unique($toolSets);
		sort($toolSets);
		
		foreach ($tools as $toolSetKey => $toolList)
		{
			$tools[$toolSetKey] = array_unique($toolList);
			sort($tools[$toolSetKey]);
		}

		return [
			'toolSets' => $toolSets,
			'tools' => $tools,
		];
	}

	private function buildEncodedConfig(array $groupedConfig): string
	{
		$configParts = [];

		foreach ($groupedConfig['toolSets'] as $toolSet)
		{
			$configParts[] = $toolSet;
		}

		foreach ($groupedConfig['tools'] as $toolSetKey => $toolNames)
		{
			$toolSetPart = $toolSetKey . ToolSet::TOOL_SEPARATOR . implode(ToolSet::TOOL_SEPARATOR, $toolNames);
			$configParts[] = $toolSetPart;
		}
		
		return implode(ToolSet::MODULE_SEPARATOR, $configParts);
	}

	private function validateToolId(string $toolId): void
	{
		$this->validator->validateToolId($toolId);
	}
}
