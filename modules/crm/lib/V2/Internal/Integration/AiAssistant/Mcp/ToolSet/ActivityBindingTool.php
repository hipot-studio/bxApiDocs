<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\Rest\V3\Mcp\Schema\ToolInputSchema;

final class ActivityBindingTool extends SubjectAwareToolContract
{
	public function __construct(
		private readonly SubjectAwareToolContract $delegate,
		private readonly ToolDescriptionDto $description,
	)
	{
		// The delegate owns the complete execution lifecycle, including its traced logger.
	}

	public function getName(): string
	{
		return $this->description->name;
	}

	public function getDescription(): string
	{
		return $this->description->description;
	}

	public function getFullDescription(): ToolDescriptionDto
	{
		return $this->description;
	}

	public function getInputSchema(): array
	{
		return $this->description->inputSchema instanceof ToolInputSchema
			? $this->description->inputSchema->toArray()
			: (array)$this->description->inputSchema
		;
	}

	public function canList(int $userId, ?RequestSubjectDto $subject): bool
	{
		return $this->delegate->canList($userId, $subject);
	}

	public function canRun(int $userId, ?RequestSubjectDto $subject): bool
	{
		return $this->delegate->canRun($userId, $subject);
	}

	public function run(int $userId, ?RequestSubjectDto $subject, array $args = []): array
	{
		return $this->delegate->run($userId, $subject, $args);
	}
}
