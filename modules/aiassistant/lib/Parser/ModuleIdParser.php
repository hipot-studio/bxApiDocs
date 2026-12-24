<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Parser;

use Bitrix\AiAssistant\Config\ToolSet;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;

class ModuleIdParser
{
	public function isDynamic(string $moduleId): bool
	{
		return str_starts_with($moduleId, ToolSet::DYNAMIC_PREFIX);
	}

	public function extractToolsetNames(string $moduleId): string
	{
		return substr($moduleId, strlen(ToolSet::DYNAMIC_PREFIX));
	}

	public function expandShort(string $moduleId): string
	{
		$parts = explode('.', $moduleId);
		if (count($parts) === ToolSet::TOOLSET_PART_COUNT)
		{
			return $moduleId;
		}

		if (count($parts) === ToolSet::TOOL_PART_COUNT)
		{
			return $parts[0] . '.' . MetadataType::ToolSet->value . '.' . $parts[1];
		}

		return $moduleId;
	}

	public function parseModuleId(string $fullModuleId): ?array
	{
		$parts = explode('.', $fullModuleId);
		if (count($parts) !== 3)
		{
			return null;
		}

		return [
			'moduleId' => $parts[0],
			'type' => $parts[1],
			'definitionName' => $parts[2],
		];
	}

	public function hasSpecificTools(string $moduleId): bool
	{
		return str_contains($moduleId, ToolSet::TOOL_SEPARATOR);
	}

	public function parseSpecificTools(string $moduleId): array
	{
		$parts = explode(ToolSet::TOOL_SEPARATOR, $moduleId);

		return [
			'toolSetId' => $parts[0],
			'specificTools' => array_slice($parts, 1),
		];
	}

	public function splitModuleIds(string $moduleIds): array
	{
		return explode(ToolSet::MODULE_SEPARATOR, $moduleIds);
	}

	public function parseDynamicToolFromUri(string $uri): array
	{
		$result = [];

		$parts = explode(ToolSet::MODULE_SEPARATOR, $uri);
		
		foreach ($parts as $part)
		{
			if (str_contains($part, ToolSet::TOOL_SEPARATOR))
			{
				$toolsetAndTools = explode(ToolSet::TOOL_SEPARATOR, $part, 2);
				$toolsetId = $toolsetAndTools[0];
			}
			else
			{
				$toolsetId = $part;
			}

			$toolsetParts = explode('.', $toolsetId, 2);
			if (count($toolsetParts) === 2)
			{
				$moduleId = $toolsetParts[0];
				$toolSetCode = $toolsetParts[1];
				if (!isset($result[$moduleId]))
				{
					$result[$moduleId] = [];
				}

				$result[$moduleId][] = $toolSetCode;
			}
		}
		
		return $result;
	}
}
