<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Filter;

use Bitrix\AiAssistant\Config\ToolSet;

class ToolFilter
{
	public function filterByNames(array $tools, array $specificTools): array
	{
		$filteredTools = [];
		foreach ($tools as $tool)
		{
			$toolName = $this->extractToolName($tool);
			if ($this->matchesAnySpecificTool($toolName, $specificTools))
			{
				$filteredTools[] = $tool;
			}
		}

		return $filteredTools;
	}

	public function matchesToolName(string $toolName, string $specificTool): bool
	{
		return $toolName === $specificTool || str_ends_with($toolName, ToolSet::TOOL_SUFFIX_SEPARATOR . $specificTool);
	}

	public function matchesAnySpecificTool(string $toolName, array $specificTools): bool
	{
		foreach ($specificTools as $specificTool)
		{
			if ($this->matchesToolName($toolName, $specificTool))
			{
				return true;
			}
		}

		return false;
	}

	private function extractToolName($tool): string
	{
		return is_array($tool) ? $tool['name'] : $tool->name;
	}

	public function findModuleAndToolSetByFullToolName(array $modulesToolSets, string $fullToolName): ?array
	{
		$bestMatch = null;
		$longestPrefix = 0;
		
		foreach ($modulesToolSets as $moduleId => $toolSets)
		{
			foreach ($toolSets as $toolSetCode)
			{
				$prefix = $moduleId . ToolSet::TOOL_SUFFIX_SEPARATOR . $toolSetCode . ToolSet::TOOL_SUFFIX_SEPARATOR;
				if (str_starts_with($fullToolName, $prefix) && strlen($prefix) > $longestPrefix)
				{
					$bestMatch = [
						'moduleId' => $moduleId,
						'toolSetCode' => $toolSetCode,
					];
					$longestPrefix = strlen($prefix);
				}
			}
		}
		
		return $bestMatch;
	}

	public function findModuleAndToolSetByToolList(array $modulesToolSets, string $toolName, callable $getToolsCallback): ?array
	{
		foreach ($modulesToolSets as $moduleId => $toolSets)
		{
			foreach ($toolSets as $toolSetCode)
			{
				$tools = $getToolsCallback($moduleId, $toolSetCode);
				
				foreach ($tools as $tool)
				{
					$toolNameFromList = $this->extractToolName($tool);
					if ($toolNameFromList === $toolName)
					{
						return [
							'moduleId' => $moduleId,
							'toolSetCode' => $toolSetCode,
						];
					}
				}
			}
		}
		
		return null;
	}
}
