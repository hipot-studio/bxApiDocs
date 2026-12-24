<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition;

use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Exceptions\ArgumentTypeException;
use Bitrix\AiAssistant\Exceptions\ObjectNotFoundException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Definition\Common\BaseDefinition;
use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\AiAssistant\Definition\Tool\ToolNameFormatter;
use Bitrix\AiAssistant\Definition\ToolSet\Contract\ToolProviderDefinitionInterface;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\AiAssistant\Validator\JsonSchemaValidator;
use Bitrix\Main\DI\Exception\CircularDependencyException;
use Bitrix\Main\DI\Exception\ServiceNotFoundException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\SystemException;
use InvalidArgumentException;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;
use TypeError;

class ToolManager
{
	public function __construct(
		private DefinitionRegistry $registry,
		private JsonSchemaValidator $validator,
		private readonly TracedLogger $tracedLogger,
	)
	{
	}

	public function getRegistry(): DefinitionRegistry
	{
		return $this->registry;
	}

	/**
	 * @return array<int, ToolDescriptionDto>
	 * @throws AccessDeniedException
	 * @throws Throwable
	 * @throws ObjectNotFoundException
	 */
	public function listTools(
		int $userId,
		string $moduleId,
		string $type,
		string $definitionName,
		?RequestSubjectDto $subject = null,
	): array
	{
		$this->tracedLogger->debug(
			'Listing tools for user {userId} in module {moduleId} for {type} {definitionName}',
			[
				'userId' => $userId,
				'moduleId' => $moduleId,
				'type' => $type,
				'definitionName' => $definitionName,
			],
		);

		try
		{
			$definition = $this->loadAndValidateDefinition($moduleId, $type, $definitionName, $userId);

			$tools = [];
			foreach ($definition->getToolDefinitions($userId, $subject) as $toolDescription)
			{
				$tools[] = $this->normalizeToolDescription($toolDescription);
			}

			return $tools;
		}
		catch (AccessDeniedException $e)
		{
			// denied access is an expected outcome here, callers may skip the definition silently
			$this->tracedLogger->debug(
				'Access denied for user {userId} in module {moduleId} for {type} {definitionName}: {error}',
				[
					'userId' => $userId,
					'moduleId' => $moduleId,
					'type' => $type,
					'definitionName' => $definitionName,
					'error' => $e->getMessage(),
				],
			);
			throw $e;
		}
		catch (Throwable $e)
		{
			$this->tracedLogger->error(
				'Failed to list tools for user {userId} in module {moduleId} for {type} {definitionName}: {error}',
				[
					'userId' => $userId,
					'moduleId' => $moduleId,
					'type' => $type,
					'definitionName' => $definitionName,
					'error' => $e->getMessage(),
				],
			);
			throw $e;
		}
	}

	/**
	 * @throws AccessDeniedException
	 * @throws Throwable
	 * @throws ObjectNotFoundException
	 */
	public function getTool(
		int $userId,
		string $moduleId,
		string $type,
		string $definitionName,
		string $toolName,
		?RequestSubjectDto $subject = null,
	): ?ToolDescriptionDto
	{
		$this->tracedLogger->debug(
			'Getting tool {toolName} for user {userId} in module {moduleId} for {type} {definitionName}',
			[
				'toolName' => $toolName,
				'userId' => $userId,
				'moduleId' => $moduleId,
				'type' => $type,
				'definitionName' => $definitionName,
			],
		);

		try
		{
			$definition = $this->loadAndValidateDefinition($moduleId, $type, $definitionName, $userId);
			$normalizedToolName = ToolNameFormatter::format($toolName);

			if ($definition instanceof ToolProviderDefinitionInterface)
			{
				$providerTool = $definition->getProviderToolDescription($normalizedToolName, $userId, $subject);
				if ($providerTool !== null)
				{
					return $this->normalizeToolDescription($providerTool, $normalizedToolName);
				}
			}

			foreach ($definition->getToolDefinitionsGenerator($userId, $subject) as $toolDescription)
			{
				/** @var ToolDescriptionDto $toolDescription */
				$formattedName = ToolNameFormatter::format($toolDescription->name);
				if ($formattedName === $normalizedToolName)
				{
					return $this->normalizeToolDescription($toolDescription, $formattedName);
				}
			}

			return null;
		}
		catch (AccessDeniedException $e)
		{
			// denied access is an expected outcome here, callers may skip the definition silently
			$this->tracedLogger->debug(
				'Access denied for tool {toolName} for user {userId}: {error}',
				[
					'toolName' => $toolName,
					'userId' => $userId,
					'error' => $e->getMessage(),
				],
			);
			throw $e;
		}
		catch (Throwable $e)
		{
			$this->tracedLogger->error(
				'Failed to get tool {toolName} for user {userId}: {error}',
				[
					'toolName' => $toolName,
					'userId' => $userId,
					'error' => $e->getMessage(),
				],
			);
			throw $e;
		}
	}

