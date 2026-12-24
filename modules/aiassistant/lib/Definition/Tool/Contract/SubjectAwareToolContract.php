<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Tool\Contract;

use Bitrix\AiAssistant\Exceptions\McpException;
use Bitrix\AiAssistant\Exceptions\ToolExecutionNotImplementedException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;

/**
 * Parallel hierarchy to {@see ToolContract} for tools that need the per-request signed subject.
 *
 * Same lifecycle (singleton via ServiceLocator) — subject is a per-call argument, not state.
 * Tools that don't need subject keep extending {@see ToolContract} unchanged.
 */
abstract class SubjectAwareToolContract implements ToolInterface
{
	public function __construct(protected readonly TracedLogger $tracedLogger)
	{
	}

	public function getFullDescription(): ToolDescriptionDto
	{
		return new ToolDescriptionDto(
			$this->getName(),
			$this->getDescription(),
			(object)$this->getSchema(),
			$this->getAnnotations(),
		);
	}

	public function getSchema(): array
	{
		$schema = $this->getInputSchema();

		if (empty($schema) || !isset($schema['type']))
		{
			$schema['type'] = 'object';
		}

		return $schema;
	}

	abstract public function canList(int $userId, ?RequestSubjectDto $subject): bool;

	abstract public function canRun(int $userId, ?RequestSubjectDto $subject): bool;

	/**
	 * Tool input arrives as a single associative `$args` rather than via `...$args` spread:
	 * spreading an associative array produces named arguments, which would collide with the
	 * declared `$userId`/`$subject` parameters whenever a tool's input schema has a field of
	 * the same name. Keeping `$args` as one array makes the contract robust for arbitrary
	 * input field names.
	 *
	 * @param array<string, mixed> $args
	 * @return array{type: string, text: string, json?: array}
	 * @throws SystemException
	 */
	public function run(int $userId, ?RequestSubjectDto $subject, array $args = []): array
	{
		$this->tracedLogger->debug('Running tool {toolName} for user {userId}', [
			'toolName' => $this->getName(),
			'userId' => $userId,
		]);

		try
		{
			$structuredResult = $this->executeStructured($userId, $subject, $args);

			return [
				'type' => 'text',
				'text' => Json::encode($structuredResult),
				'json' => $structuredResult,
			];
		}
		catch (ToolExecutionNotImplementedException)
		{
			return [
				'type' => 'text',
				'text' => $this->execute($userId, $subject, $args),
			];
		}
	}

	/**
	 * @param array<string, mixed> $args
	 * @throws McpException
	 */
	protected function executeStructured(int $userId, ?RequestSubjectDto $subject, array $args): array
	{
		throw new ToolExecutionNotImplementedException('Tool must implement either executeStructured or execute method.');
	}

	/**
	 * @param array<string, mixed> $args
	 */
	protected function execute(int $userId, ?RequestSubjectDto $subject, array $args): string
	{
		throw new ToolExecutionNotImplementedException('Tool must implement either executeStructured or execute method.');
	}

	protected function getAnnotations(): ?object
	{
		return null;
	}
}
