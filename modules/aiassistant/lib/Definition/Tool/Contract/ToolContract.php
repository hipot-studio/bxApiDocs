<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Tool\Contract;

use Bitrix\AiAssistant\Exceptions\McpException;
use Bitrix\AiAssistant\Exceptions\ToolExecutionNotImplementedException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;

abstract class ToolContract implements ToolInterface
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

	abstract public function canList(int $userId): bool;

	abstract public function canRun(int $userId): bool;

	/**
	 * @return array{type: string, text: string, json?: array}
	 * @throws SystemException
	 */
	public function run(int $userId, ...$args): array
	{
		$this->tracedLogger->debug('Running tool {toolName} for user {userId}', [
			'toolName' => $this->getName(),
			'userId' => $userId,
		]);

		try
		{
			$structuredResult = $this->executeStructured($userId, ...$args);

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
				'text' => $this->execute($userId, ...$args),
			];
		}
	}

	/**
	 * @param int $userId
	 * @param ...$args
	 * @return array|null
	 * @throws McpException
	 */
	protected function executeStructured(int $userId, ...$args): array
	{
		throw new ToolExecutionNotImplementedException('Tool must implement either executeStructured or execute method.');
	}

	protected function execute(int $userId, ...$args): string
	{
		throw new ToolExecutionNotImplementedException('Tool must implement either executeStructured or execute method.');
	}

	protected function getAnnotations(): ?object
	{
		return null;
	}
}