	/**
	 * @return array{type: string, text: string, json?: array}
	 * @throws ObjectNotFoundException
	 * @throws AccessDeniedException
	 * @throws ArgumentTypeException
	 * @throws SystemException
	 * @throws Throwable
	 *
	 * @throws LoaderException
	 */
	public function callTool(
		int $userId,
		string $type,
		string $moduleId,
		string $definitionName,
		string $toolName,
		array $args,
		?RequestSubjectDto $subject = null,
		?callable $beforeRun = null,
	): array
	{
		$this->tracedLogger->debug(
			'Calling tool {toolName} for user {userId} in module {moduleId} for {type} {definitionName}',
			[
				'toolName' => $toolName,
				'userId' => $userId,
				'moduleId' => $moduleId,
				'type' => $type,
				'definitionName' => $definitionName,
			],
		);

		try
		{
			$definitionObject = $this->loadAndValidateDefinition($moduleId, $type, $definitionName, $userId);
			$normalizedToolName = ToolNameFormatter::format($toolName);

			if ($definitionObject instanceof ToolProviderDefinitionInterface)
			{
				$providerToolDescription = $definitionObject->getProviderToolDescription($normalizedToolName, $userId, $subject);
				if ($providerToolDescription !== null)
				{
					$tool = $this->validateToolInstance(
						$definitionObject->getProviderToolExecutor($normalizedToolName, $userId, $subject),
						$normalizedToolName,
						$userId,
						$subject,
					);
					$this->validateToolInput($tool, $args);
					if ($beforeRun !== null)
					{
						$beforeRun();
					}

					if ($tool instanceof SubjectAwareToolContract)
					{
						return $tool->run($userId, $subject, $args);
					}

					return $tool->run($userId, ...$args);
				}
			}

			$definition = $this->registry->getDefinition($moduleId, $type, $definitionName);
			$className = $definition->tools[$normalizedToolName] ?? null;

			if (!$className || !class_exists($className))
			{
				throw new ObjectNotFoundException("Tool $normalizedToolName not found");
			}

			$tool = $this->createAndValidateTool($className, $normalizedToolName, $userId, $subject);
			$this->validateToolInput($tool, $args);
			if ($beforeRun !== null)
			{
				$beforeRun();
			}

			if ($tool instanceof SubjectAwareToolContract)
			{
				// Pass associative $args as a single array — spreading would convert string
				// keys to named arguments and collide with the declared $userId/$subject
				// parameters when a tool's input schema has a field of the same name.
				return $tool->run($userId, $subject, $args);
			}

			return $tool->run($userId, ...$args);
		}
		catch (AccessDeniedException $e)
		{
			// denied access is an expected outcome here, callers may skip the definition silently
			$this->tracedLogger->debug(
				'Access denied for tool {toolName} for user {userId}: {error}',
				[
					'toolName' => $toolName,
					'userId' => $userId,
					'error' => $e->getMessage(),
				],
			);
			throw $e;
		}
		catch (Throwable $e)
		{
			$this->tracedLogger->error(
				'Failed to call tool {toolName} for user {userId}: {error}',
				[
					'toolName' => $toolName,
					'userId' => $userId,
					'error' => $e->getMessage(),
				],
			);
			throw $e;
		}
	}

	/**
	 * @throws ObjectNotFoundException
	 * @throws AccessDeniedException
	 * @throws SystemException
	 * @throws LoaderException
	 */
	private function loadAndValidateDefinition(
		string $moduleId,
		string $type,
		string $definitionName,
		int $userId,
	): BaseDefinition
	{
		if (!$this->loadModule($moduleId))
		{
			throw new ObjectNotFoundException("Module $moduleId can't be included");
		}

		$definition = $this->getValidatedDefinition($moduleId, $type, $definitionName, $userId);
		$definition->loadAdditionalRequiredModules();

		return $definition;
	}

