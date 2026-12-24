<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\DataProviders\UserProvider;
use Bitrix\AiAssistant\RemoteMcp\Auth\AuthorizationManager;
use Bitrix\AiAssistant\RemoteMcp\Contract\McpConnectionErrorContract;
use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthCollection;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingOptionType;
use Bitrix\AiAssistant\RemoteMcp\Repository\ConnectionConsentRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpAdminGridRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpUserGridRepository;
use Bitrix\Main\Result;
use Bitrix\Main\Error;

/**
 * Business logic service for MCP authentication operations
 * Handles validation, business rules, and orchestrates workflow
 * Uses McpAuthManager for data access operations
 */
class AuthorizationService
{
	public function __construct(
		private readonly AuthorizationManager $authManager,
		private readonly McpServerService $mcpServerService,
		private readonly ConnectionCheckService $connectionCheckService,
		private readonly TokenExpirationCalculator $expirationCalculator,
		private readonly OAuth21Client $oauth21Client,
		private readonly SharingService $sharingService,
		private readonly DepartmentService $departmentService,
		private readonly McpUserGridRepository $mcpUserRepository,
		private readonly McpAdminGridRepository $mcpAdminRepository,
		private readonly UserProvider $userProvider,
		private readonly ConnectionConsentRepository $connectionConsentRepository,
		private readonly McpServerFeatureFilter $featureFilter = new McpServerFeatureFilter(),
	)
	{
	}

	public function connect(McpUserAuthDto $authDto, ?McpUserAuthDto $existingAuth = null): Result
	{
		[$businessValidation, $server] = $this->validateConnectAndGetServer($authDto);
		if (!$businessValidation->isSuccess())
		{
			return $businessValidation;
		}

		if ($server === null)
		{
			$result = new Result();
			$result->addError(new Error('MCP server not found'));

			return $result;
		}

		$preCheckResult = $this->runConnectionPreCheck($server, $authDto, $existingAuth);
		if (!$preCheckResult->isSuccess())
		{
			return $preCheckResult;
		}

		$consentResult = $this->connectionConsentRepository->saveConsent(
			userId: $authDto->userId,
			mcpServerId: $authDto->mcpServerId
		);

		if (!$consentResult->isSuccess())
		{
			$consentResult->addError(new Error('Failed to record connection consent'));

			return $consentResult;
		}

		if ($authDto->sharingOption === SharingOptionType::Agent)
		{
			$authDto = $authDto->copyWith([
				'selectedUsers' => [['id' => 'all', 'entityId' => 'meta-user']],
			]);
		}

		match ($authDto->authType)
		{
			McpAuthType::OAuth => $createResult = $this->connectOAuth($authDto),
			McpAuthType::ApiKey => $createResult = $this->connectApiKeyAuth($authDto),
			McpAuthType::Open => $createResult = $this->connectOpenAuth($authDto),
			McpAuthType::Basic1c => $createResult = $this->connectBasic1cAuth($authDto),
			default => $createResult = new Result(),
		};

		if (!$createResult->isSuccess())
		{
			return $createResult;
		}

		$authId = $createResult->getId();
		$this->handleSharingCreation($authId, $authDto);

		return $createResult;
	}

	public function disconnect(McpUserAuthDto $authDto): Result
	{
		return $this->authManager->revoke($authDto);
	}

	/**
	 * @return array{0: Result, 1: ?McpServerDto}
	 */
	private function validateConnectAndGetServer(McpUserAuthDto $authDto): array
	{
		$server = $this->mcpServerService->getServer($authDto->mcpServerId);
		if (!$server)
		{
			$result = new Result();
			$result->addError(new Error('MCP server not found'));

			return [$result, null];
		}

		return match ($authDto->authType)
		{
			McpAuthType::OAuth => [$this->validateOAuthBusinessRules($authDto, $server), $server],
			McpAuthType::ApiKey => [$this->validateApiKeyBusinessRules($authDto, $server), $server],
			McpAuthType::Open => [$this->validateOpenAuthBusinessRules($server), $server],
			McpAuthType::Basic1c => [$this->validateBasic1cBusinessRules($authDto, $server), $server],
		};
	}

