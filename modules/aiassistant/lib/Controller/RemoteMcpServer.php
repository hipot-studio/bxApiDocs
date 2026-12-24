<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Controller\Filter\BitrixRemoteMcpFeatureFilter;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\RemoteMcp\Service\McpServerService;
use Bitrix\AiAssistant\RemoteMcp\Service\PermissionService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;

/**
 * Admin API controller for MCP server management
 * Provides endpoints for administrators to manage MCP servers
 */
class RemoteMcpServer extends Controller
{
	private McpServerService $mcpServerService;
	private ?PermissionService $permissionService = null;

	public function __construct()
	{
		parent::__construct();
		$this->mcpServerService = ServiceLocator::getInstance()->get(McpServerService::class);
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod(
				[ActionFilter\HttpMethod::METHOD_GET, ActionFilter\HttpMethod::METHOD_POST]
			),
			new ActionFilter\Csrf(),
			new ActionFilter\CloseSession(),
			new BitrixRemoteMcpFeatureFilter(),
		];
	}

	/**
	 * Proxy OAuth discovery requests to avoid CORS issues
	 * This endpoint performs server-side HTTP requests to OAuth discovery endpoints
	 * POST /api/mcp/server/discoverOAuth
	 *
	 * @param string $serverUrl - MCP server URL to discover OAuth endpoints
	 * @param string $discoveryType - Type of discovery: 'protected-resource' or 'authorization-server'
	 * @return array
	 */
	public function discoverOAuthAction(string $serverUrl, string $discoveryType = 'protected-resource'): array
	{
		if (!$this->canDiscoverOAuth())
		{
			$this->addError(new Error('Access denied. You do not have permission to manage connections.', 403));

			return [];
		}

		$result = $this->mcpServerService->discoverOAuth($serverUrl, $discoveryType);

		if (!$result->isSuccess())
		{
			$this->addError($result->getError());
		}

		return $result->getData();
	}

	private function canDiscoverOAuth(): bool
	{
		if (!$this->isBoxPortal())
		{
			return true;
		}

		$currentUserId = (int)$this->getCurrentUser()?->getId();
		if ($currentUserId <= 0)
		{
			return false;
		}

		$this->permissionService ??= ServiceLocator::getInstance()->get(PermissionService::class);

		return $this->permissionService->canManage($currentUserId, $this->isAdmin());
	}

	protected function isBoxPortal(): bool
	{
		return PortalDetails::isBox();
	}

	protected function isAdmin(): bool
	{
		return $this->getCurrentUser()?->isAdmin() ?? false;
	}
}
