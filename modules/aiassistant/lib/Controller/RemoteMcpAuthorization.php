<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Controller\Filter\BitrixRemoteMcpFeatureFilter;
use Bitrix\AiAssistant\RemoteMcp\Agreement;
use Bitrix\AiAssistant\RemoteMcp\Contract\McpConnectionErrorContract;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Service\AuthorizationService;
use Bitrix\AiAssistant\RemoteMcp\Service\McpServerService;
use Bitrix\AiAssistant\RemoteMcp\Service\PermissionService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Validation\Engine\AutoWire\ValidationParameter;
use Bitrix\Main\Result;

/**
 * User API controller for MCP user operations
 * Provides endpoints for users to manage their MCP authorizations
 */
class RemoteMcpAuthorization extends Controller
{
	private AuthorizationService $authService;
	private PermissionService $permissionService;
	private McpServerService $mcpServerService;
	private Agreement $agreement;

	public function __construct()
	{
		parent::__construct();
		$this->authService = ServiceLocator::getInstance()->get(AuthorizationService::class);
		$this->permissionService = ServiceLocator::getInstance()->get(PermissionService::class);
		$this->mcpServerService = ServiceLocator::getInstance()->get(McpServerService::class);
		$this->agreement = ServiceLocator::getInstance()->get(Agreement::class);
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
	 * Auto-wire parameters for validation
	 */
	public function getAutoWiredParameters(): array
	{
		return [
			new ValidationParameter(
				McpUserAuthDto::class,
				function (): McpUserAuthDto {
					$request = $this->getRequest();

					return McpUserAuthDto::createFromRequest($request, (int)$this->getCurrentUser()?->getId());
				}
			),
		];
	}

	/**
	 * Configure action filters
	 */
	public function configureActions(): array
	{
		return [
			'oauthCallback' => [
				'-prefilters' => [ActionFilter\Authentication::class, ActionFilter\Csrf::class],
			],
		];
	}
	public function connectAction(McpUserAuthDto $authDto): array
	{
		$currentUserId = (int)$this->getCurrentUser()?->getId();
		$isAdmin = $this->isAdmin($currentUserId);

		if (!$this->permissionService->canManage($currentUserId, $isAdmin))
		{
			$this->addError(new Error('Access denied. You do not have permission to manage connections.', 403));

			return [];
		}

		$isEditingOtherUserAuth = false;
		$existingAuth = null;
		if ($authDto->id !== null)
		{
			$existingAuth = $this->authService->getAuthorizationById($authDto->id);
			if (!$existingAuth)
			{
				$this->addError(new Error('Authorization not found.', 404));

				return [];
			}

			if ($existingAuth->userId !== $currentUserId)
			{
				if (!$isAdmin)
				{
					$this->addError(new Error('Access denied. You do not have permission to edit this connection.', 403));

					return [];
				}

				$isEditingOtherUserAuth = true;
				$authDto = $authDto->copyWith(['userId' => $existingAuth->userId]);
			}

			if ($authDto->mcpServerId !== $existingAuth->mcpServerId)
			{
				$this->addError(new Error('MCP server mismatch for authorization.', 400));

				return [];
			}
		}

		$result = $this->authService->connect($authDto, $existingAuth);

		if ($result->isSuccess())
		{
			if ($isEditingOtherUserAuth)
			{
				$serverWithAuth = $this->authService->getServerWithAuthForAdmin(
					mcpAuthId: $result->getId(),
				);
				if ($serverWithAuth !== null)
				{
					return $serverWithAuth->toArray();
				}

				$this->addError($this->buildSafeGenericApiError());

				return [];
			}

			$serverWithAuth = $this->authService->getServerWithAuthByAuthId(
				mcpAuthId: $result->getId(),
				userId: $currentUserId,
			);
			if ($serverWithAuth !== null)
			{
				return $serverWithAuth->toArray();
			}

			$this->addError($this->buildSafeGenericApiError());

			return [];
		}

		$this->addErrors($result->getErrors());

		return [];
	}

	public function disconnectAction(McpUserAuthDto $authDto): array
	{
		$result = new Result();
		$currentUserId = (int)$this->getCurrentUser()?->getId();
		$isAdmin = $this->isAdmin($currentUserId);

		$authorization = $this->authService->getAuthorizationById(authId: $authDto->id);

		if (!$authorization)
		{
			$this->addError(
				new Error('Access denied. You do not have permission to deactivate this connection.', 403)
			);

			return [];
		}

		if (!$this->permissionService->canDeactivateConnection($authorization, $currentUserId, $isAdmin))
		{
			$this->addError(
				new Error('Access denied. You do not have permission to deactivate this connection.', 403)
			);

			return [];
		}

		$result = $this->authService->disconnect($authDto);
		
		if ($result->isSuccess())
		{
			return [
				'message' => 'Authorization revoked successfully',
			];
		}

		$this->addErrors($result->getErrors());

		return [];
	}

	private function buildSafeGenericApiError(): Error
	{
		return new Error(
			'Connection failed',
			McpConnectionErrorContract::CODE_GENERIC_UNKNOWN,
			McpConnectionErrorContract::getGenericCustomData(),
		);
	}

	public function getSettingsDataAction(int $mcpServerId, ?int $authId = null): array
	{
		$result = new Result();
		$userId = (int)$this->getCurrentUser()?->getId();
		$isAdmin = $this->isAdmin($userId);

		// Get server data
		$server = $this->mcpServerService->getServer($mcpServerId);
		if (!$server)
		{
			$result->addError(new Error('MCP server not found', 404));
			$this->addErrors($result->getErrors());

			return [];
		}

		if ($authId === null)
		{
			return [
				'server' => $server->toArray(),
				'authorization' => null,
				'canShare' => $this->permissionService->canShare($isAdmin),
				'agreement' => $this->agreement->toArray(),
			];
		}

		// Get existing authorization - admins can access any, users only their own
		$authorization = $isAdmin
			? $this->authService->getAuthorizationWithSharingById(authId: $authId)
			: $this->authService->getAuthorization(authId: $authId, userId: $userId)
		;

		if (!$authorization)
		{
			$result->addError(new Error('Authorization not found or access denied', 403));
			$this->addErrors($result->getErrors());

			return [];
		}

		if ($authorization->mcpServerId !== $mcpServerId)
		{
			$result->addError(new Error('Authorization does not belong to the specified MCP server.', 400));
			$this->addErrors($result->getErrors());

			return [];
		}


		return [
			'server' => $server->toArray(),
			'authorization' => $authorization->toArray(),
			'canShare' => $this->permissionService->canShare($isAdmin),
			'agreement' => $this->agreement->toArray(),
		];
	}

	private function isAdmin(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (Loader::includeModule('bitrix24'))
		{
			return \CBitrix24::isPortalAdmin($userId);
		}

		return $this->getCurrentUser()?->isAdmin() ?? false;
	}
}