	private function runConnectionPreCheck(
		McpServerDto $server,
		McpUserAuthDto $authDto,
		?McpUserAuthDto $existingAuth,
	): Result
	{
		$result = new Result();
		if (!$this->connectionCheckService->shouldRunPreCheck($server, $authDto, $existingAuth))
		{
			return $result;
		}

		$preCheckResult = $this->connectionCheckService->check($server, $authDto);
		if ($preCheckResult->isSuccess())
		{
			return $result;
		}

		$this->connectionCheckService->logPreCheckFailure($preCheckResult, $server, $authDto);
		$result->addError($this->connectionCheckService->buildSafePreCheckApiError($preCheckResult));

		return $result;
	}

	/**
	 * Whether a refresh request could actually be made: the type has to allow it and the stored data
	 * has to carry everything refreshToken() needs. A caller deciding whether an expired
	 * authorization still has a chance must ask this, not the type alone.
	 */
	public function canRefreshToken(?McpUserAuthDto $authDto): bool
	{
		return $this->getRefreshBlocker($authDto) === null;
	}

	private function getRefreshBlocker(?McpUserAuthDto $authDto): ?Error
	{
		if (!$authDto)
		{
			return new Error('Authorization not found');
		}

		if ($authDto->authType !== McpAuthType::OAuth)
		{
			return new Error('Only OAuth tokens can be refreshed');
		}

		if (empty($authDto->authData['refresh_token']))
		{
			return new Error('Refresh token not available');
		}

		if (empty($authDto->authData['metadata']['client_id']))
		{
			return new Error('OAuth client ID not found in stored auth data');
		}

		if (empty($authDto->authData['metadata']['token_endpoint']))
		{
			return new Error('Token endpoint not found in stored auth data');
		}

		return null;
	}

	/**
	 * Refresh OAuth token for user and server
	 */
	public function refreshToken(?McpServerWithAuthDto $mcpServerWithAuthDto): Result
	{
		return $this->refreshTokens([$mcpServerWithAuthDto])[0];
	}

	/**
	 * Sends the external OAuth requests as one bounded async batch, then applies their DB updates in
	 * input order. No authorization mutation happens before every HTTP request has been submitted.
	 *
	 * @param list<McpServerWithAuthDto|null> $serversWithAuth
	 * @return list<Result>
	 */
	public function refreshTokens(array $serversWithAuth): array
	{
		if ($serversWithAuth === [])
		{
			return [];
		}

		if (!array_is_list($serversWithAuth) || count($serversWithAuth) > McpSelectionContract::MAX_AUTH_IDS)
		{
			return array_values(array_map(
				static fn(): Result => (new Result())->addError(new Error('OAuth refresh batch is invalid')),
				$serversWithAuth,
			));
		}

		$results = [];
		$requests = [];
		$requestPositions = [];
		foreach ($serversWithAuth as $position => $serverWithAuth)
		{
			$userAuth = $serverWithAuth?->authorization;
			$blocker = $this->getRefreshBlocker($userAuth);
			if ($blocker !== null)
			{
				$results[$position] = (new Result())->addError($blocker);

				continue;
			}

			$requests[] = [
				'tokenEndpoint' => $userAuth->authData['metadata']['token_endpoint'],
				'clientId' => $userAuth->authData['metadata']['client_id'],
				'refreshToken' => $userAuth->authData['refresh_token'],
				'resource' => $serverWithAuth->server->serverUrl,
				'clientSecret' => $userAuth->authData['metadata']['client_credentials']['client_secret'] ?? null,
			];
			$requestPositions[] = $position;
		}

		if ($requests === [])
		{
			ksort($results);

			return array_values($results);
		}

		$refreshResults = $this->oauth21Client->refreshTokens($requests);
		foreach ($requestPositions as $requestPosition => $resultPosition)
		{
			$serverWithAuth = $serversWithAuth[$resultPosition];
			$userAuth = $serverWithAuth->authorization;
			$refreshResult = $refreshResults[$requestPosition] ?? null;
			if ($refreshResult === null)
			{
				$refreshResult = (new Result())->addError(new Error('OAuth refresh result is missing'));
			}

			$results[$resultPosition] = $this->applyTokenRefreshResult(
				$userAuth,
				$refreshResult,
			);
		}

		ksort($results);

		return array_values($results);
	}

