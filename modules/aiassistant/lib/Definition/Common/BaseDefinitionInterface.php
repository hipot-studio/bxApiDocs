<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Common;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\SystemPromptDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;

interface BaseDefinitionInterface
{
	public function getCode(): string;

	public function getMetadataType(): MetadataType;

	public function getMetadata(): DefinitionMetadataDto;

	public function getSystemPrompt(): ?SystemPromptDto;

	public function getPromptCode(): ?string;

	public function getUsesTools(): UsesToolsDto;

	/**
	 * Returns a list of module IDs this definition depends on.
	 * @return string[]
	 */
	public function getAdditionalRequiredModules(): array;
}
