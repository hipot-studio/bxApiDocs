<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Dto\MartaMcpServerDto;
use Bitrix\AiAssistant\Core\Enum\McpServerType;
use Bitrix\AiAssistant\Core\Helper\GuestUserHelper;
use Bitrix\AiAssistant\Definition\ToolSet\ToolSetProvider;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\Context\ContextProvider;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Loader;
use Bitrix\Rag\Public\Service\AuthPublicService;
use Bitrix\Rag\Public\Service\KnowledgeBasePublicService;

/**
 * Service for building MCP server configurations
 * Provides independent methods for building different types of MCP servers
 */
class McpServerBuilder
{
	public function __construct(
		private readonly RequestSignerService $requestSignerService
	)
	{
	}


	/**
	 * Build internal toolset server configuration
	 *
	 * @param int $userId User identifier
	 * @param array $tools List of tool identifiers to include in internal toolset
	 * @param string|null $authToken Pre-signed Bearer token; if null falls back to legacy sign($userId)
	 * @return MartaMcpServerDto|null Returns null when MCP is not allowed for the user, for an empty tools array or if URI build fails
	 */
	public function buildInternalToolsetServer(int $userId, array $tools, ?string $authToken = null): ?MartaMcpServerDto
	{
		if (empty($tools))
		{
			return null;
		}

		if (!$this->isMcpAllowed($userId))
		{
			return null;
		}

		$toolsetConfig = $this->getToolSetProvider()->buildUri($userId, $tools);

		if (empty($toolsetConfig['uri']))
		{
			$this->getTracedLogger()->warning('Failed to build toolset URI for user {userId}', ['userId' => $userId]);
			return null;
		}

		return MartaMcpServerDto::createWithBearerToken(
			uri: $this->getHostUrl() . $toolsetConfig['uri'],
			token: $authToken ?? $this->requestSignerService->sign($userId),
			type: McpServerType::Internal,
			name: 'Internal Toolset',
			transport: 'sse',
		);
	}

	/**
	 * Build list of external MCP servers with authorization
	 *
	 * @param int $userId User identifier
	 * @param array $mcpExternalAuthIds List of MCP authorization IDs
	 * @return array<MartaMcpServerDto> List of MCP server DTOs
	 */
	public function buildExternalServerList(int $userId, array $mcpExternalAuthIds): array
	{
		$servers = [];

		foreach ($mcpExternalAuthIds as $authId)
		{
			$serverDto = $this->buildExternalServer($userId, $authId);
			if ($serverDto !== null)
			{
				$servers[] = $serverDto;
			}
		}

		return $servers;
	}

	/**
	 * Build single external MCP server DTO from authorization context
	 *
	 * @param int $userId User identifier
	 * @param ?int $authId MCP authorization ID
	 * @return MartaMcpServerDto|null Returns null when MCP is not allowed for the user, if context is invalid or server creation fails
	 */
	public function buildExternalServer(int $userId, ?int $authId): ?MartaMcpServerDto
	{
		// no authorization selected means no server at all, so the user type is not worth reading
		if ($authId !== null && !$this->isMcpAllowed($userId))
		{
			return null;
		}

		$context = $this->getContextProvider()->getSelectedAuthInfo($userId, $authId);

		if (!$this->isValidContext($context))
		{
			$this->getTracedLogger()->debug(
				'Skipping MCP server for auth {authId}: invalid or unauthorized context',
				['authId' => $authId, 'userId' => $userId]
			);
			return null;
		}

		$serverDto = $this->createMcpServerDto($context);

		if ($serverDto === null)
		{
			$this->getTracedLogger()->warning(
				'Failed to create MCP server DTO for auth type {authType} with auth id {authId}',
				[
					'authType' => $context->server->authType->value,
					'authId' => $authId,
				]
			);
		}

		return $serverDto;
	}

	/**
	 * Build list of Ragnarok knowledge base servers
	 *
	 * @param array $knowledgeBaseIds List of knowledge base IDs
	 * @return array<MartaMcpServerDto> List of Ragnarok server DTOs
	 */
	public function buildRagnarokServers(array $knowledgeBaseIds): array
	{
		if (!Loader::includeModule('rag'))
		{
			return [];
		}

		$result = [];
		$service = $this->getRagnarokService();
		$authToken = $this->getAuthPublicService()?->getAuthToken() ?? '';
		foreach ($knowledgeBaseIds as $knowledgeBaseId)
		{
			$result[] = MartaMcpServerDto::createRagnarok(
				uri: $service->getBaseUriByUuid($knowledgeBaseId),
				authToken: $authToken,
				name: 'Ragnarok',
			);
		}

		return $result;
	}


	protected function isMcpAllowed(int $userId): bool
	{
		return GuestUserHelper::isMcpAllowed($userId);
	}

	/**
	 * Validate MCP server context
	 */
	protected function isValidContext(?McpServerWithAuthDto $context): bool
	{
		return $context !== null
			&& $context->isAuthorized
			&& $context->authorization !== null;
	}

	/**
	 * Create MartaMcpServerDto based on server auth type
	 * Maps McpServerWithAuthDto to MartaMcpServerDto with appropriate auth configuration
	 */
	protected function createMcpServerDto(McpServerWithAuthDto $context): ?MartaMcpServerDto
	{
		$authData = $context->authorization->authData ?? [];
		$serverUrl = $context->server->serverUrl;
		$serverName = $context->server->name;
		$transport = $context->server->transportType->value;

		return match ($context->server->authType)
		{
			McpAuthType::Open => MartaMcpServerDto::createWithoutAuth(
				uri: $serverUrl,
				name: $serverName,
				transport: $transport,
			),
			McpAuthType::OAuth => MartaMcpServerDto::createWithBearerToken(
				uri: $serverUrl,
				token: $authData['access_token'] ?? '',
				name: $serverName,
				transport: $transport,
			),
			McpAuthType::ApiKey => MartaMcpServerDto::createWithBearerToken(
				uri: $serverUrl,
				token: $authData['api_key'] ?? '',
				name: $serverName,
				transport: $transport,
			),
			McpAuthType::Basic1c => MartaMcpServerDto::createWithCustomAuthHeaders(
				uri: $serverUrl,
				customHeaders: [
					'x-1c-base-url' => $authData['server'],
					'x-1c-username' => urlencode($authData['login']),
					'x-1c-password' => urlencode($authData['password']),
				],
				name: $serverName,
				transport: $transport,
			),
		};
	}

	protected function getHostUrl(): string
	{
		return UrlManager::getInstance()->getHostUrl();
	}

	protected function getToolSetProvider(): ToolSetProvider
	{
		return ServiceLocator::getInstance()->get(ToolSetProvider::class);
	}

	protected function getContextProvider(): ContextProvider
	{
		return ServiceLocator::getInstance()->get(ContextProvider::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	private function getRagnarokService(): KnowledgeBasePublicService
	{
		return ServiceLocator::getInstance()->get(KnowledgeBasePublicService::class);
	}

	private function getAuthPublicService(): ?AuthPublicService
	{
		if (!class_exists(AuthPublicService::class))
		{
			return null;
		}

		return ServiceLocator::getInstance()->get(AuthPublicService::class);
	}
}