	private function applyTokenRefreshResult(
		McpUserAuthDto $userAuth,
		Result $refreshResult,
	): Result
	{
		$result = new Result();
		if (!$refreshResult->isSuccess())
		{
			$result->addErrors($refreshResult->getErrors());
			$this->authManager->deactivateToken($userAuth);

			return $result;
		}

		$newTokenData = $refreshResult->getData();
		$updateResult = $this->authManager->refreshOAuthToken($userAuth, $newTokenData);
		if ($updateResult->isSuccess())
		{
			$this->logAuthorizationEvent('token_refreshed', $userAuth->userId, $userAuth->mcpServerId);
			$result->setData(['new_token_data' => $newTokenData]);
		}
		else
		{
			$result->addErrors($updateResult->getErrors());
		}

		return $result;
	}

	private function connectOAuth(McpUserAuthDto $authDto): Result
	{
		$updatedAuthDto = $this->processOAuthExpiration($authDto);
		$createResult = $this->authManager->connect($updatedAuthDto);

		if ($createResult->isSuccess())
		{
			$this->handlePostOAuthCreation($updatedAuthDto);
		}

		return $createResult;
	}

	private function connectApiKeyAuth(McpUserAuthDto $authDto): Result
	{
		$updatedAuthDto = $this->processApiKeyExpiration($authDto);
		$createResult = $this->authManager->connect($updatedAuthDto);
		
		if ($createResult->isSuccess())
		{
			$this->handlePostApiKeyCreation($updatedAuthDto);
		}

		return $createResult;
	}

	private function connectOpenAuth(McpUserAuthDto $authDto): Result
	{
		return $this->authManager->connect($authDto);
	}

	private function connectBasic1cAuth(McpUserAuthDto $authDto): Result
	{
		return $this->authManager->connect($authDto);
	}

	public function getServerWithAuthByAuthId(int $mcpAuthId, int $userId): ?McpServerWithAuthDto
	{
		$mcpServers = $this->mcpUserRepository->search(
			currentUserId:  $userId,
			departmentIds: $this->departmentService->getUserDepartmentIds($userId),
			criteria: ['authIds' => [$mcpAuthId]],
			limit: 1,
		);

		return $this->buildServerWithAuth($mcpServers, $mcpAuthId, includeSharing: false);
	}

