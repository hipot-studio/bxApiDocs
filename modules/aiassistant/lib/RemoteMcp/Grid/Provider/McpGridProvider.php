<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Provider;

use Bitrix\AiAssistant\DataProviders\UserProvider;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthCollection;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpAdminGridRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpUserGridRepository;
use Bitrix\AiAssistant\RemoteMcp\Service\DepartmentService;
use Bitrix\AiAssistant\RemoteMcp\Service\PermissionService;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerParams;
use Bitrix\AI\Facade\User;
use Bitrix\Main\Loader;

/**
 * Provider for MCP servers with authorization information
 */
class McpGridProvider
{
	public function __construct(
		private readonly DepartmentService $departmentService,
		private readonly McpUserGridRepository $userRepository,
		private readonly McpAdminGridRepository $adminRepository,
		private readonly PermissionService $permissionService,
		private readonly UserProvider $userProvider,
	)
	{
	}

	/**
	 * Get list of MCP servers with authorization information
	 */
	public function getList(McpServerParams $params): array
	{
		if ($this->isGridHidden())
		{
			return [];
		}

		$user = User::getInstance();
		if (!$user)
		{
			return [];
		}

		$userId = (int)$user->getId();
		$isAdmin = $this->isAdmin($userId, $user);

		if (!$this->permissionService->canViewGrid($userId, $isAdmin))
		{
			return [];
		}

		return ($isAdmin)
			? $this->getListForAdmin($params, $userId)
			: $this->getListForUser($params, $userId)
		;
	}

	/**
	 * Get list of servers for admin users
	 * 
	 * Admin sees:
	 * - All common servers as separate rows with "Connect" button (isAuthorized = false)
	 * - All shared servers created by them (if userId provided)
	 * - Each authorization as a separate row
	 */
	private function getListForAdmin(McpServerParams $params, int $userId): array
	{
		// Get filter criteria from params
		$filter = $params->getFilter()?->prepareFilter() ?? [];
		$criteria = $this->buildCriteria($filter);

		$servers = $this->adminRepository->search(
			criteria: $criteria,
			limit: $params->getPager()->getLimit(),
			offset: $params->getPager()->getOffset(),
		);

		// Add available actions to each server
		return $this->enrichWithAvailableActions(
			servers: $servers->enrichWithConnectedBy($this->userProvider),
			currentUserId: $userId,
			isAdmin: true
		);
	}

	/**
	 * Get list of servers for regular users
	 * 
	 * Regular user sees:
	 * - All common servers (with auth if exists in the same row)
	 * - All shared servers created by them as separate rows
	 * - Each shared authorization as a separate row
	 */
	private function getListForUser(McpServerParams $params, ?int $userId): array
	{
		if (!$userId)
		{
			return [];
		}

		$filter = $params->getFilter()?->prepareFilter() ?? [];
		$criteria = $this->buildCriteria($filter);
		$userDepartmentIds = $this->departmentService->getUserDepartmentIds($userId);

		$servers = $this->userRepository->search(
			currentUserId: $userId,
			departmentIds: $userDepartmentIds,
			criteria: $criteria,
			limit: $params->getPager()->getLimit(),
			offset: $params->getPager()->getOffset(),
		);

		return $this->enrichWithAvailableActions(
			servers: $servers->enrichWithConnectedBy($this->userProvider),
			currentUserId: $userId,
			isAdmin: false
		);
	}

	/**
	 * Get count of servers matching filter
	 */
	public function getCount(McpServerParams $params): int
	{
		if ($this->isGridHidden())
		{
			return 0;
		}

		$user = User::getInstance();
		if (!$user)
		{
			return 0;
		}

		$userId = (int)$user->getId();
		$isAdmin = $this->isAdmin($userId, $user);

		if (!$this->permissionService->canViewGrid($userId, $isAdmin))
		{
			return 0;
		}

		return ($isAdmin)
			? $this->getCountForAdmin($params)
			: $this->getCountForUser($params, $userId)
		;
	}

	/**
	 * Get count of servers for admin
	 * Count = base servers (as separate rows) + all authorizations (as separate rows)
	 */
	private function getCountForAdmin(McpServerParams $params): int
	{
		$filter = $params->getFilter()?->prepareFilter() ?? [];
		$criteria = $this->buildCriteria($filter);

		return $this->adminRepository->getCount(
			criteria: $criteria
		);
	}

	/**
	 * Get count of servers for regular user
	 * Count = base servers + own non-common auths + shared authorizations
	 */
	private function getCountForUser(McpServerParams $params, ?int $userId): int
	{
		if (!$userId)
		{
			return 0;
		}

		$filter = $params->getFilter()?->prepareFilter() ?? [];
		$criteria = $this->buildCriteria($filter);
		$userDepartmentIds = $this->departmentService->getUserDepartmentIds($userId);

		return $this->userRepository->getCount(
			currentUserId: $userId,
			departmentIds: $userDepartmentIds,
			criteria: $criteria
		);
	}


	/**
	 * Build criteria array from filter conditions
	 */
	private function buildCriteria(array $filter): array
	{
		$criteria = [];

		if (isset($filter['isActive']))
		{
			$criteria['isActive'] = $filter['isActive'];
		}

		if (isset($filter['isAuthorized']))
		{
			$criteria['isAuthorized'] = $filter['isAuthorized'];
		}

		if (isset($filter['sourceType']))
		{
			$criteria['sourceType'] = $filter['sourceType'];
		}

		if (isset($filter['authType']))
		{
			$criteria['authType'] = $filter['authType'];
		}

		if (isset($filter['name']))
		{
			$criteria['name'] = $filter['name'];
		}

		return $criteria;
	}

	/**
	 * Enrich servers with available actions based on permissions
	 * 
	 * This method calls PermissionService to calculate which actions are available
	 * for each server/connection combination. The calculated flags are added to
	 * grid data and used by frontend Action classes to enable/disable buttons.
	 * 
	 * This ensures frontend UI matches backend permission logic exactly.
	 */
	private function enrichWithAvailableActions(
		McpServerWithAuthCollection $servers,
		int $currentUserId,
		bool $isAdmin
	): array
	{
		$enrichedServers = [];
		// The lock answers the same for every row of the page, so it is resolved before the loop.
		$lockedActions = $this->permissionService->getLockedConnectionActions();

		foreach ($servers as $serverWithAuth)
		{
			$availableActions = $lockedActions ?? $this->permissionService->getUnlockedConnectionActions(
				auth: $serverWithAuth->authorization,
				currentUserId: $currentUserId,
				isAdmin: $isAdmin
			);

			$availableActions['canDelete'] = $this->permissionService->canDeleteServer(
				server: $serverWithAuth->server,
				currentUserId: $currentUserId,
				isAdmin: $isAdmin
			);

			$availableActions['canUpdate'] = $this->permissionService->canUpdateServer(
				server: $serverWithAuth->server,
				currentUserId: $currentUserId,
				isAdmin: $isAdmin
			);

			$enrichedServers[] = $serverWithAuth
				->copyWith([
					'availableActions' => $availableActions,
				])
				->toArray()
			;
		}

		return $enrichedServers;
	}

	// A region without the feature gets no rows at all, the same way an inactive feature does.
	private function isGridHidden(): bool
	{
		$feature = RemoteMcpFeature::getInstance();

		return !$feature->isActive() || $feature->isFeatureMissingInRegion();
	}

	private function isAdmin(int $userId, \CUser $user): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (Loader::includeModule('bitrix24'))
		{
			return \CBitrix24::isPortalAdmin($userId);
		}

		return $user->isAdmin();
	}
}
