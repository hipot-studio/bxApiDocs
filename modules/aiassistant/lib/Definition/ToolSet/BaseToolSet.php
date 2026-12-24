<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\ToolSet;

use Bitrix\AiAssistant\Definition\Common\BaseDefinition;
use Bitrix\AiAssistant\Definition\Dto\SystemPromptDto;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;

abstract class BaseToolSet extends BaseDefinition
{
	public function canList(int $userId): bool
	{
		return true; // Everyone can list tool sets
	}

	public function canRun(int $userId): bool
	{
		return true; // Everyone can run tool sets
	}

	public function getMetadataType(): MetadataType
	{
		return MetadataType::ToolSet;
	}

	public function getSystemPrompt(): ?SystemPromptDto
	{
		return null;
	}

	// No product group declared: the tool set is not published to the external MCP catalog by itself.
	public function getProductGroup(): ?ProductGroup
	{
		return null;
	}
}