	/**
	 * Resolves the same secret server/authorization pairs as getServerWithAuthByAuthId(), but performs
	 * the departments, sharing grid, secret authorization and user-name reads once for the whole list.
	 *
	 * @param list<int> $mcpAuthIds
	 * @return list<McpServerWithAuthDto|null>
	 */
	public function getServersWithAuthByAuthIds(array $mcpAuthIds, int $userId): array
	{
		if ($mcpAuthIds === [])
		{
			return [];
		}

		$uniqueAuthIds = array_values(array_unique($mcpAuthIds));
		$mcpServers = $this->mcpUserRepository->search(
			currentUserId: $userId,
			departmentIds: $this->departmentService->getUserDepartmentIds($userId),
			criteria: ['authIds' => $uniqueAuthIds],
			limit: count($uniqueAuthIds),
			order: [],
		);

		$serversByAuthId = [];
		foreach ($mcpServers as $mcpServer)
		{
			$authId = $mcpServer->authorization?->id;
			if ($authId !== null)
			{
				$serversByAuthId[$authId] = $mcpServer;
			}
		}

		$secretAuthorizations = $this->authManager->getAuthByIds(array_keys($serversByAuthId));

		$resolved = [];
		$resolvedPositions = [];
		$resolvedServers = [];
		foreach ($mcpAuthIds as $position => $authId)
		{
			$mcpServer = $serversByAuthId[$authId] ?? null;
			$authorization = $secretAuthorizations[$authId] ?? null;
			if (
				$mcpServer === null
				|| $authorization === null
				|| $mcpServer->server->id !== $authorization->mcpServerId
			)
			{
				$resolved[] = null;

				continue;
			}

			$resolved[] = $mcpServer->copyWith(['authorization' => $authorization]);
			$resolvedPositions[] = $position;
			$resolvedServers[] = $resolved[$position];
		}

		if ($resolvedServers !== [])
		{
			$enrichedServers = new McpServerWithAuthCollection($resolvedServers);
			foreach ($enrichedServers->enrichWithConnectedBy($this->userProvider) as $index => $server)
			{
				$resolved[$resolvedPositions[$index]] = $server;
			}
		}

		return $resolved;
	}

	/**
	 * Resolution for the availability check that runs while the user waits. The shared lookup above
	 * resolves sharing through the user departments, which costs a full user row and a join, and it
	 * enriches the authorization with display names the check never reads. An authorization owned by
	 * the asking user needs none of that: ownership by that user is the first branch of the very rule
	 * the shared lookup applies, so the short path is that rule, not a second copy of it. A shared
	 * authorization falls back to the full lookup; a missing one is not resolvable by either, so it
	 * ends the search instead of paying for a query that cannot match anything.
	 *
	 * The product switches the shared lookup applies to the server row are applied here as well:
	 * reading the row by its primary key skips the query they live in, and a server closed by a
	 * switch must not reach the message - the full validator would not find it and would reject the
	 * whole request instead of sending it without MCP.
	 */
	public function getServerWithAuthByAuthIdForCheck(int $mcpAuthId, int $userId): ?McpServerWithAuthDto
	{
		$authorization = $this->authManager->getAuthById($mcpAuthId);
		if ($authorization === null)
		{
			return null;
		}

		if ($authorization->userId !== $userId)
		{
			return $this->getServerWithAuthByAuthId($mcpAuthId, $userId);
		}

		$server = $this->mcpServerService->getServer($authorization->mcpServerId);

		return $server === null || !$this->featureFilter->isAllowed($server)
			? null
			: new McpServerWithAuthDto(server: $server, isAuthorized: true, authorization: $authorization)
		;
	}

	public function getServerWithAuthForAdmin(int $mcpAuthId): ?McpServerWithAuthDto
	{
		$mcpServers = $this->mcpAdminRepository->search(
			criteria: ['authIds' => [$mcpAuthId]],
			limit: 1,
		);

		return $this->buildServerWithAuth($mcpServers, $mcpAuthId, includeSharing: true);
	}

	private function buildServerWithAuth(
		McpServerWithAuthCollection $mcpServers,
		int $mcpAuthId,
		bool $includeSharing
	): ?McpServerWithAuthDto
	{
		if ($mcpServers->isEmpty())
		{
			return null;
		}

		$mcpServer = $mcpServers->first();
		$mcpServerAuthorization = $this
			->authManager
			->getAuthById($mcpAuthId)
			?->enrichWithAuthNames($this->userProvider)
		;

		if ($includeSharing && $mcpServerAuthorization)
		{
			$selectedUsers = $this->sharingService->getSharingRecipients($mcpAuthId);
			$mcpServerAuthorization = $mcpServerAuthorization->copyWith([
				'selectedUsers' => $selectedUsers->toArray()
			]);
		}

		return $mcpServer->copyWith(['authorization' => $mcpServerAuthorization]);
	}

