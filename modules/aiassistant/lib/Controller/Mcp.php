<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Controller\Filter\McpProxyAuthorization;
use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Request\Dto\AuthenticatedUserDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\ContentType;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Loader;
use Bitrix\Main\Request;

class Mcp extends BaseMcp
{
	private TracedLogger $tracedLogger;

	protected function getDefaultPreFilters(): array
	{
		return array_merge(
			parent::getDefaultPreFilters(),
			[
				new McpProxyAuthorization(),
			],
		);
	}

	public function __construct(?Request $request = null)
	{
		parent::__construct($request);
		$this->tracedLogger = ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	public function configureActions(): array
	{
		return [
			'listTools' => [
				'-prefilters' => [
					ContentType::class,
				],
			],
			'index' => [
				'-prefilters' => [
					ContentType::class,
				],
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_GET]),
				],
			],
		];
	}

	public function listToolsAction(AuthenticatedUserDto $authenticatedUser, string $moduleId): array
	{
		return $this->handleListTools($authenticatedUser->id, $moduleId);
	}

	public function indexAction(AuthenticatedUserDto $authenticatedUser): array
	{
		$servers = $this->buildIndexStructure($authenticatedUser->id);

		return ['servers' => $servers];
	}

	/**
	 * Builds the index structure. Tool-level access is checked inside listTools().
	 *
	 * @return array<string, array{url: string, serverInfo: array, instructions?: string, tools: array<int, array{name: string, description: string, annotations?: array<string, bool>}>}>
	 */
	private function buildIndexStructure(int $userId): array
	{
		$servers = [];
		$registry = $this->toolManager->getRegistry();

		foreach ($registry->getDefinitions() as $moduleId => $moduleDefinitions)
		{
			if (!Loader::includeModule($moduleId))
			{
				continue;
			}

			foreach ($moduleDefinitions->getAllDefinitions() as $type => $typeDefinitions)
			{
				foreach ($typeDefinitions as $code => $definition)
				{
					if ($definition->uri === null)
					{
						continue;
					}

					try
					{
						$definitionInstance = ServiceLocator::getInstance()->get($definition->class);
						if (!$definitionInstance->isVisibleInInternalIndex())
						{
							continue;
						}

						$tools = $this->toolManager->listTools(
							$userId,
							$moduleId,
							$type,
							$code,
							$this->getToolRequestSubject(),
						);
					}
					catch (AccessDeniedException)
					{
						// a definition the user cannot run is simply absent from the index, this is not a failure
						continue;
					}
					catch (\Throwable $e)
					{
						$this->tracedLogger->error(
							'Failed to build index for definition {moduleId}/{type}/{code}: {error}',
							[
								'moduleId' => $moduleId,
								'type' => $type,
								'code' => $code,
								'error' => $e->getMessage(),
							],
						);

						continue;
					}

					if (empty($tools))
					{
						continue;
					}

					$serverKey = ltrim($definition->uri, '/');
					$server = [
						'url' => $definition->uri,
						'serverInfo' => [
							'name' => $definition->data['name'] ?? $code,
						],
						'tools' => $this->mapToolsForIndex($tools),
					];

					$instructions = $definition->data['description'] ?? null;
					if ($instructions !== null)
					{
						$server['instructions'] = $instructions;
					}

					if (isset($servers[$serverKey]))
					{
						$this->tracedLogger->warning(
							'Duplicate server key {serverKey} in index: definition {moduleId}/{type}/{code} overwrites existing entry',
							[
								'serverKey' => $serverKey,
								'moduleId' => $moduleId,
								'type' => $type,
								'code' => $code,
							],
						);
					}

					$servers[$serverKey] = $server;
				}
			}
		}

		return $servers;
	}

	public function callToolAction(AuthenticatedUserDto $authenticatedUser, string $moduleId, string $name, array $arguments = []): array
	{
		return $this->handleCallTool($authenticatedUser->id, $moduleId, $name, $arguments);
	}

	protected function onDynamicToolNotFound(string $toolName): void
	{
		$this->analyticsService->sendToolCallStartErrorEvent(
			$toolName,
			'tool_not_found',
			$this->getChatAnalytics(),
		);
	}

	protected function onDynamicModuleNotFound(string $toolName): void
	{
		$this->analyticsService->sendToolCallStartErrorEvent(
			$toolName,
			'module_not_found',
			$this->getChatAnalytics(),
		);
	}

	protected function onToolCallStart(string $toolName): void
	{
		$this->analyticsService->sendToolCallStartSuccessEvent(
			$toolName,
			$this->getChatAnalytics(),
		);
	}

	private function getChatAnalytics(): ?array
	{
		$chatAnalytics = $this->requestSubject?->payload[AnalyticsService::CHAT_ANALYTICS_PARAM] ?? null;

		return is_array($chatAnalytics) ? $chatAnalytics : null;
	}

	/**
	 * @param array<int, \Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto> $tools
	 * @return array<int, array{name: string, description: string, annotations?: array<string, bool>}>
	 */
	private function mapToolsForIndex(array $tools): array
	{
		return array_values(array_map(
			static function ($tool): array {
				$result = [
					'name' => $tool->name,
					'description' => $tool->description,
				];

				if ($tool->annotations !== null)
				{
					$annotations = array_filter(
						(array)$tool->annotations,
						static fn(mixed $value): bool => $value !== null,
					);

					if (!empty($annotations))
					{
						$result['annotations'] = $annotations;
					}
				}

				return $result;
			},
			$tools,
		));
	}
}