	/**
	 * @throws ObjectNotFoundException
	 * @throws AccessDeniedException
	 */
	private function getValidatedDefinition(
		string $moduleId,
		string $type,
		string $definitionName,
		int $userId,
	): BaseDefinition
	{
		$definition = $this->registry->getDefinition($moduleId, $type, $definitionName);

		if (!$definition || !class_exists($definition->class) || !is_subclass_of($definition->class, BaseDefinition::class))
		{
			throw new ObjectNotFoundException("$definitionName $type not found in module $moduleId");
		}

		/** @var BaseDefinition $definitionObject */
		$definitionObject = new $definition->class();

		if (!$definitionObject->canRun($userId))
		{
			throw new AccessDeniedException("Cannot use $type $definitionName");
		}

		return $definitionObject;
	}

	/**
	 * @throws AccessDeniedException
	 * @throws ArgumentTypeException
	 * @throws CircularDependencyException
	 * @throws ServiceNotFoundException
	 * @throws NotFoundExceptionInterface
	 */
	private function createAndValidateTool(
		string $className,
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject,
	): ToolContract|SubjectAwareToolContract
	{
		try
		{
			$tool = ServiceLocator::getInstance()->get($className);
		}
		catch (\Bitrix\Main\ObjectNotFoundException $exception)
		{
			throw new ObjectNotFoundException("Tool $toolName not found: " . $exception->getMessage());
		}

		if ($tool instanceof SubjectAwareToolContract)
		{
			if (!$tool->canRun($userId, $subject))
			{
				throw new AccessDeniedException("Cannot run tool $toolName");
			}

			return $tool;
		}

		if ($tool instanceof ToolContract)
		{
			if (!$tool->canRun($userId))
			{
				throw new AccessDeniedException("Cannot run tool $toolName");
			}

			return $tool;
		}

		throw new ArgumentTypeException("Invalid tool $toolName implementation");
	}

	private function validateToolInstance(
		mixed $tool,
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject,
	): ToolContract|SubjectAwareToolContract
	{
		if ($tool instanceof SubjectAwareToolContract)
		{
			if (!$tool->canRun($userId, $subject))
			{
				throw new AccessDeniedException("Cannot run tool $toolName");
			}

			return $tool;
		}

		if ($tool instanceof ToolContract)
		{
			if (!$tool->canRun($userId))
			{
				throw new AccessDeniedException("Cannot run tool $toolName");
			}

			return $tool;
		}

		throw new ArgumentTypeException("Invalid tool $toolName implementation");
	}

	/**
	 * @throws SystemException
	 */
	private function validateToolInput(ToolContract|SubjectAwareToolContract $tool, array $arguments): void
	{
		try
		{
			$this->validator->validate($arguments, $tool->getSchema());
		}
		catch (TypeError|InvalidArgumentException $e)
		{
			$this->tracedLogger->error(
				'Invalid input for tool {toolName}: {error}',
				[
					'toolName' => $tool->getName(),
					'error' => $e->getMessage(),
				],
			);
			throw new ValidationException(
				message: 'Invalid tool input: ' . $e->getMessage(),
				previous: $e,
			);
		}
		catch (Throwable $e)
		{
			$this->tracedLogger->error(
				'Validation error for tool {toolName}: {error}',
				[
					'toolName' => $tool->getName(),
					'error' => $e->getMessage(),
				],
			);
			throw new ValidationException(
				message: 'Tool validation error',
				previous: $e,
			);
		}
	}

	/**
	 * @param string $moduleId
	 * @return bool
	 * @throws LoaderException
	 */
	protected function loadModule(string $moduleId): bool
	{
		return Loader::includeModule($moduleId);
	}

	private function normalizeToolDescription(
		ToolDescriptionDto $toolDescription,
		?string $formattedName = null,
	): ToolDescriptionDto
	{
		return new ToolDescriptionDto(
			$formattedName ?? ToolNameFormatter::format($toolDescription->name),
			$toolDescription->description,
			$toolDescription->inputSchema,
			$toolDescription->annotations,
		);
	}
}