	public function getAuthorization(int $authId, int $userId): ?McpUserAuthDto
	{
		$authorization = $this->authManager->getAuthById($authId);
		if ($authorization && $authorization->userId === $userId)
		{
			$selectedUsers = $this->sharingService->getSharingRecipients($authorization->id);

			return $authorization->copyWith(['selectedUsers' => $selectedUsers->toArray()]);
		}

		return null;
	}

	public function getAuthorizationById(int $authId): ?McpUserAuthDto
	{
		return $this->authManager->getAuthById($authId);
	}

	public function getAuthorizationWithSharingById(int $authId): ?McpUserAuthDto
	{
		$authorization = $this->authManager->getAuthById($authId);
		if (empty($authorization))
		{
			return null;
		}

		$selectedUsers = $this->sharingService->getSharingRecipients($authorization->id);

		return $authorization->copyWith(['selectedUsers' => $selectedUsers->toArray()]);
	}

	public function getAuthorizationWithShared(int $authId, int $userId): ?McpUserAuthDto
	{
		$authorization = $this->authManager->getAuthById($authId);
		if (empty($authorization))
		{
			return null;
		}

		if ($authorization->userId === $userId)
		{
			$selectedUsers = $this->sharingService->getSharingRecipients($authorization->id);

			return $authorization->copyWith(['selectedUsers' => $selectedUsers->toArray()]);
		}

		if ($this->isUserAllowedBySharing($authorization->id, $userId))
		{
			return $authorization;
		}

		return null;
	}

	/**
	 * Lightweight ACL-aware resolution of the MCP server name for name-only consumers
	 * (e.g. analytics snapshots). Same visibility semantics as getAuthorizationWithShared() —
	 * the owner or a user the authorization is shared to (all users / directly / via
	 * department) — but with narrow projections: no AUTH_DATA decryption, no sharing
	 * collection hydration, no full server DTO. Owner resolution costs a single indexed
	 * query; the shared path adds a LIMIT 1 check of the all-users/direct grants, and only
	 * when that misses are the user's departments loaded for the department LIMIT 1 check.
	 */
	public function resolveServerNameForUser(int $authId, int $userId): ?string
	{
		$nameMeta = $this->authManager->getOwnerAndServerNameById($authId);
		if ($nameMeta === null)
		{
			return null;
		}

		if ($nameMeta['ownerId'] === $userId)
		{
			return $nameMeta['serverName'];
		}

		if ($this->sharingService->isSharedToUserDirectlyOrAll($authId, $userId))
		{
			return $nameMeta['serverName'];
		}

		$userDepartmentIds = $this->departmentService->getUserDepartmentIds($userId);
		if ($this->sharingService->isSharedToDepartments($authId, $userDepartmentIds))
		{
			return $nameMeta['serverName'];
		}

		return null;
	}

	private function isUserAllowedBySharing(int $authId, int $userId): bool
	{
		$sharings = $this->sharingService->getRawSharingRecipients($authId);

		if ($sharings->isEmpty())
		{
			return false;
		}

		if (!$sharings->getAllUsersSharings()->isEmpty())
		{
			return true;
		}

		if ($sharings->hasForEntity(SharingEntityType::User->value, $userId))
		{
			return true;
		}

		$userDepartmentIds = $this->departmentService->getUserDepartmentIds($userId);
		foreach ($userDepartmentIds as $departmentId)
		{
			if ($sharings->hasForEntity(SharingEntityType::Department->value, $departmentId))
			{
				return true;
			}
		}

		return false;
	}

