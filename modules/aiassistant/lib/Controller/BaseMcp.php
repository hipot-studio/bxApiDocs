<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Definition\Enum\MetadataType;
use Bitrix\AiAssistant\Definition\ToolManager;
use Bitrix\AiAssistant\Exceptions\DefinitionException;
use Bitrix\AiAssistant\Exceptions\ObjectNotFoundException;
use Bitrix\AiAssistant\Filter\ToolFilter;
use Bitrix\AiAssistant\Handler\DynamicToolSetHandler;
use Bitrix\AiAssistant\Parser\ModuleIdParser;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\ContentType;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Error;
use Bitrix\Main\Request;

/**
 * Base controller that contains common MCP logic.
 */
abstract class BaseMcp extends JsonController implements SubjectAwareController
{
	protected ToolManager $toolManager;
	protected AnalyticsService $analyticsService;
	protected ModuleIdParser $parser;
	protected ToolFilter $filter;
	protected DynamicToolSetHandler $dynamicHandler;
	protected ?RequestSubjectDto $requestSubject = null;

	public function __construct(?Request $request = null)
	{
		parent::__construct($request);
		$this->toolManager = ServiceLocator::getInstance()->get(ToolManager::class);
		$this->analyticsService = ServiceLocator::getInstance()->get(AnalyticsService::class);
		$this->parser = ServiceLocator::getInstance()->get(ModuleIdParser::class);
		$this->filter = ServiceLocator::getInstance()->get(ToolFilter::class);
		$this->dynamicHandler = $this->getDynamicHandler();
	}

	protected function getDynamicHandler(): DynamicToolSetHandler
	{
		return new DynamicToolSetHandler(
			$this->parser,
			$this->filter,
			$this->toolManager,
			function ($callback) { return $this->executeToolManagerAction($callback, true); },
		);
	}

	public function setRequestSubject(?RequestSubjectDto $subject): void
	{
		$this->requestSubject = $subject;
	}

	protected function getToolRequestSubject(): ?RequestSubjectDto
	{
		if ($this->requestSubject === null)
		{
			return null;
		}

		return $this->requestSubject->withoutPayloadKey(AnalyticsService::CHAT_ANALYTICS_PARAM);
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			new ContentType([ContentType::JSON]),
			new CloseSession(),
		];
	}

	protected function handleListTools(int $userId, string $moduleId): array
	{
		if ($this->parser->isDynamic($moduleId))
		{
			return $this->dynamicHandler->listTools(
				$userId,
				$this->parser->extractToolsetNames($moduleId),
				$this->getToolRequestSubject(),
			);
		}

		$parsedId = $this->parseModuleId($moduleId);
		if ($parsedId === null)
		{
			return [];
		}

		return $this->executeToolManagerAction(function () use ($userId, $parsedId) {
			return $this->toolManager->listTools(
				$userId,
				$parsedId['moduleId'],
				$parsedId['type'],
				$parsedId['definitionName'],
				$this->getToolRequestSubject(),
			);
		});
	}

	protected function handleCallTool(int $userId, string $moduleId, string $name, array $arguments = []): array
	{
		if ($this->parser->isDynamic($moduleId))
		{
			$resolved = $this->resolveDynamicCall($userId, $moduleId, $name);
			if ($resolved === null)
			{
				return [];
			}

			[$moduleId, $name] = $resolved;
		}

		$this->onToolCallStart($name);

		$parsedId = $this->parseModuleId($moduleId);
		if ($parsedId === null)
		{
			return [];
		}

		return $this->executeToolManagerAction(function () use ($userId, $parsedId, $name, $arguments) {
			return $this->toolManager->callTool(
				$userId,
				$parsedId['type'],
				$parsedId['moduleId'],
				$parsedId['definitionName'],
				$name,
				$arguments,
				$this->getToolRequestSubject(),
			);
		});
	}

	/**
	 * Maps a dynamic moduleId and a flat tool name onto the concrete toolset that owns the tool.
	 *
	 * @return array{0: string, 1: string}|null Pair of concrete moduleId and short tool name, null on failure
	 */
	protected function resolveDynamicCall(int $userId, string $moduleId, string $name): ?array
	{
		$toolsetNames = $this->parser->extractToolsetNames($moduleId);
		$availableTools = $this->dynamicHandler->listTools($userId, $toolsetNames, $this->getToolRequestSubject());

		$isAvailable = false;
		foreach ($availableTools as $tool)
		{
			if ($tool->name === $name)
			{
				$isAvailable = true;

				break;
			}
		}

		if (!$isAvailable)
		{
			$this->addError(new Error('Tool not found in dynamic toolset', 400));
			$this->onDynamicToolNotFound($name);

			return null;
		}

		$modules = $this->parser->parseDynamicToolFromUri($toolsetNames);
		$moduleAndToolset = $this->filter->findModuleAndToolSetByToolList(
			$modules,
			$name,
			function (string $moduleIdForSearch, string $toolSetCode) use ($userId) {
				return $this->executeToolManagerAction(function () use ($userId, $moduleIdForSearch, $toolSetCode) {
					return $this->toolManager->listTools(
						$userId,
						$moduleIdForSearch,
						MetadataType::ToolSet->value,
						$toolSetCode,
						$this->getToolRequestSubject(),
					);
				});
			},
		);

		if (!$moduleAndToolset)
		{
			$this->addError(new Error('Module and toolset not found', 400));
			$this->onDynamicModuleNotFound($name);

			return null;
		}

		$prefix = $moduleAndToolset['moduleId'] . '_' . $moduleAndToolset['toolSetCode'] . '_';

		return [
			sprintf(
				'%s.%s.%s',
				$moduleAndToolset['moduleId'],
				MetadataType::ToolSet->value,
				$moduleAndToolset['toolSetCode'],
			),
			str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name,
		];
	}

	protected function onToolCallStart(string $toolName): void
	{
	}

	protected function onDynamicToolNotFound(string $toolName): void
	{
	}

	protected function onDynamicModuleNotFound(string $toolName): void
	{
	}

	protected function parseModuleId(string $fullModuleId): ?array
	{
		$parts = explode('.', $fullModuleId, 3);
		if (count($parts) !== 3)
		{
			$this->errorCollection[] = new Error(
				"Invalid moduleId format. Expected 'module.type.definition'.",
				400,
			);

			return null;
		}

		return [
			'moduleId' => $parts[0],
			'type' => $parts[1],
			'definitionName' => $parts[2],
		];
	}

	protected function executeToolManagerAction(callable $action, bool $ignoreUnavailableDefinition = false): array
	{
		try
		{
			return $action();
		}
		catch (DefinitionException $e)
		{
			if ($ignoreUnavailableDefinition && $e instanceof ObjectNotFoundException)
			{
				return [];
			}

			$this->errorCollection[] = new Error(
				$e->getMessage(),
				$e->getCode(),
				[
					'exceptionClass' => $e::class,
				],
			);

			return [];
		}
	}
}
