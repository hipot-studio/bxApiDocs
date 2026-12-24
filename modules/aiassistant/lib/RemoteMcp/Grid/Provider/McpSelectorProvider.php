<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Provider;

use Bitrix\AiAssistant\DataProviders\UserProvider;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthCollection;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpUserGridRepository;
use Bitrix\AiAssistant\RemoteMcp\Service\DepartmentService;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerParams;

class McpSelectorProvider
{
	public function __construct(
		private readonly DepartmentService $departmentService,
		private readonly McpUserGridRepository $userRepository,
		private readonly UserProvider $userProvider,
	)
	{
	}

	/**
	 * Get list of MCP servers with authorization information
	 */
	public function getList(McpServerParams $params, int $userId): array
	{
		$feature = RemoteMcpFeature::getInstance();
		if ($feature->isFeatureOff() || $feature->isFeatureMissingInRegion())
		{
			return [];
		}

		$filter = $params->getFilter()?->prepareFilter() ?? [];
		$filter['isActive'] = true;
		$userDepartmentIds = $this->departmentService->getUserDepartmentIds($userId);

		$mcpServerWithAuthCollection = $this->userRepository->search(
			currentUserId: $userId,
			departmentIds: $userDepartmentIds,
			criteria: $filter,
			limit: $params->getPager()->getLimit(),
			offset: $params->getPager()->getOffset(),
		);

		return $feature->isLocked()
			? $this->groupInActiveServers($mcpServerWithAuthCollection)
			: $this->groupByServers($mcpServerWithAuthCollection->enrichWithConnectedBy($this->userProvider))
		;
	}

	private function groupByServers(
		McpServerWithAuthCollection $servers,
	): array
	{
		$groupedMcpServers = [];

		foreach ($servers as $serverWithAuth)
		{
			$mcpServer = $serverWithAuth->server;
			$authorization = $serverWithAuth->authorization;

			if (!isset($groupedMcpServers[$mcpServer->id]))
			{
				$groupedMcpServers[$mcpServer->id] = $mcpServer->toArray();
				$groupedMcpServers[$mcpServer->id]['authorizations'] = [];
			}

			if ($authorization)
			{
				$groupedMcpServers[$mcpServer->id]['authorizations'][] = $authorization->toArray();
			}
		}

		return $groupedMcpServers;
	}

	private function groupInActiveServers(
		McpServerWithAuthCollection $servers,
	): array
	{
		$groupedMcpServers = [];

		foreach ($servers as $serverWithAuth)
		{
			$mcpServer = $serverWithAuth->server;

			if (!isset($groupedMcpServers[$mcpServer->id]))
			{
				$groupedMcpServers[$mcpServer->id] = $mcpServer->toArray();
				$groupedMcpServers[$mcpServer->id]['isActive'] = false;
				$groupedMcpServers[$mcpServer->id]['authorizations'] = [];
			}
		}

		return $groupedMcpServers;
	}
}
