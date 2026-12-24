<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\ToolSet\Contract;

use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;

interface ToolProviderDefinitionInterface
{
	public function getProviderToolDefinitionsGenerator(
		int $userId,
		?RequestSubjectDto $subject = null,
	): \Generator;

	public function getProviderToolDescription(
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject = null,
	): ?ToolDescriptionDto;

	public function getProviderToolExecutor(
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject = null,
	): ToolContract|SubjectAwareToolContract;

	/**
	 * @return array<int, string>
	 */
	public function getRegistryToolNames(): array;
}