	private function validateOAuthBusinessRules(McpUserAuthDto $authDto, McpServerDto $server): Result
	{
		$result = new Result();

		if ($server->authType !== McpAuthType::OAuth)
		{
			$result->addError(new Error('Server does not support OAuth authentication'));

			return $result;
		}

		$tokenValidation = $this->validateOAuthTokenFormat($authDto->authData);
		if (!$tokenValidation->isSuccess())
		{
			$result->addErrors($tokenValidation->getErrors());
		}

		return $result;
	}

	/**
	 * Validate API key business rules
	 */
	private function validateApiKeyBusinessRules(McpUserAuthDto $authDto, McpServerDto $server): Result
	{
		$result = new Result();

		if ($server->authType !== McpAuthType::ApiKey)
		{
			$result->addError(new Error('Server does not support API key authentication'));

			return $result;
		}

		$apiKey = $authDto->authData['api_key'] ?? '';
		$keyValidation = $this->validateApiKeyFormat($apiKey);
		if (!$keyValidation->isSuccess())
		{
			$result->addErrors($keyValidation->getErrors());
		}

		if ($authDto->expiresAt !== null)
		{
			try
			{
				$this->expirationCalculator->calculateApiKeyExpiration($authDto->expiresAt);
			}
			catch (\InvalidArgumentException)
			{
				$result->addError(new Error('API key expiration must be in the future'));
			}
		}

		return $result;
	}

	private function validateOpenAuthBusinessRules(McpServerDto $server): Result
	{
		$result = new Result();

		if ($server->authType !== McpAuthType::Open)
		{
			$result->addError(new Error('Server does not support OpenAuth authentication'));

			return $result;
		}

		return $result;
	}

	private function validateBasic1cBusinessRules(McpUserAuthDto $authDto, McpServerDto $server): Result
	{
		$result = new Result();

		if ($server->authType !== McpAuthType::Basic1c)
		{
			$result->addError(new Error('Server does not support Basic1c authentication'));

			return $result;
		}

		$authData = $authDto->authData ?? [];
		$serverUrl = trim((string)($authData['server'] ?? ''));
		$login = trim((string)($authData['login'] ?? ''));
		$password = trim((string)($authData['password'] ?? ''));

		if ($login === '' || $serverUrl === '' || $password === '')
		{
			$result->addError($this->buildInvalidConnectionDataError(
				'Missing required fields for basic authentication (server, login, password)',
			));

			return $result;
		}

		if (filter_var($serverUrl, FILTER_VALIDATE_URL) === false)
		{
			$result->addError($this->buildInvalidConnectionDataError('Invalid 1C server URL format'));

			return $result;
		}

		return $result;
	}

	private function buildInvalidConnectionDataError(string $message): Error
	{
		return new Error(
			$message,
			McpConnectionErrorContract::CODE_AUTH_INVALID_CREDENTIALS,
			[
				'category' => McpConnectionErrorContract::CATEGORY_AUTHORIZATION,
				'code' => McpConnectionErrorContract::CODE_AUTH_INVALID_CREDENTIALS,
			],
		);
	}

	/**
	 * Handle post OAuth creation business logic
	 */
	private function handlePostOAuthCreation(McpUserAuthDto $authDto): void
	{
		$this->logAuthorizationEvent('oauth_created', $authDto->userId, $authDto->mcpServerId);
		$this->notifyAuthorizationCreated($authDto->userId, $authDto->mcpServerId, $authDto->authType);
	}

	/**
	 * Handle post API key creation business logic
	 */
	private function handlePostApiKeyCreation(McpUserAuthDto $authDto): void
	{
		$this->logAuthorizationEvent('api_key_created', $authDto->userId, $authDto->mcpServerId);
		$this->notifyAuthorizationCreated($authDto->userId, $authDto->mcpServerId, $authDto->authType);
	}

	/**
	 * Validate OAuth token format
	 */
	private function validateOAuthTokenFormat(array $oauthData): Result
	{
		$result = new Result();

		if (empty($oauthData['access_token']))
		{
			$result->addError(new Error('OAuth access token is required'));
		}

		if (isset($oauthData['expires_in']) && !is_numeric($oauthData['expires_in']))
		{
			$result->addError(new Error('OAuth expires_in must be numeric'));
		}

		return $result;
	}

