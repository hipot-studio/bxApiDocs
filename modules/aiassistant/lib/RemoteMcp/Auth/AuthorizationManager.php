<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Auth;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Repository\AuthorizationRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Data access layer for MCP user authorization operations
 * Handles CRUD operations and repository interactions
 * Business logic should be handled by McpAuthService
 */
class AuthorizationManager
{
	public function __construct(
		private readonly AuthorizationRepository $userAuthRepository,
		private readonly TracedLogger $logger,
	)
	{
	}

	public function connect(McpUserAuthDto $authDto): Result
	{
		return $authDto->id
			? $this->userAuthRepository->update($authDto->id, $authDto)
			: $this->userAuthRepository->create($authDto)
		;
	}

	/**
	 * Revoke user authorization
	 */
	public function revoke(McpUserAuthDto $authDto): Result
	{
		return $this->userAuthRepository->delete($authDto->id);
	}

	/**
	 * Get authorization by ID
	 */
	public function getAuthById(int $authId): ?McpUserAuthDto
	{
		return $this->userAuthRepository->getById($authId);
	}

	/**
	 * Get authorizations by IDs.
	 *
	 * @param list<int> $authIds
	 * @return array<int, McpUserAuthDto>
	 */
	public function getAuthByIds(array $authIds): array
	{
		return $this->userAuthRepository->getByIds($authIds);
	}

	/**
	 * Narrow name-only projection of the authorization: owner id + joined server name.
	 * No AUTH_DATA decryption, no full DTO hydration.
	 *
	 * @return array{ownerId: int, serverName: string}|null
	 */
	public function getOwnerAndServerNameById(int $authId): ?array
	{
		return $this->userAuthRepository->getOwnerAndServerNameById($authId);
	}

	/**
	 * Refresh OAuth token with new token data
	 */
	public function refreshOAuthToken(McpUserAuthDto $authDto, array $newTokenData): Result
	{
		$result = new Result();

		try
		{
			if (empty($newTokenData['access_token']))
			{
				$result->addError(new Error('New access token is required'));

				return $result;
			}

			$newExpiresAt = null;
			if (isset($newTokenData['expires_in']) && is_numeric($newTokenData['expires_in']))
			{
				$expiresInSeconds = (int)$newTokenData['expires_in'];
				$now = new DateTime();
				$newExpiresAt = DateTime::createFromTimestamp($now->getTimestamp() + $expiresInSeconds);
			}

			// keep existing metadata if not provided in new token data
			// metadata contains info like authorization endpoints, scopes, etc.
			$newTokenData['metadata'] = $authDto->authData['metadata'] ?? null;

			if (!isset($newTokenData['refresh_token']))
			{
				$newTokenData['refresh_token'] = $authDto->authData['refresh_token'] ?? null;
			}

			$updatedAuthDto = $authDto->copyWith([
				'authData' => $newTokenData,
				'expiresAt' => $newExpiresAt,
			]);

			$updateResult = $this->userAuthRepository->update(
				id: $authDto->id,
				authDto: $updatedAuthDto,
			);

			if ($updateResult->isSuccess())
			{
				$this->logger->info('OAuth token refreshed successfully', [
					'authId' => $authDto->id,
					'userId' => $authDto->userId,
					'mcpServerId' => $authDto->mcpServerId,
				]);
			}
			else
			{
				$result->addErrors($updateResult->getErrors());
			}
		}
		catch (\Throwable $e)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($e);
			$result->addError(new Error($e->getMessage()));
		}

		return $result;
	}

	public function deactivateToken(McpUserAuthDto $authDto): Result
	{
		return $this->userAuthRepository->deactivate($authDto->id);
	}
}
