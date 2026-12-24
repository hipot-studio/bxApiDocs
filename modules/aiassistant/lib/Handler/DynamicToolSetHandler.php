<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Handler;

use Bitrix\AiAssistant\Definition\ToolManager;
use Bitrix\AiAssistant\Filter\ToolFilter;
use Bitrix\AiAssistant\Parser\ModuleIdParser;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;

class DynamicToolSetHandler
{
	public function __construct(
		private ModuleIdParser $parser,
		private ToolFilter $filter,
		private ToolManager $toolManager,
		private \Closure $executeToolManagerAction,
	)
	{
	}

	public function listTools(int $userId, string $moduleIds, ?RequestSubjectDto $subject = null): array
	{
		$moduleIdList = $this->parser->splitModuleIds($moduleIds);
		$allTools = [];

		foreach ($moduleIdList as $moduleId)
		{
			$tools = $this->getToolsFromModuleId($userId, $moduleId, $subject);
			foreach ($tools as $tool)
			{
				$allTools[$tool->name] ??= $tool;
			}
		}

		return array_values($allTools);
	}

	private function getToolsFromModuleId(int $userId, string $moduleId, ?RequestSubjectDto $subject): array
	{
		if ($this->parser->hasSpecificTools($moduleId))
		{
			return $this->getSpecificToolsFromModuleId($userId, $moduleId, $subject);
		}

		$fullModuleId = $this->parser->expandShort($moduleId);
		$parsedId = $this->parser->parseModuleId($fullModuleId);
		if ($parsedId === null)
		{
			return [];
		}

		return ($this->executeToolManagerAction)(function () use ($userId, $parsedId, $subject) {
			return $this->toolManager->listTools(
				$userId,
				$parsedId['moduleId'],
				$parsedId['type'],
				$parsedId['definitionName'],
				$subject,
			);
		});
	}

	private function getSpecificToolsFromModuleId(int $userId, string $moduleId, ?RequestSubjectDto $subject): array
	{
		$parsed = $this->parser->parseSpecificTools($moduleId);
		$toolSetId = $parsed['toolSetId'];
		$specificTools = $parsed['specificTools'];
		$fullModuleId = $this->parser->expandShort($toolSetId);
		$parsedId = $this->parser->parseModuleId($fullModuleId);
		if ($parsedId === null)
		{
			return [];
		}

		$allTools = ($this->executeToolManagerAction)(function () use ($userId, $parsedId, $subject) {
			return $this->toolManager->listTools(
				$userId,
				$parsedId['moduleId'],
				$parsedId['type'],
				$parsedId['definitionName'],
				$subject,
			);
		});

		return $this->filter->filterByNames($allTools, $specificTools);
	}
}