	/**
	 * Validate API key format
	 */
	private function validateApiKeyFormat(string $apiKey): Result
	{
		$result = new Result();

		if (empty($apiKey))
		{
			$result->addError(new Error('API key is required'));
		}
		elseif (strlen($apiKey) < 8)
		{
			$result->addError(new Error('API key must be at least 8 characters long'));
		}
		elseif (strlen($apiKey) > 512)
		{
			$result->addError(new Error('API key is too long (max 512 characters)'));
		}

		return $result;
	}

	/**
	 * Log authorization event
	 */
	private function logAuthorizationEvent(string $event, ...$params): void
	{
	}

	/**
	 * Notify authorization created
	 */
	private function notifyAuthorizationCreated(int $userId, int $mcpServerId, McpAuthType $authType): void
	{
	}

	/**
	 * Validate if token expiration requires refresh
	 */
	public function isTokenRefreshRequired(?McpUserAuthDto $authDto): bool
	{
		if (!$authDto)
		{
			return false;
		}

		if ($authDto->authType !== McpAuthType::OAuth)
		{
			return false;
		}

		if ($authDto->expiresAt === null)
		{
			return false;
		}

		return $this->expirationCalculator->isTokenExpired($authDto->expiresAt) ||
			   $this->expirationCalculator->isTokenExpiringSoon($authDto->expiresAt, 300);
	}

	/**
	 * Process OAuth token expiration from expires_in field
	 */
	private function processOAuthExpiration(McpUserAuthDto $authDto): McpUserAuthDto
	{
		if (isset($authDto->authData['expires_in']) && $this->expirationCalculator->isValidExpiresIn($authDto->authData['expires_in']))
		{
			$expiresInSeconds = (int)$authDto->authData['expires_in'];
			$expiresAt = $this->expirationCalculator->calculateOAuthExpiration($expiresInSeconds);
			
			return $authDto->copyWith(['expiresAt' => $expiresAt]);
		}

		return $authDto;
	}

	/**
	 * Process API key expiration from datetime
	 */
	private function processApiKeyExpiration(McpUserAuthDto $authDto): McpUserAuthDto
	{
		if ($authDto->expiresAt !== null)
		{
			$validatedExpiration = $this->expirationCalculator->calculateApiKeyExpiration($authDto->expiresAt);

			return $authDto->copyWith(['expiresAt' => $validatedExpiration]);
		}

		return $authDto;
	}

	/**
	 * Handle sharing creation after successful authorization
	 * 
	 * @param int $authId Created authorization ID
	 * @param McpUserAuthDto $authDto Authorization DTO
	 * @return void
	 */
	private function handleSharingCreation(int $authId, McpUserAuthDto $authDto): void
	{
		if ($authDto->sharingOption === SharingOptionType::Self)
		{
			$recipients = [['id' => $authDto->userId, 'entityId' => 'user']];
		}
		elseif ($authDto->sharingOption === SharingOptionType::Agent)
		{
			$recipients = $authDto->selectedUsers ?? [['id' => 'all', 'entityId' => 'meta-user']];
		}
		else
		{
			$recipients = $authDto->selectedUsers ?? [];
		}

		$sharingResult = $this->sharingService->createSharing(
			ownerUserAuthId: $authId,
			ownerUserId: $authDto->userId,
			recipients: $recipients,
		);

		if (!$sharingResult->isSuccess())
		{
			$this->logAuthorizationEvent('sharing_creation_failed', $authDto->userId, $authDto->mcpServerId, [
				'authId' => $authId,
				'errors' => array_map(fn($e) => $e->getMessage(), $sharingResult->getErrors()),
			]);
		}
	}
}
