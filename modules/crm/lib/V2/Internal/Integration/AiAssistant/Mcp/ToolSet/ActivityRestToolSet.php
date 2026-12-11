<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;

final class ActivityRestToolSet extends AbstractRestToolSet
{
	public function getProviderToolDefinitionsGenerator(
		int $userId,
		?RequestSubjectDto $subject = null,
	): \Generator
	{
		$adapter = new ActivityBindingSchemaAdapter();
		foreach (parent::getProviderToolDefinitionsGenerator($userId, $subject) as $description)
		{
			yield $adapter->adapt($description);
		}
	}

	public function getProviderToolDescription(
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject = null,
	): ?ToolDescriptionDto
	{
		$description = parent::getProviderToolDescription($toolName, $userId, $subject);

		return $description === null ? null : (new ActivityBindingSchemaAdapter())->adapt($description);
	}

	public function getProviderToolExecutor(
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject = null,
	): ToolContract|SubjectAwareToolContract
	{
		$executor = parent::getProviderToolExecutor($toolName, $userId, $subject);
		$description = $executor->getFullDescription();
		$adapted = (new ActivityBindingSchemaAdapter())->adapt($description);

		return $adapted === $description ? $executor : new ActivityBindingTool($executor, $adapted);
	}

	public function getCode(): string
	{
		return 'crm_rest_v3_activity';
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'CRM activities',
			'Read, delete, complete, and uncomplete CRM activities, manage the CRM items they are bound to,'
				. ' and inspect their field definitions.',
		);
	}
}
